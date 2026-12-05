<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;

/** A row of `metrics`: one client's one-minute rollup. */
final readonly class MetricMinute
{
    public function __construct(
        public int $clientId,
        public \DateTimeImmutable $minute,
        public ?float $cpuPct,
        public ?int $memAvailMb,
        public ?int $swapUsedMb,
        public ?int $phpRssMb,
        public ?int $mysqlRssMb,
        public ?int $workers,
        public ?int $games,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'metrics');

        return new self(
            $r->int('client_id'),
            $r->time('minute'),
            $r->floatOrNull('cpu_pct'),
            $r->intOrNull('mem_avail_mb'),
            $r->intOrNull('swap_used_mb'),
            $r->intOrNull('php_rss_mb'),
            $r->intOrNull('mysql_rss_mb'),
            $r->intOrNull('workers'),
            $r->intOrNull('games'),
        );
    }
}
