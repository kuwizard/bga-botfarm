<?php

declare(strict_types=1);

namespace Botfarm\Server\Ui;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Scheduler\Speeds;
use Botfarm\Server\Clients\ClientService;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Releases\TargetVersion;
use Botfarm\Server\Scheduler\Away;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Event;
use Botfarm\Server\Store\Record\MetricMinute;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\Store;

/**
 * Everything the overview page needs, in one JSON (F1; the shape is in PLAN.md §8, "As built").
 *
 * The page polls it every 2 s, so it has an {@see etag()} that is much cheaper than the state itself.
 */
final class State
{
    /** `server_meta`: goes up on every write shown here (the triggers of migration 002). */
    public const string CHANGES_KEY = 'ui.changes';

    public const int RATE_WINDOW_S = 600;
    public const int SPARKLINE_MIN = 60;
    public const int FINISHED_RUNS = 10;
    public const int TOP_CLUSTERS = 3;
    public const int NEW_CLUSTERS = 20;

    /**
     * The events a client's card shows: those that leave something to do by hand. The agent gets over
     * the others by itself (a heartbeat, a worker, a killed process), and lost or offline is in the
     * card's status already. The client's page lists them all.
     */
    private const array ACTION_KINDS = [
        'disk_low', 'memory_paused', 'mysql_restart_failed', 'mysql_unavailable', 'power_off_failed',
        'rollback', 'update_failed', 'worker_start_failed',
    ];

    private readonly Meta $meta;
    private readonly Clients $clients;
    private readonly Runs $runs;
    private readonly Jobs $jobs;
    private readonly Results $results;
    private readonly Events $events;
    private readonly Metrics $metrics;
    private readonly Clusters $clusters;
    private readonly Codes $codes;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->meta = new Meta($store);
        $this->clients = new Clients($store);
        $this->runs = new Runs($store);
        $this->jobs = new Jobs($store);
        $this->results = new Results($store);
        $this->events = new Events($store);
        $this->metrics = new Metrics($store);
        $this->clusters = new Clusters($store);
        $this->codes = new Codes($store);
    }

    /**
     * Changes whenever the state would: with any write to it, and with what time alone changes, which
     * is a client going quiet (its status) and the windows of the rates and sparklines (the minute).
     *
     * Read it **before** {@see toArray()}: a write in between then shows up in the next poll, instead of
     * hiding behind an ETag that already counts it.
     */
    public function etag(\DateTimeZone $zone): string
    {
        $now = $this->clock->now();
        $startedAt = Sync::serverStart($this->meta, $now);
        $parts = [
            $this->meta->get(self::CHANGES_KEY),
            Metrics::minute($now),
            $zone->getName(),
            $this->meta->get(Ticker::STARTED_KEY),
            $this->meta->get(Heartbeats::TARGET_KEY),
            $this->meta->get(Sync::LAST_KEY),
            $this->meta->withPrefix(Away::PREFIX),
        ];
        foreach ($this->clients->all() as $client) {
            $status = ClientStatus::of($client, $now, $startedAt);
            $parts[] = [$client->id, $status->state->value, $status->restarting];
        }

        return substr(sha1(Json::encode($parts, 'state etag')), 0, 16);
    }

    /**
     * @param \DateTimeZone $zone the viewer's, for "today"
     * @return array<string, mixed>
     */
    public function toArray(\DateTimeZone $zone): array
    {
        $now = $this->clock->now();
        $startedAt = Sync::serverStart($this->meta, $now);
        $target = (new TargetVersion($this->store, $this->clock))->get()?->version;
        $clients = $this->describeClients($this->clients->all());
        $runs = $this->describe([
            ...$this->runs->all([RunStatus::Queued, RunStatus::Running, RunStatus::Paused, RunStatus::Stopping]),
            ...$this->runs->recentlyFinished(self::FINISHED_RUNS),
        ], self::TOP_CLUSTERS);
        $active = array_filter($runs, static fn(array $run): bool => $run['finished_at'] === null);
        $lastSync = $this->meta->get(Sync::LAST_KEY);

        return [
            'server' => ['time' => Time::format($now), 'started_at' => Time::format($startedAt), 'last_tick' => $this->meta->get(Ticker::LAST_TICK_KEY)],
            'agent_target' => $target,
            'agent_target_label' => $target === null ? null : (new Releases($this->store))->label($target),
            'totals' => [
                'games_today' => array_sum($this->results->countsSince($now->setTimezone($zone)->setTime(0, 0))),
                'active_runs' => count($active),
                'clients_online' => count(array_filter($clients, static fn(array $c): bool => $c['state'] === ClientState::Online->value)),
                'clients' => count($clients),
            ],
            'projects' => array_map(self::project(...), (new Projects($this->store))->all()),
            'clients' => $clients,
            'runs' => $runs,
            'new_clusters' => $this->clusters->withNewFailures($now->modify('-24 hours'), self::NEW_CLUSTERS),
            'away' => (new Away($this->store, $this->clock))->toArray(),
            'last_sync' => $lastSync === null ? null : self::lastSync($lastSync),
        ];
    }

    /** @return array<string, mixed> the report as Sync answered it: no errors is `{}` there, and must not become `[]` */
    private static function lastSync(string $json): array
    {
        $report = Json::decodeObject($json, 'the last sync');
        if (is_array($report['export'] ?? null)) {
            $report['export']['errors'] = (object) ($report['export']['errors'] ?? []);
        }

        return $report;
    }

    /** @return array{name: string, title: ?string, env_allowed: list<mixed>} what the "New run" form needs */
    private static function project(Project $project): array
    {
        $bot = $project->manifest['bot'] ?? null;
        $allowed = is_array($bot) ? ($bot['env_allowed'] ?? null) : null;

        return ['name' => $project->name, 'title' => $project->title, 'env_allowed' => is_array($allowed) ? array_values($allowed) : []];
    }

    /**
     * Clients as the overview's cards and the top of the client page show them.
     *
     * @param list<Client> $clients
     * @return list<array<string, mixed>> in the order given
     */
    public function describeClients(array $clients): array
    {
        $now = $this->clock->now();
        $startedAt = Sync::serverStart($this->meta, $now);
        $target = (new TargetVersion($this->store, $this->clock))->get()?->version;
        $releases = new Releases($this->store);
        $held = $this->jobs->leasedCountsByClient();
        $since = $now->modify('-' . self::SPARKLINE_MIN . ' minutes');
        $speeds = new Speeds($this->results);
        $fleet = $this->clients->all();

        return array_map(function (Client $client) use ($now, $startedAt, $target, $releases, $held, $since, $speeds, $fleet): array {
            $status = ClientStatus::of($client, $now, $startedAt);
            $heartbeat = $client->lastHeartbeat ?? [];
            // The last heartbeat of a client that is gone says what it did then, not what it does now
            $isHere = in_array($status->state, [ClientState::Online, ClientState::Lagging], true);

            $project = $isHere ? $this->jobs->mainProjectOf($client->id) : null;
            $speed = $project === null ? null : $speeds->relative($client, $fleet, $project);

            return [
                'id' => $client->id,
                'name' => $client->name,
                'location' => $client->location,
                'state' => $status->state->value,
                'off_until' => $status->state === ClientState::Off ? self::time($status->offUntil) : null,
                'restarting' => $status->restarting,
                'paused' => $status->paused,
                'draining' => $status->draining,
                'updating' => $status->updating,
                'memory_paused' => $status->memoryPaused,
                'last_seen' => self::time($client->lastSeen),
                'agent_version' => $client->agentVersion,
                'agent_label' => $client->agentVersion === null ? null : $releases->label($client->agentVersion),
                'on_target' => $target === null || $client->agentVersion === $target,
                'settings' => ClientService::settingsOf($client),
                'metrics' => $heartbeat['metrics'] ?? null,
                'relative_speed' => $speed === null ? null : round($speed, 1),
                'held' => $held[$client->id] ?? 0,
                'running' => $isHere && is_array($heartbeat['running'] ?? null) ? count($heartbeat['running']) : 0,
                'spooled' => $heartbeat['spooled'] ?? 0,
                'sparkline' => array_map(self::minute(...), $this->metrics->forClient($client->id, $since)),
                'last_event' => self::event($this->events->last($client->id)),
                'last_warning' => self::event($this->events->lastOfKinds($client->id, self::ACTION_KINDS)),
            ];
        }, $clients);
    }

    /**
     * Runs as the overview's rows and the run page's header show them.
     *
     * @param list<Run> $runs
     * @param ?int $clusterLimit the biggest clusters of each run; null = all of them
     * @return list<array<string, mixed>> in the order given
     */
    public function describe(array $runs, ?int $clusterLimit): array
    {
        $now = $this->clock->now();
        $projects = [];
        foreach ((new Projects($this->store))->all() as $project) {
            $projects[$project->id] = $project->name;
        }
        $ids = array_map(static fn(Run $run): string => $run->id, $runs);
        $tallies = $this->results->tallies($ids);
        $clusters = $this->clusters->ofRuns($ids);
        $recent = $this->results->countsSince($now->modify('-' . self::RATE_WINDOW_S . ' seconds'));
        $names = [Results::IMPORTED_CLIENT => null];
        foreach ($this->clients->all(withRetired: true) as $client) {
            $names[$client->id] = $client->name;
        }

        return array_map(function (Run $run) use ($now, $projects, $tallies, $clusters, $recent, $names, $clusterLimit): array {
            $byClient = $tallies[$run->id] ?? [];
            $states = $this->jobs->countsByState($run->id);
            $rate = $run->finishedAt === null ? self::rate($run, $recent[$run->id] ?? 0, $now) : 0.0;
            $left = $states['pending'] + $states['leased'];

            return [
                'id' => $run->id,
                'project' => $projects[$run->projectId],
                'code' => $this->codes->get($run->codeId)?->code,
                'status' => $run->status->value,
                'priority' => $run->priority,
                'weight' => $run->weight,
                'seeds' => $run->seeds,
                'env' => (object) $run->env,
                'only' => $run->onlyFilter,
                'clients' => $run->clients,
                'offline_hours' => $run->offlineHours,
                'origin' => $run->origin,
                'note' => $run->note,
                'created_at' => self::time($run->createdAt),
                'started_at' => self::time($run->startedAt),
                'finished_at' => self::time($run->finishedAt),
                'total' => $run->total,
                'counts' => [
                    'pass' => array_sum(array_column($byClient, 'pass')),
                    'fail' => array_sum(array_column($byClient, 'fail')),
                    'error' => $states['error'],
                    'leased' => $states['leased'],
                    'pending' => $states['pending'],
                    'cancelled' => $states['cancelled'],
                ],
                'by_client' => array_map(
                    static fn(int $id, array $n): array => ['client' => $names[$id] ?? null, ...$n],
                    array_keys($byClient),
                    $byClient,
                ),
                'eta' => $run->status === RunStatus::Running && $rate > 0.0
                    ? self::time($now->modify('+' . (int) ceil($left / $rate * 60) . ' seconds'))
                    : null,
                'clusters' => array_slice($clusters[$run->id] ?? [], 0, $clusterLimit),
            ];
        }, $runs);
    }

    /** Games a minute over the last 10 min, or since the start when that is more recent (at least a minute). */
    public static function rate(Run $run, int $games, \DateTimeImmutable $now): float
    {
        $age = $run->startedAt === null ? 0 : $now->getTimestamp() - $run->startedAt->getTimestamp();

        return $games * 60 / max(60, min(self::RATE_WINDOW_S, $age));
    }

    /** @return array<string, mixed> */
    private static function minute(MetricMinute $m): array
    {
        return [
            'minute' => Time::format($m->minute), 'mem_avail_mb' => $m->memAvailMb, 'swap_used_mb' => $m->swapUsedMb,
            'workers' => $m->workers, 'games' => $m->games ?? 0,
        ];
    }

    /** @return ?array<string, mixed> */
    private static function event(?Event $event): ?array
    {
        return $event === null ? null : ['at' => Time::format($event->at), 'level' => $event->level->value, 'kind' => $event->kind, 'text' => $event->text];
    }

    private static function time(?\DateTimeImmutable $time): ?string
    {
        return $time === null ? null : Time::format($time);
    }
}
