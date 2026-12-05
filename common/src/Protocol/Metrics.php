<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A heartbeat's `metrics` (§4.3). Strict. `cpu_pct` is null on the agent's first sample (it needs
 * two), `mysql_rss_mb` when no MySQL runs. `host` is Windows' own memory, sampled from WSL (§7.2).
 */
final readonly class Metrics implements Dto
{
    public function __construct(
        public ?float $cpuPct,
        public float $load1,
        public int $memTotalMb,
        public int $memAvailMb,
        public int $swapTotalMb,
        public int $swapUsedMb,
        public int $diskFreeMb,
        public int $phpRssMb,
        public ?int $mysqlRssMb,
        public int $workers,
        public ?HostMetrics $host = null,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'metrics', [
            'cpu_pct', 'load1', 'mem_total_mb', 'mem_avail_mb', 'swap_total_mb', 'swap_used_mb',
            'disk_free_mb', 'php_rss_mb', 'mysql_rss_mb', 'workers', 'host',
        ], strict: true);

        return new static(
            $r->floatOrNull('cpu_pct'),
            $r->float('load1'),
            $r->int('mem_total_mb', min: 0),
            $r->int('mem_avail_mb', min: 0),
            $r->int('swap_total_mb', min: 0),
            $r->int('swap_used_mb', min: 0),
            $r->int('disk_free_mb', min: 0),
            $r->int('php_rss_mb', min: 0),
            $r->intOrNull('mysql_rss_mb', min: 0),
            $r->int('workers', min: 0),
            $r->dtoOrNull('host', HostMetrics::class, optional: true),
        );
    }

    public function toArray(): array
    {
        $array = [
            'cpu_pct' => $this->cpuPct,
            'load1' => $this->load1,
            'mem_total_mb' => $this->memTotalMb,
            'mem_avail_mb' => $this->memAvailMb,
            'swap_total_mb' => $this->swapTotalMb,
            'swap_used_mb' => $this->swapUsedMb,
            'disk_free_mb' => $this->diskFreeMb,
            'php_rss_mb' => $this->phpRssMb,
            'mysql_rss_mb' => $this->mysqlRssMb,
            'workers' => $this->workers,
        ];
        if ($this->host !== null) {
            $array['host'] = $this->host->toArray();
        }

        return $array;
    }
}
