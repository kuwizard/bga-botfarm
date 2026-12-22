<?php

declare(strict_types=1);

namespace Botfarm\Server\Clients;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Server\Releases\TargetVersion;
use Botfarm\Server\Scheduler\RunLifecycle;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;

/**
 * What the dashboard does to a client (F1): settings, commands, updates, retiring.
 *
 * A setting reaches the agent with its next heartbeat's reply (5 s). So does a command, which waits
 * in the queue while the client is offline.
 */
final class ClientService
{
    /** Settings that may be changed; `worker_budget_mb` is derived (§4.3), not stored. */
    public const array SETTINGS = ['max_workers', 'projects', 'paused', 'mem_floor_pct', 'offline_buffer_min', 'batch_size_override', 'auto_update'];

    /** Commands to send by hand: `cancel_jobs` belongs to the scheduler, `update_agent` to {@see update()}. */
    private const array BY_HAND = [
        CommandKind::Drain, CommandKind::Undrain, CommandKind::RestartAgent, CommandKind::FlushSpool,
        CommandKind::PurgeWorkspace, CommandKind::RestartMysql, CommandKind::CollectDiagnostics,
    ];

    private readonly Clients $clients;
    private readonly Commands $commands;
    private readonly Projects $projects;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->clients = new Clients($store);
        $this->commands = new Commands($store);
        $this->projects = new Projects($store);
    }

    /**
     * A client's settings, every key present.
     *
     * @return array<string, mixed>
     */
    public static function settingsOf(Client $client): array
    {
        $all = array_replace(Enrollment::DEFAULT_SETTINGS, ['batch_size_override' => null, 'auto_update' => true], $client->settings);

        return array_intersect_key($all, array_flip(self::SETTINGS));
    }

    /**
     * Changes the settings named; the others stay.
     *
     * @param array<string, mixed> $change
     * @return array<string, mixed> all of them, as they are now
     * @throws ProtocolException on an unknown setting or a bad value
     * @throws ClientError
     */
    public function change(int $id, array $change): array
    {
        $unknown = array_diff(array_keys($change), self::SETTINGS);
        if ($unknown !== []) {
            throw new ProtocolException('settings: unknown key ' . implode(', ', $unknown));
        }

        return $this->store->transaction(function () use ($id, $change): array {
            $settings = ClientSettings::fromArray(array_replace(self::settingsOf($this->active($id)), $change), 'settings');
            if ($settings->memFloorPct > 100) {
                throw new ProtocolException("settings.mem_floor_pct: expected at most 100, got {$settings->memFloorPct}");
            }
            foreach ($settings->projects as $name) {
                if ($name !== '*') {
                    $this->checkProject($name, 'settings.projects');
                }
            }
            $this->clients->setSettings($id, $settings->toArray());

            return self::settingsOf($this->active($id));
        });
    }

    /**
     * @param ?string $project only for `purge_workspace`: that project's workspaces; null = all of them
     * @return int the command's id
     * @throws ProtocolException on a kind that isn't sent by hand
     * @throws ClientError
     */
    public function command(int $id, CommandKind $kind, ?string $project = null): int
    {
        if (!in_array($kind, self::BY_HAND, true)) {
            throw new ProtocolException("command.kind: {$kind->value} is not sent by hand");
        }
        if ($project !== null) {
            if ($kind !== CommandKind::PurgeWorkspace) {
                throw new ProtocolException("command.project: only with purge_workspace, not {$kind->value}");
            }
            $this->checkProject($project, 'command.project');
        }

        return $this->send($id, $kind, $project === null ? [] : ['project' => $project]);
    }

    /**
     * @param ?string $version a published release; null = the target
     * @param string $mode `drain` (running games finish first) or `now`
     * @return int the command's id
     * @throws ProtocolException
     * @throws ClientError
     */
    public function update(int $id, ?string $version, string $mode): int
    {
        if (!in_array($mode, ['drain', 'now'], true)) {
            throw new ProtocolException("update.mode: expected one of drain|now, got \"{$mode}\"");
        }
        $release = $version === null ? (new TargetVersion($this->store, $this->clock))->get() : (new Releases($this->store))->get($version);
        if ($release === null) {
            throw new ClientError($version === null ? 'No target agent version is set; publish one with `farm agent publish`' : "No published agent {$version}");
        }

        return $this->send($id, CommandKind::UpdateAgent, ['version' => $release->version, 'sha256' => $release->sha256, 'mode' => $mode]);
    }

    /**
     * The client's token stops working and its games go back to the queue. Its history stays, and
     * enrolling again under the same name brings it back.
     *
     * @return int how many games went back
     * @throws ClientError
     */
    public function retire(int $id): int
    {
        return $this->store->transaction(function () use ($id): int {
            $client = $this->active($id);
            $now = $this->clock->now();
            $jobs = new Jobs($this->store);
            $lifecycle = new RunLifecycle($this->store);
            $released = $jobs->releaseClient($id);
            foreach (array_unique(array_map(static fn($job): string => $job->runId, $jobs->byIds($released))) as $runId) {
                $lifecycle->refresh($runId, $now); // a run being stopped may have waited for this client only
            }
            $this->clients->retire($id, $now);
            (new Events($this->store))->add($id, null, EventLevel::Info, 'client_retired',
                "{$client->name} was retired; " . count($released) . ' leased jobs back to pending', $now);

            return count($released);
        });
    }

    /** @param array<string, mixed> $args */
    private function send(int $id, CommandKind $kind, array $args): int
    {
        return $this->store->transaction(function () use ($id, $kind, $args): int {
            $this->active($id);

            return $this->commands->add($id, $kind->value, $args, $this->clock->now());
        });
    }

    private function active(int $id): Client
    {
        $client = $this->clients->get($id) ?? throw new ClientError("No client {$id}");

        return $client->retiredAt === null ? $client : throw new ClientError("Client {$client->name} is retired");
    }

    private function checkProject(string $name, string $where): void
    {
        if ($this->projects->byName($name) === null) {
            throw new ProtocolException("{$where}: no project named \"{$name}\"");
        }
    }
}
