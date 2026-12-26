<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Results;

/**
 * How fast each client plays a project's games (§4.5): the games it runs at once over how long its latest games took.
 *
 * Not the heartbeat's `rate_per_min`: that is games finished over the time since the first of them, so it counts idle
 * time as slowness, and a client with nothing finished got the optimistic fallback. The slowest one of a Bang run then
 * looked faster than the other three together, and took 105 of 320 games (2026-12-26).
 */
final class Speeds
{
    /** @var array<string, ?float> average game duration in ms, by "client/project" */
    private array $durations = [];

    public function __construct(private readonly Results $results)
    {
    }

    /**
     * Games per minute of each client of a fleet, to compare with each other. Until every one of them has
     * finished a game of the project, they count by their workers: a measured speed and a guess don't compare.
     *
     * @param list<Client> $fleet
     * @return array<int, float> by client id
     */
    public function among(array $fleet, int $projectId): array
    {
        $measured = [];
        foreach ($fleet as $client) {
            $measured[$client->id] = $this->measured($client, $projectId);
        }
        $all = !in_array(null, $measured, true);
        $rates = [];
        foreach ($fleet as $client) {
            $rates[$client->id] = $all ? $measured[$client->id] : self::guess($client);
        }

        return $rates;
    }

    /**
     * The client's speed over the average of those with a finished game of the project, itself among them; null when
     * it has none, or is the only one. For the dashboard: unlike games a minute, it reads the same in every game.
     *
     * @param list<Client> $clients
     */
    public function relative(Client $client, array $clients, int $projectId): ?float
    {
        $rates = [];
        foreach ($clients as $member) {
            $rate = $this->measured($member, $projectId);
            if ($rate !== null) {
                $rates[$member->id] = $rate;
            }
        }

        return isset($rates[$client->id]) && count($rates) > 1 ? $rates[$client->id] * count($rates) / array_sum($rates) : null;
    }

    /** Games per minute of one client: measured, else {@see guess()}. */
    public function of(Client $client, int $projectId): float
    {
        return $this->measured($client, $projectId) ?? self::guess($client);
    }

    /**
     * The workers it runs at once: what its heartbeat says while it holds more games than that (the memory guard
     * may allow fewer than its settings), else its target.
     */
    public static function workers(Client $client): int
    {
        $heartbeat = $client->lastHeartbeat ?? [];
        $metrics = $heartbeat['metrics'] ?? null;
        $running = is_array($metrics) ? ($metrics['workers'] ?? null) : null;
        $held = $heartbeat['held'] ?? null;

        return is_int($running) && $running > 0 && is_array($held) && count($held) > $running
            ? $running
            : Scheduler::workers($client, Scheduler::settings($client));
    }

    private static function guess(Client $client): float
    {
        return Scheduler::workers($client, Scheduler::settings($client)) * 2.0;
    }

    private function measured(Client $client, int $projectId): ?float
    {
        $key = "{$client->id}/{$projectId}";
        if (!array_key_exists($key, $this->durations)) {
            $this->durations[$key] = $this->results->averageDurationMs($client->id, $projectId);
        }
        $ms = $this->durations[$key];

        return $ms === null ? null : self::workers($client) * 60_000 / $ms;
    }
}
