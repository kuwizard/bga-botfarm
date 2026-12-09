<?php

declare(strict_types=1);

namespace Botfarm\Agent\Metrics;

use Botfarm\Agent\System\System;
use Botfarm\Common\Protocol\Metrics;

/**
 * A heartbeat's `metrics` (PLAN.md §4.3, §7.2). Linux reads `/proc`; macOS asks `sysctl`,
 * `vm_stat` and `ps`. Anything that can't be read is 0 (null where §4.8 allows it), and
 * {@see unreadable()} names it, so the agent can say so once instead of reporting a wrong number.
 */
final class MetricsCollector
{
    /** @var array{busy: int, total: int}|null the previous `/proc/stat` sample: CPU % needs two */
    private ?array $cpuBefore = null;
    /** @var list<string> */
    private array $unreadable = [];

    /**
     * @param \Closure(): list<int> $workerPids
     * @param \Closure(): ?int $mysqlPid null while no MySQL runs
     */
    public function __construct(
        private readonly System $system,
        private readonly string $workDir,
        private readonly \Closure $workerPids,
        private readonly \Closure $mysqlPid,
        private readonly ?HostSampler $host = null,
    ) {
    }

    /**
     * Names of the metrics the last {@see collect()} couldn't read.
     *
     * @return list<string>
     */
    public function unreadable(): array
    {
        return $this->unreadable;
    }

    public function collect(): Metrics
    {
        $this->unreadable = [];
        $linux = $this->system->family() === 'linux';
        [$total, $avail, $swapTotal, $swapUsed] = $linux ? $this->linuxMemory() : $this->darwinMemory();
        $workers = ($this->workerPids)();
        $mysql = ($this->mysqlPid)();

        return new Metrics(
            $linux ? $this->linuxCpu() : $this->darwinCpu(),
            $this->need('load1', $linux
                ? Parse::loadavg($this->system->readFile('/proc/loadavg') ?? '')
                : Parse::sysctlLoadavg($this->system->run(['sysctl', '-n', 'vm.loadavg']) ?? '')) ?? 0.0,
            $total,
            $avail,
            $swapTotal,
            $swapUsed,
            $this->diskFreeMb(),
            array_sum(array_map(fn(int $pid) => $this->rssMb($pid) ?? 0, $workers)),
            $mysql === null ? null : $this->rssMb($mysql),
            count($workers),
            $this->host?->current(),
        );
    }

    /** Memory-only sample for the 2 s safety guard; avoids CPU, disk, load and per-worker probes. */
    public function memorySample(): Metrics
    {
        $this->unreadable = [];
        [$total, $avail, $swapTotal, $swapUsed] = $this->system->family() === 'linux'
            ? $this->linuxMemory()
            : $this->darwinMemory();

        return new Metrics(null, null, $total, $avail, $swapTotal, $swapUsed, 0, 0, null, 0);
    }

    /** @return array{int, int, int, int} */
    private function linuxMemory(): array
    {
        $m = Parse::meminfo($this->system->readFile('/proc/meminfo') ?? '');
        $this->need('memory', $m);

        return [$m['total'] ?? 0, $m['avail'] ?? 0, $m['swapTotal'] ?? 0, $m['swapUsed'] ?? 0];
    }

    /** @return array{int, int, int, int} */
    private function darwinMemory(): array
    {
        $total = Parse::integer($this->system->run(['sysctl', '-n', 'hw.memsize']) ?? '');
        $avail = Parse::vmStatAvailMb($this->system->run(['vm_stat']) ?? '');
        $swap = Parse::swapUsage($this->system->run(['sysctl', '-n', 'vm.swapusage']) ?? '');
        $this->need('memory', $total !== null && $avail !== null && $swap !== null ? true : null);

        return [$total === null ? 0 : intdiv($total, 1024 * 1024), $avail ?? 0, $swap['total'] ?? 0, $swap['used'] ?? 0];
    }

    private function linuxCpu(): ?float
    {
        $now = Parse::cpuStat($this->system->readFile('/proc/stat') ?? '');
        $before = $this->cpuBefore;
        $this->cpuBefore = $now;
        $this->need('cpu', $now);
        if ($now === null || $before === null || $now['total'] <= $before['total']) {
            return null; // the first sample has nothing to be compared with
        }

        return round(100 * ($now['busy'] - $before['busy']) / ($now['total'] - $before['total']), 1);
    }

    private function darwinCpu(): ?float
    {
        $pct = Parse::psCpuPct($this->system->run(['ps', '-A', '-o', '%cpu=']) ?? '', $this->threads());

        return $this->need('cpu', $pct);
    }

    private function threads(): int
    {
        return Parse::integer($this->system->run(['sysctl', '-n', 'hw.ncpu']) ?? '') ?? 1;
    }

    /**
     * Free space where the workspaces go: that directory may not exist yet (nothing was
     * downloaded), so the nearest existing parent is asked.
     */
    private function diskFreeMb(): int
    {
        $dir = $this->workDir;
        while ($dir !== '/' && $dir !== '.' && !is_dir($dir)) {
            $dir = dirname($dir);
        }

        return $this->need('disk', Parse::dfFreeMb($this->system->run(['df', '-Pk', $dir]) ?? '')) ?? 0;
    }

    /** The resident memory of one process, null when it is gone. */
    public function rssMb(int $pid): ?int
    {
        $rss = $this->system->family() === 'linux'
            ? Parse::statusRssMb($this->system->readFile("/proc/{$pid}/status") ?? '')
            : Parse::psRssMb($this->system->run(['ps', '-o', 'rss=', '-p', (string) $pid]) ?? '');

        // A worker that has just exited has no RSS: that is not a failure of the probe
        return $rss;
    }

    /**
     * @template T
     * @param T|null $value
     * @return T|null
     */
    private function need(string $name, mixed $value): mixed
    {
        if ($value === null && !in_array($name, $this->unreadable, true)) {
            $this->unreadable[] = $name;
        }

        return $value;
    }
}
