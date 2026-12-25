<?php

declare(strict_types=1);

namespace Botfarm\Server\Clients;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\AgentTarget;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Protocol\GoodbyeReason;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\HeartbeatResponse;
use Botfarm\Common\Protocol\PowerMode;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Common\Time;
use Botfarm\Server\Projects\Manifest;
use Botfarm\Server\Scheduler\ProjectRules;
use Botfarm\Server\Store\ClientPower;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Store\StoreException;
use Botfarm\Server\Ui\Sync;

/**
 * `/heartbeat` (§4.3, B3), every 5 s from each agent, and the goodbye, its last one.
 *
 * It records the client's state, the metrics minute, the events, and extends the leases of the
 * jobs it holds (§4.4); it replies with the settings, the commands due and the agent target.
 */
final class Heartbeats
{
    /** §4.4: a heartbeat's `held` pushes each lease to now + 5 min. */
    public const int LEASE_EXTENSION_S = 300;

    /** §4.3: a `restart` goodbye shows the client `restarting` for up to 2 min. */
    public const int RESTART_GRACE_S = 120;

    /** H7: two clocks may differ by this much when a client comes back at its time. */
    private const int EARLY_S = 30;

    /** `server_meta` key of the agent version clients should run (§7.7). */
    public const string TARGET_KEY = 'target_agent_version';

    private readonly Clients $clients;
    private readonly Metrics $metrics;
    private readonly Events $events;
    private readonly Jobs $jobs;
    private readonly Meta $meta;
    private readonly Releases $releases;
    private readonly CommandDelivery $commands;
    private readonly ClientPower $power;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->clients = new Clients($store);
        $this->metrics = new Metrics($store);
        $this->events = new Events($store);
        $this->jobs = new Jobs($store);
        $this->meta = new Meta($store);
        $this->releases = new Releases($store);
        $this->commands = new CommandDelivery($store);
        $this->power = new ClientPower($store);
    }

    public function receive(Client $client, HeartbeatRequest $heartbeat): HeartbeatResponse
    {
        return $this->store->transaction(function () use ($client, $heartbeat): HeartbeatResponse {
            $now = $this->clock->now();
            $reason = $heartbeat->goodbye?->reason;

            $stored = $heartbeat->toArray();
            unset($stored['info']); // kept in clients.info, not in the latest heartbeat
            if ($reason === GoodbyeReason::Restart) {
                // Read by ClientStatus; the next heartbeat replaces the whole body, and with it this
                $stored['restarting_until'] = Time::format($now->modify('+' . self::RESTART_GRACE_S . ' seconds'));
            }
            $this->clients->recordHeartbeat($client->id, $now, $stored, $heartbeat->agentVersion);
            if ($heartbeat->info !== null) {
                $this->clients->setInfo($client->id, $heartbeat->info->toArray(), $heartbeat->agentVersion);
            }

            if ($reason === null) {
                $this->noteStart($client, $heartbeat, $now);
            }

            $m = $heartbeat->metrics;
            $this->metrics->record($client->id, $now, $m->cpuPct, $m->memAvailMb, $m->swapUsedMb, $m->phpRssMb, $m->mysqlRssMb, $m->workers);
            foreach ($heartbeat->events as $event) {
                // The agent's own time: an event may have waited in its spool while the server slept
                $this->events->add($client->id, null, $event->level, $event->kind, $event->text, Time::parse($event->time));
            }

            if ($reason === GoodbyeReason::Shutdown || $reason === GoodbyeReason::PowerOff) {
                // The agent killed its workers and won't resume what it held: back to the queue at
                // once, rather than after the 5-min lease. client_stopped, not client_lost: no alert
                $released = $this->jobs->releaseClient($client->id);
                $back = '; ' . count($released) . ' leased jobs back to pending';
                if ($heartbeat->goodbye->until !== null) {
                    $this->events->add($client->id, null, EventLevel::Info, 'client_off', "{$client->name} is off until {$heartbeat->goodbye->until}{$back}", $now);
                } else {
                    $this->events->add($client->id, null, EventLevel::Info, 'client_stopped', "{$client->name} stopped{$back}", $now);
                }
            } else {
                // A restart goodbye extends them too, once: the agent resumes them when it is back
                $this->jobs->extendLeases($client->id, $heartbeat->held, $now->modify('+' . self::LEASE_EXTENSION_S . ' seconds'));
            }
            if ($reason === GoodbyeReason::Restart) {
                $this->events->add($client->id, null, EventLevel::Info, 'client_restarting', "{$client->name} is restarting", $now);
            }

            return new HeartbeatResponse(
                Time::format($now),
                $this->settings($client),
                // An agent saying goodbye won't act on commands: they wait for its next start
                $reason === null ? $this->commands->take($client->id, $now) : [],
                $this->agentTarget(),
            );
        });
    }

    /**
     * H7: remembers when the client started or woke up, and whether its clock brought it back from `power_off`.
     *
     * @param Client $client as it was before this heartbeat
     */
    private function noteStart(Client $client, HeartbeatRequest $heartbeat, \DateTimeImmutable $now): void
    {
        $goodbye = $client->lastHeartbeat['goodbye'] ?? null;
        $goodbye = is_array($goodbye) ? $goodbye : [];
        $reason = $goodbye['reason'] ?? null;
        // `info` comes with an agent's first heartbeat, also after its own restart, which is no start of the computer
        $started = $reason === null ? $heartbeat->info !== null : $reason !== GoodbyeReason::Restart->value;
        if (!$started && $this->power->get($client->id)['on_since'] !== null) {
            return;
        }
        $this->power->started($client->id, $now);
        $until = $goodbye['until'] ?? null;
        if (!is_string($until) || !Time::isValid($until)) {
            return;
        }
        $mode = (new Commands($this->store))->lastOfKind($client->id, CommandKind::PowerOff->value)?->args['mode'] ?? null;
        $mode = PowerMode::tryFrom(is_string($mode) ? $mode : '');
        $late = $now->getTimestamp() - Time::parse($until)->getTimestamp();
        if ($mode === null || $late < -self::EARLY_S) {
            return; // before its time: somebody pressed the button, which says nothing about the clock
        }
        if ($late <= ClientStatus::BACK_GRACE_S) {
            $this->power->setCameBack($client->id, $mode, true);
        } elseif (Sync::serverStart($this->meta, $now)->getTimestamp() < Time::parse($until)->getTimestamp()) {
            // Not when the Mac slept meanwhile: it may have been on, with nobody to tell
            $this->power->setCameBack($client->id, $mode, false);
        }
    }

    private function settings(Client $client): ClientSettings
    {
        try {
            $stored = ClientSettings::fromArray($client->settings, "clients.settings of {$client->name}");
        } catch (ProtocolException $e) {
            // The server's own data, not the agent's fault: a 500, not a 400
            throw new StoreException($e->getMessage(), 0, $e);
        }

        return new ClientSettings(
            $stored->maxWorkers,
            $stored->projects,
            $stored->paused,
            $stored->memFloorPct,
            $stored->offlineBufferMin,
            $stored->batchSizeOverride,
            self::workerBudget($this->store, $stored->projects),
            $stored->autoUpdate,
            $stored->powerOff,
        );
    }

    /**
     * §4.3: the largest worker budget among the projects a client is allowed.
     *
     * @param list<string> $allowed
     */
    public static function workerBudget(Store $store, array $allowed): int
    {
        $largest = 0;
        foreach ((new Projects($store))->all() as $project) {
            if (in_array('*', $allowed, true) || in_array($project->name, $allowed, true)) {
                try {
                    $largest = max($largest, ProjectRules::of($project)->workerBudgetMb);
                } catch (StoreException) {
                    // One malformed manifest must not make every agent heartbeat fail.
                    continue;
                }
            }
        }

        // No registered/allowed project yet: the manifest's own default keeps auto-sizing usable.
        return $largest > 0 ? $largest : Manifest::DEFAULT_WORKER_BUDGET_MB;
    }

    /** null when no target is set, or its release isn't registered (yet). */
    private function agentTarget(): ?AgentTarget
    {
        $version = $this->meta->get(self::TARGET_KEY);
        $release = $version === null ? null : $this->releases->get($version);

        return $release === null ? null : new AgentTarget($release->version, $release->sha256);
    }
}
