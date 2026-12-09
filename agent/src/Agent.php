<?php

declare(strict_types=1);

namespace Botfarm\Agent;

use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Guard\Diagnostics;
use Botfarm\Agent\Guard\MemoryGuard;
use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Agent\Mysql\MysqlManager;
use Botfarm\Agent\Runtime\Runtime;
use Botfarm\Agent\Workers\Work;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\AgentState;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\Command;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\Goodbye;
use Botfarm\Common\Protocol\GoodbyeReason;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\HeartbeatResponse;
use Botfarm\Common\Protocol\Metrics;
use Botfarm\Common\Time;
use Botfarm\Common\Version;

/**
 * The agent's loop (PLAN.md §7.2): it ticks every 250 ms, keeps the workers going ({@see Work}) and
 * sends a heartbeat every 5 s. The slow calls run as {@see Tasks}, so none of them stops the loop.
 *
 * - A server that can't be reached is retried at 1 s, 2 s, 4 s … 30 s; the games go on.
 * - MySQL (E2): started at the beginning if none answers, checked every 10 s, and `restart_mysql`
 *   restarts it. A MySQL that can't be started is an error event, not the end of the agent: the
 *   heartbeats go on, so the dashboard shows why. No job is leased or started without one.
 * - Workspaces (E3): old ones are cleared at the start, `projects_ready` lists the ready ones, the free
 *   disk is watched (below 2 GB nothing is leased), and `purge_workspace` empties them.
 * - Jobs (E4): `cancel_jobs`, `drain` and `undrain` are the pool's.
 * - Memory (E5): the guard samples every 2 s, stops leasing under pressure and kills the newest
 *   worker below the critical floor; `collect_diagnostics` runs in the background.
 * - The other commands are acked `failed: …`: this agent doesn't know them yet (§4.8). An id
 *   that comes again is acked with the same outcome.
 * - On SIGTERM/SIGINT it stops the workers, sends the finished results and then the goodbye
 *   (`state: stopping`, `reason: shutdown`), 3 s timeouts each, and exits (§4.3).
 */
final class Agent
{
    public const float TICK_S = 0.25;
    public const int HEARTBEAT_EVERY_S = 5;
    public const float GOODBYE_TIMEOUT_S = 3.0;
    /** The loop's pause while a task is under way: the transfer itself waits for its bytes */
    public const float BUSY_TICK_S = 0.01;

    private bool $stopRequested = false;
    private int $nextBeatAt = 0;
    private readonly Backoff $backoff;
    private readonly string $startedAt;
    private ?string $lastBeatAt = null;
    private ?string $lastOkAt = null;
    private ?string $lastError = null;
    /** @var array<string, mixed>|null */
    private ?array $settings = null;
    /** @var array<string, mixed>|null */
    private ?array $metrics = null;
    /** @var array<int, string> command id → the outcome already sent for it */
    private array $acked = [];
    /** @var array<string, true> */
    private array $reportedUnreadable = [];
    /** False while the disk is short (E3): nothing is leased then */
    private bool $diskOk = true;
    private ?ClientSettings $clientSettings = null;
    private readonly Tasks $tasks;
    private int $nextGuardAt = 0;
    private ?Metrics $metricSample = null;
    private ?int $metricSampleAt = null;

    public function __construct(
        private readonly ServerApi $api,
        private readonly MetricsCollector $metricsCollector,
        private readonly Events $events,
        private readonly StatusFile $statusFile,
        private readonly Runtime $runtime,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly ?MysqlManager $mysql = null,
        private readonly ?Workspaces $workspaces = null,
        private readonly ?Work $work = null,
        private readonly ?MemoryGuard $guard = null,
        private readonly ?Diagnostics $diagnostics = null,
    ) {
        $this->tasks = new Tasks();
        $this->backoff = new Backoff();
        $this->startedAt = Time::format($clock->now());
    }

    /** @return int the exit code */
    public function run(): int
    {
        $this->runtime->onStop(function (): void {
            $this->stopRequested = true;
        });
        $this->log->info('agent_start', 'Agent ' . Version::CURRENT . ' started', ['pid' => $this->runtime->pid()]);
        $this->diagnostics?->previousBoot();
        $this->startMysql();
        $this->work?->start();
        while (!$this->stopRequested) {
            $this->tick();
            if (!$this->stopRequested) {
                $this->runtime->sleep($this->tasks->any() ? self::BUSY_TICK_S : self::TICK_S);
            }
        }
        $this->goodbye();

        return 0;
    }

    /** One pass of the loop; public for the tests. */
    public function tick(): void
    {
        $this->diagnostics?->tick();
        $this->sampleGuard();
        $this->mysql?->tick();
        $this->tasks->resume();
        if ($this->clock->now()->getTimestamp() >= $this->nextBeatAt) {
            $this->tasks->start('heartbeat', fn() => $this->heartbeat());
        }
        if (!$this->stopRequested) {
            $this->work?->tick(
                $this->clientSettings,
                $this->lastOkAt !== null && $this->lastError === null && $this->diskOk,
                $this->mysql?->isUp() ?? true,
                $this->tasks,
                fn(): bool => $this->stopRequested,
            );
        }
    }

    /** E5: sample every 2 s, and turn a critical reading into one actual worker kill. */
    private function sampleGuard(): void
    {
        if ($this->guard === null) {
            return;
        }
        $now = $this->clock->now()->getTimestamp();
        if ($now < $this->nextGuardAt) {
            return;
        }
        $this->nextGuardAt = $now + MemoryGuard::EVERY_S;
        $this->guard->sample($this->metricsCollector->memorySample(), $this->clientSettings);
        if ($this->guard->killRequested()) {
            $killed = $this->work?->killNewestForMemory();
            if ($killed !== null) {
                $this->guard->memoryKilled($killed['pid'], $killed['jobs']);
            }
        }
        if ($this->guard->paused()) {
            $this->work?->pauseForMemory();
        }
    }

    /** One sample per loop timestamp: the heartbeat and the guard don't probe the computer twice. */
    private function metricsNow(): Metrics
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->metricSample === null || $this->metricSampleAt !== $now) {
            $this->metricSample = $this->metricsCollector->collect();
            $this->metricSampleAt = $now;
            $this->metrics = $this->metricSample->toArray();
        }

        return $this->metricSample;
    }

    private function heartbeat(): void
    {
        $now = $this->clock->now();
        $this->lastBeatAt = Time::format($now);
        $events = $this->events->pending();
        $state = $this->work?->state() ?? AgentState::Idle;
        $request = $this->request($state, null, $events);
        try {
            $reply = $this->api->heartbeat($request);
        } catch (ApiException $e) {
            $this->failed($e);
            $this->nextBeatAt = $now->getTimestamp() + $this->backoff->next();
            $this->writeStatus($state);

            return;
        }
        $this->events->sent(count($events));
        $this->backoff->reset();
        if ($this->lastError !== null) {
            $this->log->info('server_back', 'The server answers again');
        }
        $this->lastError = null;
        $this->lastOkAt = $this->lastBeatAt;
        $this->nextBeatAt = $now->getTimestamp() + self::HEARTBEAT_EVERY_S;
        $this->settings = $reply->settings->toArray();
        $this->clientSettings = $reply->settings;
        $this->writeStatus($state);
        $this->handleCommands($reply);
    }

    /**
     * Logged once per kind of failure, not on every retry: a night without the server would
     * otherwise fill the log, and the events, with the same line.
     */
    private function failed(ApiException $e): void
    {
        $what = "{$e->errorCode}" . ($e->status > 0 ? " ({$e->status})" : '');
        if ($this->lastError === $what) {
            return;
        }
        $this->lastError = $what;
        $this->log->warn('heartbeat_failed', "Heartbeat failed: {$what}: {$e->getMessage()}");
    }

    private function startMysql(): void
    {
        try {
            $this->mysql?->ensureUp();
        } catch (\RuntimeException $e) {
            $this->log->error('mysql_unavailable', "MySQL is not available: {$e->getMessage()}");
        }
    }

    private function handleCommands(HeartbeatResponse $reply): void
    {
        $outcome = [];
        foreach ($reply->commands as $command) {
            $outcome[$command->id] = $this->acked[$command->id] ?? ($this->acked[$command->id] = $this->execute($command));
        }
        if ($outcome === []) {
            return;
        }
        try {
            $this->api->ack(new AckRequest(array_keys($outcome), $outcome));
        } catch (ApiException $e) {
            // Not acked: the server sends the command again after 60 s (§4.8), and it is answered the same
            $this->log->warn('ack_failed', "Ack failed: {$e->errorCode}");
        }
    }

    /** @return string `done`, or `failed: <why>` */
    private function execute(Command $command): string
    {
        if ($command->knownKind() === CommandKind::FlushSpool && $this->work !== null) {
            $this->work->flushSpool();

            return 'done';
        }
        if ($command->knownKind() === CommandKind::RestartMysql && $this->mysql !== null) {
            try {
                $this->mysql->restart();
                $this->log->info('command_done', "Command {$command->id}: MySQL restarted");

                return 'done';
            } catch (\RuntimeException $e) {
                $outcome = "failed: {$e->getMessage()}";
            }
        } elseif ($command->knownKind() === CommandKind::PurgeWorkspace && $this->work !== null) {
            $project = $command->args['project'] ?? null;
            $project = is_string($project) ? $project : null;
            $removed = $this->work->purge($project);
            if ($removed !== null) {
                $this->log->info('command_done', "Command {$command->id}: purged {$removed} workspace(s)");

                return 'done';
            }
            $outcome = 'failed: a workspace is being prepared; try again';
        } elseif ($command->knownKind() === CommandKind::CancelJobs && $this->work !== null) {
            $jobs = $command->args['jobs'] ?? null;
            if (is_array($jobs)) {
                $this->work->cancel(array_values(array_filter($jobs, is_int(...))));

                return 'done';
            }
            $outcome = 'failed: cancel_jobs needs a list of jobs';
        } elseif ($command->knownKind() === CommandKind::CollectDiagnostics && $this->diagnostics !== null) {
            try {
                $this->diagnostics->collect();
                $this->log->info('command_done', "Command {$command->id}: diagnostics collection started");

                return 'done';
            } catch (\RuntimeException $e) {
                $outcome = "failed: {$e->getMessage()}";
            }
        } elseif (in_array($command->knownKind(), [CommandKind::Drain, CommandKind::Undrain], true) && $this->work !== null) {
            $this->work->drain($command->knownKind() === CommandKind::Drain);

            return 'done';
        } else {
            $outcome = "failed: {$command->kind} is not supported by agent " . Version::CURRENT;
        }
        $this->log->warn('command_failed', "Command {$command->id}: {$outcome}");

        return $outcome;
    }

    /** §4.3's goodbye: the last heartbeat, 3 s at most, whether or not it gets through. */
    private function goodbye(): void
    {
        $this->work?->shutdown($this->runtime, self::GOODBYE_TIMEOUT_S);
        $request = $this->request(AgentState::Stopping, new Goodbye(GoodbyeReason::Shutdown), $this->events->pending());
        try {
            $this->api->heartbeat($request, self::GOODBYE_TIMEOUT_S);
            $this->work?->shutdownAccepted();
            $this->log->info('agent_stop', 'Agent stopped (goodbye sent)');
        } catch (ApiException $e) {
            $this->log->warn('goodbye_failed', "The goodbye was not delivered: {$e->errorCode}");
        }
        $this->writeStatus(AgentState::Stopping);
    }

    /** @param list<\Botfarm\Common\Protocol\Event> $events */
    private function request(AgentState $state, ?Goodbye $goodbye, array $events): HeartbeatRequest
    {
        $metrics = $this->metricsNow();
        $this->diskOk = $this->workspaces?->checkDisk($metrics->diskFreeMb) ?? true;
        foreach ($this->metricsCollector->unreadable() as $name) {
            // Said once per start: the metric is reported as 0 meanwhile
            if (!isset($this->reportedUnreadable[$name])) {
                $this->reportedUnreadable[$name] = true;
                $this->log->warn('metric_unreadable', "Cannot read the {$name} metric on this computer; it is reported as 0");
            }
        }

        return new HeartbeatRequest(
            Version::CURRENT,
            $state,
            $metrics,
            $this->work?->held() ?? [],
            $this->work?->running() ?? [],
            $this->workspaces?->ready() ?? [],
            $events,
            $this->work?->spooled() ?? 0,
            $goodbye,
            $this->work?->ratePerMinute() ?? null,
        );
    }

    public function leasingAllowed(): bool
    {
        return $this->diskOk && ($this->guard?->allowsLeasing() ?? true);
    }

    private function writeStatus(AgentState $state): void
    {
        $this->statusFile->write([
            'pid' => $this->runtime->pid(),
            'version' => Version::CURRENT,
            'started_at' => $this->startedAt,
            'state' => $state->value,
            'last_heartbeat_at' => $this->lastBeatAt,
            'last_ok_at' => $this->lastOkAt,
            'last_error' => $this->lastError,
            'settings' => $this->settings,
            'metrics' => $this->metrics,
            'unreadable' => array_keys($this->reportedUnreadable),
        ]);
    }
}
