<?php

declare(strict_types=1);

namespace Botfarm\Agent;

use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Agent\Mysql\MysqlManager;
use Botfarm\Agent\Runtime\Runtime;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\AgentState;
use Botfarm\Common\Protocol\Command;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\Goodbye;
use Botfarm\Common\Protocol\GoodbyeReason;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\HeartbeatResponse;
use Botfarm\Common\Time;
use Botfarm\Common\Version;

/**
 * The agent's loop (PLAN.md §7.2), as far as E1 goes: it ticks every 250 ms and sends a heartbeat
 * every 5 s with its metrics and events. No jobs yet (E4), so its state is always `idle`.
 *
 * - A server that can't be reached is retried at 1 s, 2 s, 4 s … 30 s; nothing else stops.
 * - MySQL (E2): started at the beginning if none answers, checked every 10 s, and `restart_mysql`
 *   restarts it. A MySQL that can't be started is an error event, not the end of the agent: the
 *   heartbeats go on, so the dashboard shows why.
 * - Workspaces (E3): old ones are cleared at the start, `projects_ready` lists the ready ones, the free
 *   disk is watched (below 2 GB a warning goes out; the pool of E4 reads `Workspaces::checkDisk`'s
 *   answer before it leases), and `purge_workspace` empties them. Preparing one is E4's call.
 * - The other commands are acked `failed: …`: this agent doesn't know them yet (§4.8). An id
 *   that comes again is acked with the same outcome.
 * - On SIGTERM/SIGINT it sends the goodbye (`state: stopping`, `reason: shutdown`) with a 3 s
 *   timeout and exits (§4.3). The steps that stop workers and post results have nothing to do
 *   until E4.
 */
final class Agent
{
    public const float TICK_S = 0.25;
    public const int HEARTBEAT_EVERY_S = 5;
    public const float GOODBYE_TIMEOUT_S = 3.0;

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
    ) {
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
        $this->startMysql();
        // E6 will pass the codes of the jobs it resumes from spool/held.json here
        $this->workspaces?->gc([]);
        while (!$this->stopRequested) {
            $this->tick();
            if (!$this->stopRequested) {
                $this->runtime->sleep(self::TICK_S);
            }
        }
        $this->goodbye();

        return 0;
    }

    /** One pass of the loop; public for the tests. */
    public function tick(): void
    {
        $this->mysql?->tick();
        if ($this->clock->now()->getTimestamp() >= $this->nextBeatAt) {
            $this->heartbeat();
        }
    }

    private function heartbeat(): void
    {
        $now = $this->clock->now();
        $this->lastBeatAt = Time::format($now);
        $events = $this->events->pending();
        $request = $this->request(AgentState::Idle, null, $events);
        try {
            $reply = $this->api->heartbeat($request);
        } catch (ApiException $e) {
            $this->failed($e);
            $this->nextBeatAt = $now->getTimestamp() + $this->backoff->next();
            $this->writeStatus(AgentState::Idle);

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
        $this->writeStatus(AgentState::Idle);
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
        if ($command->knownKind() === CommandKind::RestartMysql && $this->mysql !== null) {
            try {
                $this->mysql->restart();
                $this->log->info('command_done', "Command {$command->id}: MySQL restarted");

                return 'done';
            } catch (\RuntimeException $e) {
                $outcome = "failed: {$e->getMessage()}";
            }
        } elseif ($command->knownKind() === CommandKind::PurgeWorkspace && $this->workspaces !== null) {
            $project = $command->args['project'] ?? null;
            // No job is held before E4: nothing needs to be spared
            $removed = $this->workspaces->purge(is_string($project) ? $project : null, []);
            $this->log->info('command_done', "Command {$command->id}: purged " . count($removed) . ' workspace(s)');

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
        $request = $this->request(AgentState::Stopping, new Goodbye(GoodbyeReason::Shutdown), $this->events->pending());
        try {
            $this->api->heartbeat($request, self::GOODBYE_TIMEOUT_S);
            $this->log->info('agent_stop', 'Agent stopped (goodbye sent)');
        } catch (ApiException $e) {
            $this->log->warn('goodbye_failed', "The goodbye was not delivered: {$e->errorCode}");
        }
        $this->writeStatus(AgentState::Stopping);
    }

    /** @param list<\Botfarm\Common\Protocol\Event> $events */
    private function request(AgentState $state, ?Goodbye $goodbye, array $events): HeartbeatRequest
    {
        $metrics = $this->metricsCollector->collect();
        $this->metrics = $metrics->toArray();
        $this->leasingAllowed = $this->workspaces?->checkDisk($metrics->diskFreeMb) ?? true;
        foreach ($this->metricsCollector->unreadable() as $name) {
            // Said once per start: the metric is reported as 0 meanwhile
            if (!isset($this->reportedUnreadable[$name])) {
                $this->reportedUnreadable[$name] = true;
                $this->log->warn('metric_unreadable', "Cannot read the {$name} metric on this computer; it is reported as 0");
            }
        }

        return new HeartbeatRequest(Version::CURRENT, $state, $metrics, [], [], $this->workspaces?->ready() ?? [], $events, 0, $goodbye);
    }

    /** @var array<string, true> */
    private array $reportedUnreadable = [];
    /** False while the disk is short (E3): the pool of E4 leases nothing then */
    private bool $leasingAllowed = true;

    public function leasingAllowed(): bool
    {
        return $this->leasingAllowed;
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
