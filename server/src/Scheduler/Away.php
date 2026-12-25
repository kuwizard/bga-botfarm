<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

use Botfarm\Common\Clock;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Ui\Sync;

/**
 * "I'm going offline" (§4.5 step 6): Pavel takes the Mac on a plane, and the clients must have enough
 * to play without it. While it is on:
 * - every active run is handed out at once, as if it had {@see HOURS} offline hours;
 * - no lease expires. The Mac may be open on the plane with no network: every client then looks lost,
 *   and giving their games to someone else would play them twice.
 *
 * It ends by the button, or by itself once the Mac has been away and clients have been heard from for
 * {@see BACK_AFTER_S} without a break: a minute of airport Wi-Fi is no return.
 */
final class Away
{
    public const float HOURS = 24.0;
    public const int BACK_AFTER_S = 600;

    /** `server_meta`: when it was turned on; the other keys exist only while it is. */
    public const string PREFIX = 'away.';
    private const string SINCE = 'away.since';
    /** When the Mac first slept or lost every client */
    private const string LEFT = 'away.left_at';
    /** Since when clients are heard from again */
    private const string BACK = 'away.back_since';
    /** + client id: when it last asked for games and there were none left for it */
    private const string TOOK = 'away.took.';

    private readonly Meta $meta;
    private readonly Runs $runs;
    private readonly Jobs $jobs;
    private readonly Clients $clients;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->meta = new Meta($store);
        $this->runs = new Runs($store);
        $this->jobs = new Jobs($store);
        $this->clients = new Clients($store);
    }

    public function isOn(): bool
    {
        return $this->meta->get(self::SINCE) !== null;
    }

    public function start(): void
    {
        $this->store->transaction(function (): void {
            if (!$this->isOn()) {
                $this->meta->set(self::SINCE, Time::format($this->clock->now()));
            }
        });
    }

    public function stop(): void
    {
        $this->store->transaction(function (): void {
            if ($this->meta->get(self::LEFT) !== null) {
                // As after a start (D-BF-11): the leases ran out meanwhile, and each client gets
                // 2 min to say which games it still holds
                $this->meta->set(Ticker::STARTED_KEY, Time::format($this->clock->now()));
            }
            foreach (array_keys($this->meta->withPrefix(self::PREFIX)) as $key) {
                $this->meta->delete($key);
            }
        });
    }

    /** The client asked, and there was nothing (more) for it: it has its games, and their code. */
    public function took(Client $client): void
    {
        if ($this->isWaitingFor($client, $this->newestRun())) {
            $this->meta->set(self::TOOK . $client->id, Time::format($this->clock->now()));
        }
    }

    /** There may be games again for clients that asked in vain: who may play a run was changed. */
    public function askAgain(): void
    {
        foreach (array_keys($this->meta->withPrefix(self::TOOK)) as $key) {
            $this->meta->delete($key);
        }
    }

    /**
     * Called by each tick.
     *
     * @param bool $woke the Mac slept until now
     * @return bool it ended: the Mac is back
     */
    public function tick(bool $woke, \DateTimeImmutable $startedAt): bool
    {
        return $this->store->transaction(function () use ($woke, $startedAt): bool {
            if (!$this->isOn()) {
                return false;
            }
            $now = $this->clock->now();
            $states = array_map(static fn(Client $c): ClientState => ClientStatus::of($c, $now, $startedAt)->state, $this->clients->all());
            $isAlone = !in_array(ClientState::Online, $states, true);
            // Lagging clients may only be late, so they don't make the Mac gone
            if ($this->meta->get(self::LEFT) === null && ($woke || ($isAlone && !in_array(ClientState::Lagging, $states, true)))) {
                $this->meta->set(self::LEFT, Time::format($now));
            }
            if ($this->meta->get(self::LEFT) === null) {
                return false;
            }
            if ($isAlone) {
                $this->meta->delete(self::BACK);

                return false;
            }
            $back = $woke ? null : $this->meta->get(self::BACK);
            if ($back === null) {
                $this->meta->set(self::BACK, Time::format($now));

                return false;
            }
            if ($now->getTimestamp() - Time::parse($back)->getTimestamp() < self::BACK_AFTER_S) {
                return false;
            }
            $this->stop();

            return true;
        });
    }

    /**
     * For the dashboard; null while it is off.
     *
     * @return ?array{since: string, left: bool, waiting: list<string>, pending: int} `waiting`: the clients
     *         still taking games; `pending`: the games nobody will have
     */
    public function toArray(): ?array
    {
        $since = $this->meta->get(self::SINCE);
        if ($since === null) {
            return null;
        }
        $now = $this->clock->now();
        $startedAt = Sync::serverStart($this->meta, $now);
        $newest = $this->newestRun();
        $waiting = [];
        foreach ($newest === null ? [] : $this->clients->all() as $client) {
            if (ClientStatus::of($client, $now, $startedAt)->mayLease() && ($client->settings['max_workers'] ?? null) !== 0
                && $this->isWaitingFor($client, $newest)) {
                $waiting[] = $client->name;
            }
        }
        $pending = 0;
        foreach ($this->activeRuns() as $run) {
            $pending += $this->jobs->pendingCount($run->id);
        }

        return ['since' => $since, 'left' => $this->meta->get(self::LEFT) !== null, 'waiting' => $waiting, 'pending' => $pending];
    }

    /** It hasn't asked in vain since the newest run was made. Within the same second, better ask again. */
    private function isWaitingFor(Client $client, ?string $newestRun): bool
    {
        $took = $this->meta->get(self::TOOK . $client->id);

        return $took === null || ($newestRun !== null && $took <= $newestRun);
    }

    /** When the newest run with games to hand out was made */
    private function newestRun(): ?string
    {
        $run = $this->activeRuns()[0] ?? null;

        return $run === null ? null : Time::format($run->createdAt);
    }

    /** @return list<\Botfarm\Server\Store\Record\Run> newest first */
    private function activeRuns(): array
    {
        return $this->runs->all([RunStatus::Queued, RunStatus::Running]);
    }
}
