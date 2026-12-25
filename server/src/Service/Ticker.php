<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\AutoOff;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Export\Exporter;
use Botfarm\Server\Notify\Notify;
use Botfarm\Server\Scheduler\Away;
use Botfarm\Server\Scheduler\RunLifecycle;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\Store;

/**
 * `botfarm-server tick` (B5): the server's housekeeping, every 5 s.
 * - expires leases (§4.4) and refreshes the active runs' statuses;
 * - writes `client_lost` when a client becomes lost (§4.3) and `client_back` when it returns;
 * - switches off the clients that have nothing to do, where their settings say so ({@see AutoOff}, H7);
 * - exports new results to the game repos' `runs.jsonl` (D-BF-7, C4);
 * - prunes metrics older than 14 days and events older than 30, once an hour;
 * - holds `caffeinate` while a run is `running` (D-BF-11);
 * - calls {@see Notify} (F5).
 *
 * **The server may sleep** (D-BF-11). The 2-min grace in which nobody is declared lost and no
 * lease expires counts from `started_at` in `server_meta`. `serve` sets it when the server starts;
 * a Mac that sleeps and wakes restarts nothing, so the ticker sets it again when the gap between
 * two of its ticks is over a minute (Pavel, 2026-12-05). Otherwise every client would be lost, and
 * every lease expired, in the first tick after a night with the lid closed.
 */
final class Ticker
{
    public const int INTERVAL_S = 5;
    /** A gap between ticks longer than this means the Mac slept (or the ticker was stopped). */
    public const int WAKE_GAP_S = 60;
    public const int PRUNE_EVERY_S = 3600;
    public const int METRICS_KEEP_DAYS = 14;
    public const int EVENTS_KEEP_DAYS = 30;

    /** `server_meta`: when the server started or woke, the base of D-BF-11's grace. */
    public const string STARTED_KEY = 'started_at';
    public const string LAST_TICK_KEY = 'ticker.last_tick';
    public const string CAFFEINATE_KEY = 'ticker.caffeinate_pid';

    private const array LOST_KINDS = ['client_lost', 'client_back'];

    private readonly Meta $meta;
    private readonly Runs $runs;
    private readonly Clients $clients;
    private readonly Events $events;
    private readonly Metrics $metrics;
    private readonly Scheduler $scheduler;
    private readonly RunLifecycle $lifecycle;
    private readonly Away $away;
    private readonly Exporter $exporter;
    private readonly AutoOff $autoOff;
    private ?\DateTimeImmutable $lastTick = null;
    private ?\DateTimeImmutable $lastPrune = null;
    private bool $stopping = false;

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly Caffeinate $caffeinate,
        private readonly Notify $notify,
    ) {
        $this->meta = new Meta($store);
        $this->runs = new Runs($store);
        $this->clients = new Clients($store);
        $this->events = new Events($store);
        $this->metrics = new Metrics($store);
        $this->scheduler = new Scheduler($store, $clock);
        $this->lifecycle = new RunLifecycle($store);
        $this->away = new Away($store, $clock);
        $this->exporter = new Exporter($store, $clock, $log);
        $this->autoOff = new AutoOff($store, $clock);
    }

    /**
     * Ticks every {@see INTERVAL_S} until SIGTERM/SIGINT (or `$ticks` ticks, for tests). A tick
     * that throws (the database locked too long) is logged, and the next one tries again.
     */
    public function run(Os $os, ?int $ticks = null): void
    {
        $os->onStop(function (): void {
            $this->stopping = true;
        });
        $this->log->info('ticker_started', 'Ticker started', ['pid' => $os->pid()]);
        for ($n = 0; !$this->stopping && ($ticks === null || $n < $ticks); $n++) {
            try {
                $report = $this->tick();
                if (!$report->isEmpty()) {
                    $this->log->info('tick', 'Tick', $report->toArray());
                }
            } catch (\Throwable $e) {
                $this->log->error('tick_failed', 'A tick failed; the next one tries again', ['exception' => $e]);
            }
            // In slices, so a stop signal is acted on within half a second
            for ($slept = 0.0; !$this->stopping() && $slept < self::INTERVAL_S && ($ticks === null || $n + 1 < $ticks); $slept += 0.5) {
                $os->sleep(0.5);
            }
        }
        $this->caffeinate->release();
        $this->meta->delete(self::CAFFEINATE_KEY);
        $this->log->info('ticker_stopped', 'Ticker stopped');
    }

    /** A method, not the property: the signal handler changes it behind the loop's back. */
    private function stopping(): bool
    {
        return $this->stopping;
    }

    public function tick(): TickReport
    {
        $now = $this->clock->now();
        [$startedAt, $woke] = $this->startedAt($now);
        $this->lastTick = $now;
        if ($this->away->tick($woke, $startedAt)) {
            $startedAt = $now;
            $this->log->info('away_ended', 'The Mac is back online: games are handed out as usual again');
        }

        $expired = $this->scheduler->expireLeases($startedAt);
        $finished = $this->refreshRuns($now);
        [$lost, $back] = $this->clientTransitions($now, $startedAt);
        $this->switchOffIdle($startedAt);
        $exported = $this->exporter->pending()->lines;
        $pruned = $this->prune($now);
        $caffeinatePid = $this->runs->all([RunStatus::Running]) !== [] ? $this->caffeinate->hold() : null;
        if ($caffeinatePid === null) {
            $this->caffeinate->release();
        }
        $this->meta->set(self::CAFFEINATE_KEY, $caffeinatePid === null ? null : (string) $caffeinatePid);
        $this->meta->set(self::LAST_TICK_KEY, Time::format($now));
        $this->notify->afterTick($now);

        return new TickReport($woke, $expired, $finished, $lost, $back, $pruned, $caffeinatePid, $exported);
    }

    /** @return array{\DateTimeImmutable, bool} the server's start (or wake) time, and whether it is now */
    private function startedAt(\DateTimeImmutable $now): array
    {
        if ($this->lastTick !== null && $now->getTimestamp() - $this->lastTick->getTimestamp() > self::WAKE_GAP_S) {
            $this->meta->set(self::STARTED_KEY, Time::format($now));
            $this->log->info('server_woke', 'No tick for ' . ($now->getTimestamp() - $this->lastTick->getTimestamp())
                . ' s: the Mac slept. Clients get 2 min to call in before anyone is lost', ['last_tick' => Time::format($this->lastTick)]);

            return [$now, true];
        }
        $stored = $this->meta->get(self::STARTED_KEY);
        if ($stored === null || !Time::isValid($stored)) {
            // The ticker runs without `serve` (or before it): count from now
            $this->meta->set(self::STARTED_KEY, Time::format($now));

            return [$now, false];
        }

        return [Time::parse($stored), false];
    }

    /**
     * Results finish most runs as they come in; this catches the rest (a paused run whose last
     * jobs finished, a `stopping` run whose holders went quiet).
     *
     * @return array<string, string>
     */
    private function refreshRuns(\DateTimeImmutable $now): array
    {
        $finished = [];
        foreach ($this->runs->all([RunStatus::Queued, RunStatus::Running, RunStatus::Paused, RunStatus::Stopping]) as $run) {
            $status = $this->store->transaction(fn(): ?RunStatus => $this->lifecycle->refresh($run->id, $now));
            if ($status !== null && $status !== $run->status) {
                $finished[$run->id] = $status->value;
            }
        }

        return $finished;
    }

    /**
     * `client_lost` once when a client becomes lost (or offline by time), `client_back` once when
     * it is heard from again. Which one was last is read from `events`, so a restarted ticker
     * neither repeats nor misses one. A client that said goodbye on shutdown isn't lost: its
     * `client_stopped` was written by the heartbeat (§4.3), and F5 sends no alert for it.
     *
     * @return array{list<string>, list<string>}
     */
    private function clientTransitions(\DateTimeImmutable $now, \DateTimeImmutable $startedAt): array
    {
        $lost = [];
        $back = [];
        foreach ($this->clients->all() as $client) {
            $status = ClientStatus::of($client, $now, $startedAt);
            $isLost = $status->lostSince !== null;
            $last = $this->events->lastOfKinds($client->id, self::LOST_KINDS);
            $knownLost = $last?->kind === 'client_lost';
            if ($isLost && !$knownLost) {
                $seen = $client->lastSeen === null ? 'never heard from' : 'last seen ' . Time::format($client->lastSeen);
                $text = $status->offUntil === null
                    ? "{$client->name} is lost: {$seen}"
                    : "{$client->name} did not come back: it was off until " . Time::format($status->offUntil);
                $this->events->add($client->id, null, EventLevel::Warn, 'client_lost', $text, $now);
                $lost[] = $client->name;
            } elseif (!$isLost && $last !== null && $knownLost) {
                $minutes = intdiv($now->getTimestamp() - $last->at->getTimestamp(), 60);
                $this->events->add($client->id, null, EventLevel::Info, 'client_back', "{$client->name} is back after {$minutes} min", $now);
                $back[] = $client->name;
            }
        }

        return [$lost, $back];
    }

    /** In one transaction each: a lease or a new run between looking and telling it would be missed. */
    private function switchOffIdle(\DateTimeImmutable $startedAt): void
    {
        foreach ($this->clients->all() as $client) {
            if (($client->settings['off_after_min'] ?? null) === null) {
                continue;
            }
            $isOff = $this->store->transaction(fn(): bool => $this->autoOff->tick($this->clients->get($client->id) ?? $client, $startedAt));
            if ($isOff) {
                $this->log->info('auto_off', "{$client->name} has nothing to do and was told to go off");
            }
        }
    }

    /** @return ?array{metrics: int, events: int} */
    private function prune(\DateTimeImmutable $now): ?array
    {
        if ($this->lastPrune !== null && $now->getTimestamp() - $this->lastPrune->getTimestamp() < self::PRUNE_EVERY_S) {
            return null;
        }
        $this->lastPrune = $now;

        return [
            'metrics' => $this->metrics->pruneBefore($now->modify('-' . self::METRICS_KEEP_DAYS . ' days')),
            'events' => $this->events->pruneBefore($now->modify('-' . self::EVENTS_KEEP_DAYS . ' days')),
        ];
    }
}
