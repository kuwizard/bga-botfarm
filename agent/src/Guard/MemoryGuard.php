<?php

declare(strict_types=1);

namespace Botfarm\Agent\Guard;

use Botfarm\Agent\Config\HostInfo;
use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\Metrics;

/**
 * The agent's own protection against another laptop freeze (PLAN.md §1, §7.2 E5). The WSL/host
 * sample is deliberately not used here: the processes this guard can kill consume the WSL VM's
 * memory, and the host's numbers are only for the dashboard.
 *
 * The class is a state machine fed by scripted {@see Metrics} in the tests. It knows nothing about
 * processes: the agent acts on {@see killRequested()} through the pool, then reports the actual
 * kill to {@see memoryKilled()}. That keeps a missing/already-dead worker from looking like a kill.
 */
final class MemoryGuard
{
    public const int EVERY_S = 2;
    public const int REDUCE_EVERY_S = 30;
    public const int RECOVER_AFTER_S = 120;
    public const int RECOVER_ABOVE_FLOOR_PCT = 8;
    public const int SWAP_WINDOW_S = 300;
    public const int SWAP_GROWTH_MB = 256;
    public const int KILL_WINDOW_S = 600;
    public const int MAX_KILLS_IN_WINDOW = 3;
    public const int RESERVE_MB = 1024;
    public const int DEFAULT_FLOOR_PCT = 12;
    public const int DEFAULT_WORKER_BUDGET_MB = 300;

    /** @var list<array{at: int, mb: int}> */
    private array $swapSamples = [];
    /** @var list<int> */
    private array $kills = [];
    private ?Metrics $last = null;
    private ?int $limit = null;
    private ?int $configured = null;
    private bool $pressure = false;
    private bool $paused = false;
    private bool $killRequested = false;
    private ?int $nextReductionAt = null;
    private ?int $healthySince = null;
    private int $swapGrowthMb = 0;
    private ?int $nextKillAt = null;

    public function __construct(
        private readonly HostInfo $host,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly int $mysqlBufferMb = 1024,
    ) {
    }

    /** The current cap: the configured/automatic target, less pressure reductions. */
    public function target(?ClientSettings $settings): int
    {
        $this->syncTarget($this->configuredTarget($settings));

        return $this->limit;
    }

    /** §7.2's startup sizing, also used when memory/settings change later. */
    public static function autoTarget(int $threads, int $memTotalMb, int $workerBudgetMb, int $mysqlBufferMb = 1024): int
    {
        if ($workerBudgetMb < 1) {
            throw new \InvalidArgumentException("A worker's memory budget must be positive, got {$workerBudgetMb}");
        }

        return min(2 * $threads, max(0, intdiv($memTotalMb - $mysqlBufferMb - self::RESERVE_MB, $workerBudgetMb)));
    }

    /** Feed one sample (the agent does this every two seconds). */
    public function sample(Metrics $metrics, ?ClientSettings $settings): void
    {
        $this->last = $metrics;
        $now = $this->clock->now()->getTimestamp();
        $floor = $settings->memFloorPct ?? self::DEFAULT_FLOOR_PCT;
        $configured = $this->configuredTarget($settings);
        $this->syncTarget($configured);

        // A zero total means the probe failed. It must never turn into an OOM kill.
        $known = $metrics->memTotalMb > 0;
        $availPct = $known ? 100 * $metrics->memAvailMb / $metrics->memTotalMb : 100.0;
        $swapPressure = $known && $this->swapPressure($metrics->swapUsedMb, $now);
        $low = $known && $availPct < $floor;
        $pressure = $low || $swapPressure;
        $this->killRequested = $known && $availPct < $floor / 2
            && ($this->nextKillAt === null || $now >= $this->nextKillAt);

        if ($pressure) {
            $this->healthySince = null;
            if (!$this->pressure) {
                $this->pressure = true;
                $this->nextReductionAt = $now + self::REDUCE_EVERY_S;
                $this->log->warn('memory_pressure', $this->pressureText($availPct, $floor) . '; leasing stopped, worker target ' . $this->limit);
            } elseif ($now >= $this->nextReductionAt) {
                $this->limit = max(0, $this->limit - 1);
                $this->nextReductionAt = $now + self::REDUCE_EVERY_S;
                $this->log->warn('memory_pressure', $this->pressureText($availPct, $floor) . '; worker target lowered to ' . $this->limit);
            }

            return;
        }

        if ($this->pressure) {
            $this->pressure = false;
            $this->nextReductionAt = null;
            $this->log->info('memory_pressure_over', 'Memory pressure is over');
        }
        if (!$known || $availPct <= $floor + self::RECOVER_ABOVE_FLOOR_PCT || $this->limit >= $configured) {
            $this->healthySince = null;

            return;
        }

        $this->healthySince ??= $now;
        if ($now - $this->healthySince >= self::RECOVER_AFTER_S) {
            $this->limit++;
            $this->healthySince = $now;
            $this->log->info('memory_recovered', "Memory stayed above " . ($floor + self::RECOVER_ABOVE_FLOOR_PCT) . "% for 2 min; worker target raised to {$this->limit}");
        }
    }

    public function allowsLeasing(): bool
    {
        return !$this->pressure && !$this->paused;
    }

    /** Held work may continue under pressure; a self-paused agent starts nothing new. */
    public function mayStart(): bool
    {
        return !$this->paused;
    }

    public function killRequested(): bool
    {
        return $this->killRequested;
    }

    /** @param list<int> $jobIds the jobs that had no result when the worker was killed */
    public function memoryKilled(int $pid, array $jobIds): void
    {
        $now = $this->clock->now()->getTimestamp();
        // A critical sample can persist while the victim is being reaped. Never fan one
        // pressure episode out across the pool faster than memory can respond.
        $this->nextKillAt = $now + 10;
        $this->killRequested = false;
        $this->kills = array_values(array_filter($this->kills, static fn(int $at): bool => $at >= $now - self::KILL_WINDOW_S));
        $this->kills[] = $now;
        $avail = $this->last !== null && $this->last->memTotalMb > 0
            ? number_format(100 * $this->last->memAvailMb / $this->last->memTotalMb, 1) . '%'
            : 'unknown';
        $this->log->error('memory_kill', "Memory available {$avail}: killed the newest worker (pid {$pid}); its unfinished jobs [" . implode(', ', $jobIds) . '] get memory errors');

        if (count($this->kills) >= self::MAX_KILLS_IN_WINDOW && !$this->paused) {
            // §13.5: when MySQL alone is too big, killing every new worker only churns jobs forever.
            $this->paused = true;
            $this->killRequested = false;
            $this->log->error('memory_paused', self::MAX_KILLS_IN_WINDOW . ' workers killed by memory pressure in 10 min; the agent paused itself. Free memory and restart the agent');
        }
    }

    public function paused(): bool
    {
        return $this->paused;
    }

    private function configuredTarget(?ClientSettings $settings): int
    {
        if ($settings?->maxWorkers !== null) {
            return $settings->maxWorkers;
        }

        return self::autoTarget(
            $this->host->threads,
            ($this->last !== null && $this->last->memTotalMb > 0) ? $this->last->memTotalMb : $this->host->memTotalMb,
            $settings->workerBudgetMb ?? self::DEFAULT_WORKER_BUDGET_MB,
            $this->mysqlBufferMb,
        );
    }

    /** Adopt server/host sizing changes immediately; pressure recovery still raises one worker at a time. */
    private function syncTarget(int $configured): void
    {
        if ($this->configured !== $configured) {
            $this->configured = $configured;
            $this->limit = $configured;
            if ($configured === 0) {
                $this->log->warn('memory_zero_workers', 'Automatic memory sizing allows no workers on this host; increase available memory or lower MySQL/worker budgets');
            }
        } elseif ($this->limit === null) {
            $this->limit = $configured;
        }
    }

    /** Compare with the lowest swap use seen in the last five minutes, not just the previous sample. */
    private function swapPressure(int $usedMb, int $now): bool
    {
        $this->swapSamples[] = ['at' => $now, 'mb' => $usedMb];
        $this->swapSamples = array_values(array_filter($this->swapSamples, static fn(array $s): bool => $s['at'] >= $now - self::SWAP_WINDOW_S));
        $oldest = $usedMb;
        foreach ($this->swapSamples as $sample) {
            $oldest = min($oldest, $sample['mb']);
        }
        $this->swapGrowthMb = max(0, $usedMb - $oldest);

        return $this->swapGrowthMb > self::SWAP_GROWTH_MB;
    }

    private function pressureText(float $availPct, int $floor): string
    {
        $parts = [];
        if ($availPct < $floor) {
            $parts[] = 'memory available ' . number_format($availPct, 1) . "% is below the {$floor}% floor";
        }
        if ($this->swapGrowthMb > self::SWAP_GROWTH_MB) {
            $parts[] = "swap grew by {$this->swapGrowthMb} MB in 5 min";
        }

        return 'Memory pressure: ' . implode(' and ', $parts);
    }
}
