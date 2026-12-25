<?php

declare(strict_types=1);

namespace Botfarm\Agent;

use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Guard\Diagnostics;
use Botfarm\Agent\Guard\MemoryGuard;
use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Agent\Mysql\MysqlManager;
use Botfarm\Agent\Runtime\Runtime;
use Botfarm\Agent\System\PowerSwitch;
use Botfarm\Agent\Update\Updater;
use Botfarm\Agent\Workers\Work;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\AgentState;
use Botfarm\Common\Protocol\AgentTarget;
use Botfarm\Common\Protocol\ClientInfo;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\Command;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\Goodbye;
use Botfarm\Common\Protocol\GoodbyeReason;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\HeartbeatResponse;
use Botfarm\Common\Protocol\Metrics;
use Botfarm\Common\Protocol\Patterns;
use Botfarm\Common\Protocol\PowerMode;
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
 * - Updates (E7): the {@see Updater} fetches and tests a release while the games go on. Then no new
 *   batch starts, and when the running ones are done (`mode: now`: at once) the agent switches to
 *   it, says goodbye with `reason: restart` and exits 75, for the launcher to start the new one.
 *   `restart_agent` does the same without a new release.
 * - `power_off` (H6): the held games are finished and sent, the clock is set, the goodbye says until when,
 *   and the {@see PowerSwitch} does the rest. Whatever goes wrong before the goodbye, the computer stays on
 *   and plays on. After a sleep the same agent goes on; after an off, the next start is a normal one.
 * - The other commands are acked `failed: …`: this agent doesn't know them yet (§4.8). An id
 *   that comes again is acked with the same outcome.
 * - On SIGTERM/SIGINT it stops the workers, sends the finished results and then the goodbye
 *   (`state: stopping`, `reason: shutdown`), 3 s timeouts each, and exits (§4.3).
 */
final class Agent
{
    /** `run`'s exit code when it wants to be started again (EX_TEMPFAIL) */
    public const int EXIT_RESTART = 75;
    public const float TICK_S = 0.25;
    public const int HEARTBEAT_EVERY_S = 5;
    public const float GOODBYE_TIMEOUT_S = 3.0;
    /** The server unreachable for this long is a warning: the server calls a client lost after the same time */
    public const int UNREACHABLE_WARN_S = 60;
    /** The loop's pause while a task is under way: the transfer itself waits for its bytes */
    public const float BUSY_TICK_S = 0.01;
    /**
     * `power_off` is given up when its time is nearer than this by the time the games are finished. Less than the
     * server's 3 min, as the command takes a few seconds to arrive; more than the root script's 2 min, which it
     * checks again after the goodbye.
     */
    public const int MIN_OFF_S = 150;
    /** How long systemd's stop signal may take after the computer was told to go off */
    public const int OFF_WAIT_S = 120;

    private bool $stopRequested = false;
    /** Stopping by itself, to be started again. A stop signal wins over it */
    private bool $restarting = false;
    private bool $signalled = false;
    /** `restart_agent` waits for its ack: unacked, the server would send it again after the restart */
    private bool $restartAsked = false;
    /** @var ?array{until: \DateTimeImmutable, mode: PowerMode} a `power_off` waiting for the held games */
    private ?array $powerOff = null;
    /** The server knows it is off: a second goodbye would say it is merely stopped */
    private bool $saidOff = false;
    private int $nextBeatAt = 0;
    private readonly Backoff $backoff;
    private readonly string $startedAt;
    private ?string $lastBeatAt = null;
    private ?string $lastOkAt = null;
    private ?string $lastError = null;
    /** When the first of the heartbeats that found no server was sent; null = the last one got an answer */
    private ?int $unreachableSince = null;
    private bool $unreachableWarned = false;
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
        private readonly ?Updater $updater = null,
        /** Sent until a heartbeat is accepted: PHP or MySQL may have changed since the last start (§4.5) */
        private ?HostInfo $unsentInfo = null,
        private readonly ?PowerSwitch $power = null,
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
            $this->signalled = true;
        });
        $this->log->info('agent_start', 'Agent ' . Version::CURRENT . ' started', ['pid' => $this->runtime->pid()]);
        $this->diagnostics?->previousBoot();
        $this->updater?->start();
        $this->startMysql();
        $this->work?->start();
        while (!$this->stopRequested) {
            $this->tick();
            if (!$this->stopRequested) {
                $this->runtime->sleep($this->tasks->any() ? self::BUSY_TICK_S : self::TICK_S);
            }
        }
        if ($this->saidOff) {
            $this->log->info('agent_stop', 'Agent stopped: the computer goes off');

            return 0;
        }
        $restart = $this->restarting && !$this->signalled;
        $this->goodbye($restart ? GoodbyeReason::Restart : GoodbyeReason::Shutdown);

        return $restart ? self::EXIT_RESTART : 0;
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
        if ($this->powerOff === null) {
            $this->update();
        } else {
            $this->powerOffWhenDone($this->powerOff['until'], $this->powerOff['mode']);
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

    /** H6: nothing held, nothing to send, nothing on its way: set the clock, say goodbye, go. */
    private function powerOffWhenDone(\DateTimeImmutable $until, PowerMode $mode): void
    {
        if ($this->power === null || ($this->work?->held() ?? []) !== []
            || $this->tasks->running('lease') || $this->tasks->running('results') || $this->tasks->running('heartbeat')) {
            return;
        }
        $back = Time::format($until);
        if ($until->getTimestamp() - $this->clock->now()->getTimestamp() < self::MIN_OFF_S) {
            $this->stayOn("The games it held took until now, and it was to be back at {$back}");

            return;
        }
        $why = $this->power->set($until->getTimestamp());
        if ($why !== null) {
            $this->stayOn($why);

            return;
        }
        $events = $this->events->pending();
        try {
            $this->api->heartbeat($this->request(AgentState::Stopping, new Goodbye(GoodbyeReason::PowerOff, $back), $events), self::GOODBYE_TIMEOUT_S);
        } catch (ApiException $e) {
            // Off without a word it would be a lost client
            $this->stayOn("The server did not take the goodbye: {$e->errorCode}");

            return;
        }
        $this->events->sent(count($events));
        $this->writeStatus(AgentState::Stopping);
        $this->log->info('power_off', "Going off ({$mode->value}) until {$back}");
        $this->saidOff = true;
        $why = $this->power->go($mode, $until->getTimestamp());
        // No heartbeat while it waits: that would tell the server it is back
        // Also a while after an error: the stop signal ends the script too, and may reach it first
        $wait = $mode === PowerMode::Sleep ? 0 : ($why === null ? self::OFF_WAIT_S : 5);
        for ($waited = 0; $waited < $wait && !$this->signalled(); $waited++) {
            $this->runtime->sleep(1.0);
        }
        if ($mode === PowerMode::Off) {
            $why ??= 'It was told to switch off, and did not';
        }
        if ($this->signalled()) {
            return;
        }
        $this->saidOff = false;
        $this->nextBeatAt = 0;
        if ($why !== null) {
            $this->stayOn($why);

            return;
        }
        $this->powerOff = null;
        $this->work?->finish(false);
        $this->log->info('power_back', 'Awake again');
    }

    /** A method, not the property: the signal handler changes it behind the loop's back. */
    private function signalled(): bool
    {
        return $this->signalled;
    }

    private function stayOn(string $why): void
    {
        $this->powerOff = null;
        $this->work?->finish(false);
        $this->log->warn('power_off_failed', "Not switched off, and playing on: {$why}");
    }

    /** @return ?string null = under way; else why not */
    private function startPowerOff(Command $command): ?string
    {
        $until = $command->args['until'] ?? null;
        $mode = PowerMode::tryFrom(is_string($command->args['mode'] ?? null) ? $command->args['mode'] : '');
        if ($mode === null || !is_string($until) || !Time::isValid($until)) {
            return 'power_off needs a time, and mode off or sleep';
        }
        if ($this->updater?->ready() ?? false) {
            return 'an update is under way; try again in a minute';
        }
        $until = Time::parse($until);
        // Also a command that comes again after the computer was off
        if ($until->getTimestamp() - $this->clock->now()->getTimestamp() < self::MIN_OFF_S) {
            return "it was to be back at {$command->args['until']}, which is too soon";
        }
        // Asked now, not when the games are finished: the page can say so at once
        $state = $this->power?->state() ?? 'the installer did not allow it on this computer';
        if ($state !== ClientInfo::POWER_READY) {
            return $state;
        }
        $this->powerOff = ['until' => $until, 'mode' => $mode];
        $this->work?->finish(true);

        return null;
    }

    /** §7.7: fetch what is wanted, then hand over once the workers are done. */
    private function update(): void
    {
        if ($this->updater === null || $this->stopRequested) {
            return;
        }
        $this->updater->tick($this->tasks);
        $ready = $this->updater->ready();
        $this->work?->standBy($ready);
        // An ack on its way is let through, or the server would send the command again
        if (!$ready || $this->tasks->running('heartbeat')) {
            return;
        }
        // A lease cut off would leave its jobs held without their code until the leases expire
        $quiet = ($this->work?->quiet() ?? true) && !$this->tasks->running('lease') && !$this->tasks->running('results');
        if (($quiet || $this->updater->now()) && $this->updater->activate()) {
            $this->restarting = true;
            $this->stopRequested = true;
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
        $state = ($this->updater?->ready() ?? false) ? AgentState::Updating : ($this->work?->state() ?? AgentState::Idle);
        $request = $this->request($state, null, $events);
        try {
            $reply = $this->api->heartbeat($request);
        } catch (ApiException $e) {
            $this->failed($e, $now->getTimestamp());
            $this->nextBeatAt = $now->getTimestamp() + $this->backoff->next();
            $this->writeStatus($state);

            return;
        }
        $this->events->sent(count($events));
        $this->unsentInfo = null;
        $this->backoff->reset();
        if ($this->lastError !== null) {
            $this->log->info('server_back', 'The server answers again');
        }
        $this->lastError = null;
        $this->unreachableSince = null;
        $this->lastOkAt = $this->lastBeatAt;
        $this->nextBeatAt = $now->getTimestamp() + self::HEARTBEAT_EVERY_S;
        $this->settings = $reply->settings->toArray();
        $this->clientSettings = $reply->settings;
        $this->writeStatus($state);
        $this->updater?->follow($reply->agentTarget, $reply->settings->autoUpdate);
        $this->handleCommands($reply);
    }

    /**
     * Logged once per kind of failure, not on every retry: a night without the server would
     * otherwise fill the log, and the events, with the same line.
     *
     * A server that can't be reached is a warning only after UNREACHABLE_WARN_S. A connection over the
     * internet drops for a few seconds a few times a day, and the next try gets through: that is only
     * in the agent's own log (an info line is no event).
     */
    private function failed(ApiException $e, int $now): void
    {
        $what = "{$e->errorCode}" . ($e->status > 0 ? " ({$e->status})" : '');
        $isNew = $this->lastError !== $what;
        $this->lastError = $what;
        if ($e->errorCode === 'unreachable') {
            if ($this->unreachableSince === null) {
                $this->unreachableSince = $now;
                $this->unreachableWarned = false;
                $this->log->info('heartbeat_missed', "Heartbeat missed, trying again: {$e->getMessage()}");
            }
            $away = $now - $this->unreachableSince;
            if ($away >= self::UNREACHABLE_WARN_S && !$this->unreachableWarned) {
                $this->unreachableWarned = true;
                $this->log->warn('heartbeat_failed', "Heartbeats failed for {$away} s: {$what}: {$e->getMessage()}");
            }

            return;
        }
        $this->unreachableSince = null;
        if (!$isNew) {
            return;
        }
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

            return;
        }
        if ($this->restartAsked) {
            $this->restarting = true;
            $this->stopRequested = true;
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
        } elseif ($command->knownKind() === CommandKind::UpdateAgent && $this->updater !== null) {
            $version = $command->args['version'] ?? null;
            $sha256 = $command->args['sha256'] ?? null;
            $mode = $command->args['mode'] ?? 'drain';
            if (!is_string($version) || !is_string($sha256) || preg_match(Patterns::SHA256, $sha256) !== 1 || !in_array($mode, ['drain', 'now'], true)) {
                $outcome = 'failed: update_agent needs a version, its sha256, and mode drain or now';
            } else {
                // Done means under way: a failure later is an `update_failed` event
                $why = $this->updater->request(new AgentTarget($version, $sha256), $mode === 'now');
                if ($why === null) {
                    return 'done';
                }
                $outcome = "failed: {$why}";
            }
        } elseif ($command->knownKind() === CommandKind::RestartAgent && $this->updater !== null) {
            if ($this->powerOff !== null) {
                $outcome = 'failed: it is about to go off; End drain cancels that';
            } elseif ($this->updater->supervised()) {
                $this->restartAsked = true;

                return 'done';
            } else {
                $outcome = 'failed: this agent was not started by the launcher, so nothing would start it again';
            }
        } elseif ($command->knownKind() === CommandKind::PowerOff && $this->power !== null) {
            $why = $this->startPowerOff($command);
            if ($why === null) {
                return 'done';
            }
            $outcome = "failed: {$why}";
        } elseif (in_array($command->knownKind(), [CommandKind::Drain, CommandKind::Undrain], true) && $this->work !== null) {
            $this->work->drain($command->knownKind() === CommandKind::Drain);
            if ($command->knownKind() === CommandKind::Undrain && $this->powerOff !== null) {
                $this->powerOff = null;
                $this->work->finish(false);
                $this->log->info('power_off_cancelled', 'It stays on: `undrain` cancelled the power_off');
            }

            return 'done';
        } else {
            $outcome = "failed: {$command->kind} is not supported by agent " . Version::CURRENT;
        }
        $this->log->warn('command_failed', "Command {$command->id}: {$outcome}");

        return $outcome;
    }

    /** §4.3's goodbye: the last heartbeat, 3 s at most, whether or not it gets through. */
    private function goodbye(GoodbyeReason $reason): void
    {
        $this->work?->shutdown($this->runtime, self::GOODBYE_TIMEOUT_S, $reason === GoodbyeReason::Restart && ($this->updater?->now() ?? false));
        $request = $this->request(AgentState::Stopping, new Goodbye($reason), $this->events->pending());
        try {
            $this->api->heartbeat($request, self::GOODBYE_TIMEOUT_S);
            if ($reason === GoodbyeReason::Shutdown) {
                $this->work?->shutdownAccepted();
            }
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
            $this->unsentInfo?->toClientInfo(),
            Time::format($this->clock->now()),
            $this->power?->logins(),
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
