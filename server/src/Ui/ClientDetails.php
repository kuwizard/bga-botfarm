<?php

declare(strict_types=1);

namespace Botfarm\Server\Ui;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;
use Botfarm\Common\WorkerSizing;
use Botfarm\Server\Clients\AutoOff;
use Botfarm\Server\Clients\ClientService;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Command;
use Botfarm\Server\Store\Record\Event;
use Botfarm\Server\Store\Record\MetricMinute;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;

/**
 * Everything one client's page needs (F4; the shapes are in PLAN.md §8, "As built"), in two JSONs: what
 * changes with every heartbeat, and the 24 h behind the charts, which only change once a minute.
 */
final class ClientDetails
{
    public const int EVENTS = 100;
    public const int COMMANDS = 10;
    public const int CHART_HOURS = 24;

    private readonly State $state;
    private readonly Events $events;
    private readonly Commands $commands;
    private readonly Projects $projects;
    private readonly Jobs $jobs;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->state = new State($store, $clock);
        $this->events = new Events($store);
        $this->commands = new Commands($store);
        $this->projects = new Projects($store);
        $this->jobs = new Jobs($store);
    }

    /**
     * As with {@see State::etag()}, read it before {@see toArray()}.
     *
     * @param EventLevel $level the lowest level of the events to list
     */
    public function etag(Client $client, EventLevel $level): string
    {
        $now = $this->clock->now();
        $meta = new Meta($this->store);
        $status = ClientStatus::of($client, $now, Sync::serverStart($meta, $now));

        return self::hash([
            // As $client has it, which is what toArray() shows: a newer row counts in the next poll
            [$client->name, $client->location, $client->info, $client->settings, $client->agentVersion, $client->lastHeartbeat],
            $client->lastSeen?->getTimestamp(),
            [$status->state->value, $status->restarting],
            $this->jobs->leasedCountsByClient()[$client->id] ?? 0,
            [$level->value, ($this->events->recent(1, $client->id)[0] ?? null)?->id],
            $this->commandList($client),
            array_map(static fn(Project $p): array => [$p->name, $p->title, $p->manifest], $this->projects->all()),
            $meta->get(Heartbeats::TARGET_KEY),
            $this->plan($client),
        ], 'client etag');
    }

    /** @return array<string, mixed> */
    public function toArray(Client $client, EventLevel $level): array
    {
        $described = $this->state->describeClients([$client])[0];
        $isHere = in_array($described['state'], [ClientState::Online->value, ClientState::Lagging->value], true);
        $allowed = ClientService::settingsOf($client)['projects'];
        /** @var list<string> $allowed validated when it was set */
        $budget = Heartbeats::workerBudget($this->store, $allowed);
        $target = (new Meta($this->store))->get(Heartbeats::TARGET_KEY);

        return [
            'server' => ['time' => Time::format($this->clock->now())],
            'client' => $described,
            'agent_target' => $target,
            'agent_target_label' => $target === null ? null : (new Releases($this->store))->label($target),
            'auto' => ['workers' => self::autoWorkers($client, $budget), 'worker_budget_mb' => $budget],
            'projects' => array_map(static fn(Project $p): array => ['name' => $p->name, 'title' => $p->title], $this->projects->all()),
            'info' => ['enrolled_at' => Time::format($client->enrolledAt)] + $client->info,
            'running' => $isHere ? $this->running($client) : [],
            'events' => array_map(static fn(Event $e): array => [
                'id' => $e->id, 'at' => Time::format($e->at), 'level' => $e->level->value, 'kind' => $e->kind, 'text' => $e->text,
            ], $this->events->recent(self::EVENTS, $client->id, levels: self::from($level))),
            'commands' => $this->commandList($client),
            'auto_off' => $this->plan($client),
        ];
    }

    /** @return ?array{next_start: ?string, off_at: ?string, stays_on: ?string} {@see AutoOff::plan()} */
    private function plan(Client $client): ?array
    {
        $plan = (new AutoOff($this->store, $this->clock))->plan($client, Sync::serverStart(new Meta($this->store), $this->clock->now()));

        return $plan === null ? null : [
            'next_start' => $plan['next_start'] === null ? null : Time::format($plan['next_start']),
            'off_at' => $plan['off_at'] === null ? null : Time::format($plan['off_at']),
            'stays_on' => $plan['stays_on'],
        ];
    }

    public function metricsEtag(Client $client): string
    {
        return self::hash([$client->id, Metrics::minute($this->clock->now())], 'metrics etag');
    }

    /**
     * The last 24 h in columns, a value a minute, oldest first: as rows it would be three times the size.
     * A minute the client sent no heartbeat in isn't there, nor is the current one, which isn't over.
     *
     * @return array<string, mixed>
     */
    public function metrics(Client $client): array
    {
        $now = $this->clock->now();
        $current = Metrics::minute($now);
        $rows = array_values(array_filter(
            (new Metrics($this->store))->forClient($client->id, $now->modify('-' . self::CHART_HOURS . ' hours')),
            static fn(MetricMinute $m): bool => Metrics::minute($m->minute) !== $current,
        ));
        $column = static fn(\Closure $value): array => array_map($value, $rows);

        return [
            'server' => ['time' => Time::format($now)],
            'hours' => self::CHART_HOURS,
            // Minutes since 1970
            'minutes' => $column(static fn(MetricMinute $m): int => intdiv($m->minute->getTimestamp(), 60)),
            'mem_avail_mb' => $column(static fn(MetricMinute $m): ?int => $m->memAvailMb),
            'swap_used_mb' => $column(static fn(MetricMinute $m): ?int => $m->swapUsedMb),
            'php_rss_mb' => $column(static fn(MetricMinute $m): ?int => $m->phpRssMb),
            'mysql_rss_mb' => $column(static fn(MetricMinute $m): ?int => $m->mysqlRssMb),
            'workers' => $column(static fn(MetricMinute $m): ?int => $m->workers),
            'games' => $column(static fn(MetricMinute $m): int => $m->games ?? 0),
            'cpu_pct' => $column(static fn(MetricMinute $m): ?float => $m->cpuPct === null ? null : round($m->cpuPct, 1)),
        ];
    }

    /** What the agent sizes itself to with `max_workers` null, before it backs off from memory pressure. */
    private static function autoWorkers(Client $client, int $budget): int
    {
        $threads = $client->info['threads'] ?? null;
        $metrics = $client->lastHeartbeat['metrics'] ?? null;
        $total = is_array($metrics) ? ($metrics['mem_total_mb'] ?? null) : null;
        // 0 = the agent couldn't read it
        $total = is_int($total) && $total > 0 ? $total : ($client->info['mem_total_mb'] ?? null);

        return WorkerSizing::auto(is_int($threads) ? $threads : 1, is_int($total) ? $total : 0, $budget);
    }

    /** @return list<array<string, mixed>> the games its last heartbeat said it plays, the oldest first */
    private function running(Client $client): array
    {
        $running = $client->lastHeartbeat['running'] ?? [];
        /** @var list<array{job: int, pid: int, rss_mb: int|float, started_at: string}> $running a HeartbeatRequest's, validated */
        $jobs = array_column($this->jobs->byIds(array_column($running, 'job')), null, 'id');
        usort($running, static fn(array $a, array $b): int => $a['started_at'] <=> $b['started_at']);

        return array_map(static fn(array $r): array => [
            'job' => $r['job'], 'run' => ($jobs[$r['job']] ?? null)?->runId, 'name' => ($jobs[$r['job']] ?? null)?->name,
            'pid' => $r['pid'], 'rss_mb' => $r['rss_mb'], 'started_at' => $r['started_at'],
        ], $running);
    }

    /** @return list<array<string, mixed>> newest first; the outcome is null until the agent answers */
    private function commandList(Client $client): array
    {
        $time = static fn(?\DateTimeImmutable $at): ?string => $at === null ? null : Time::format($at);

        return array_map(static fn(Command $c): array => [
            'id' => $c->id, 'kind' => $c->kind, 'created_at' => Time::format($c->createdAt),
            'sent_at' => $time($c->sentAt), 'acked_at' => $time($c->ackedAt), 'outcome' => $c->outcome,
        ], $this->commands->recent($client->id, self::COMMANDS));
    }

    /** @return list<EventLevel> this level and the worse ones */
    private static function from(EventLevel $level): array
    {
        return match ($level) {
            EventLevel::Info => [],
            EventLevel::Warn => [EventLevel::Warn, EventLevel::Error],
            EventLevel::Error => [EventLevel::Error],
        };
    }

    /** @param list<mixed> $parts */
    private static function hash(array $parts, string $what): string
    {
        return substr(sha1(Json::encode($parts, $what)), 0, 16);
    }
}
