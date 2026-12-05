<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\MetricMinute;

/**
 * `metrics`: one row per client per minute (`2026-12-05T12:01:00Z`). The latest heartbeat of the
 * minute wins; `games` is a count of results received in it.
 */
final class Metrics
{
    public function __construct(private readonly Store $store)
    {
    }

    public static function minute(\DateTimeImmutable $at): string
    {
        return substr(Time::format($at), 0, 16) . ':00Z';
    }

    public function record(
        int $clientId,
        \DateTimeImmutable $at,
        ?float $cpuPct,
        ?int $memAvailMb,
        ?int $swapUsedMb,
        ?int $phpRssMb,
        ?int $mysqlRssMb,
        ?int $workers,
    ): void {
        $this->store->execute(
            'INSERT INTO metrics (client_id, minute, cpu_pct, mem_avail_mb, swap_used_mb, php_rss_mb, mysql_rss_mb, workers)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON CONFLICT(client_id, minute) DO UPDATE SET cpu_pct = excluded.cpu_pct, mem_avail_mb = excluded.mem_avail_mb,
                 swap_used_mb = excluded.swap_used_mb, php_rss_mb = excluded.php_rss_mb,
                 mysql_rss_mb = excluded.mysql_rss_mb, workers = excluded.workers',
            [$clientId, self::minute($at), $cpuPct, $memAvailMb, $swapUsedMb, $phpRssMb, $mysqlRssMb, $workers],
        );
    }

    public function addGames(int $clientId, \DateTimeImmutable $at, int $games): void
    {
        $this->store->execute(
            'INSERT INTO metrics (client_id, minute, games) VALUES (?, ?, ?)
             ON CONFLICT(client_id, minute) DO UPDATE SET games = COALESCE(games, 0) + excluded.games',
            [$clientId, self::minute($at), $games],
        );
    }

    /** @return list<MetricMinute> from `$since` on, oldest first */
    public function forClient(int $clientId, \DateTimeImmutable $since): array
    {
        return array_map(MetricMinute::fromRow(...), $this->store->all(
            'SELECT * FROM metrics WHERE client_id = ? AND minute >= ? ORDER BY minute',
            [$clientId, self::minute($since)],
        ));
    }

    /** @return int how many rows were deleted */
    public function pruneBefore(\DateTimeImmutable $before): int
    {
        return $this->store->execute('DELETE FROM metrics WHERE minute < ?', [self::minute($before)]);
    }
}
