<?php

declare(strict_types=1);

namespace Botfarm\Agent\Metrics;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\HostMetrics;

/**
 * The text of `/proc`, `vm_stat`, `sysctl`, `ps` and `df`, as numbers. Pure functions: the tests
 * feed them captured text (`tests/Agent/fixtures/`). Each returns null when the text isn't what
 * the command prints, so a changed format shows as a missing metric and never as a wrong one.
 */
final class Parse
{
    /**
     * Linux `/proc/meminfo`, in MB. Without `MemAvailable` (kernels before 3.14) the number is not
     * guessed: the file is rejected.
     *
     * @return array{total: int, avail: int, swapTotal: int, swapUsed: int}|null
     */
    public static function meminfo(string $text): ?array
    {
        $kb = [];
        foreach (explode("\n", $text) as $line) {
            if (preg_match('/^(\w+):\s+(\d+) kB$/D', $line, $m) === 1) {
                $kb[$m[1]] = (int) $m[2];
            }
        }
        foreach (['MemTotal', 'MemAvailable', 'SwapTotal', 'SwapFree'] as $key) {
            if (!isset($kb[$key])) {
                return null;
            }
        }

        return [
            'total' => intdiv($kb['MemTotal'], 1024),
            'avail' => intdiv($kb['MemAvailable'], 1024),
            'swapTotal' => intdiv($kb['SwapTotal'], 1024),
            'swapUsed' => intdiv($kb['SwapTotal'] - $kb['SwapFree'], 1024),
        ];
    }

    /**
     * The first line of Linux `/proc/stat`, as jiffies. Time waiting for I/O counts as idle:
     * a worker waiting on MySQL isn't using the CPU.
     *
     * @return array{busy: int, total: int}|null
     */
    public static function cpuStat(string $text): ?array
    {
        if (preg_match('/^cpu\s+(\d+(?:\s+\d+){3,})/', $text, $m) !== 1) {
            return null;
        }
        $f = array_map('intval', explode(' ', (string) preg_replace('/\s+/', ' ', $m[1])));
        // user nice system idle iowait irq softirq steal; guest time is inside user already
        $total = array_sum(array_slice($f, 0, 8));
        $idle = $f[3] + ($f[4] ?? 0);

        return ['busy' => $total - $idle, 'total' => $total];
    }

    /** Linux `/proc/loadavg`: the 1-minute load. */
    public static function loadavg(string $text): ?float
    {
        return preg_match('/^(\d+(?:\.\d+)?) \d/', $text, $m) === 1 ? (float) $m[1] : null;
    }

    /** macOS `sysctl -n vm.loadavg`: `{ 2.45 2.53 2.60 }`. */
    public static function sysctlLoadavg(string $text): ?float
    {
        return preg_match('/^\{\s*(\d+(?:\.\d+)?) /', trim($text), $m) === 1 ? (float) $m[1] : null;
    }

    /**
     * macOS `vm_stat`, as "available" memory in MB: free, inactive, speculative and purgeable
     * pages, which the system gives back on demand (what Activity Monitor calls available).
     * Compressed memory isn't counted.
     */
    public static function vmStatAvailMb(string $text): ?int
    {
        if (preg_match('/page size of (\d+) bytes/', $text, $m) !== 1) {
            return null;
        }
        $pageSize = (int) $m[1];
        $pages = 0;
        foreach (['Pages free', 'Pages inactive', 'Pages speculative', 'Pages purgeable'] as $key) {
            if (preg_match('/^' . $key . ':\s+(\d+)\.$/m', $text, $p) !== 1) {
                return null;
            }
            $pages += (int) $p[1];
        }

        return intdiv($pages * $pageSize, 1024 * 1024);
    }

    /**
     * macOS `sysctl -n vm.swapusage`: `total = 3072.00M  used = 2038.25M  free = 1033.75M  (encrypted)`.
     *
     * @return array{total: int, used: int}|null MB
     */
    public static function swapUsage(string $text): ?array
    {
        if (preg_match('/total = ([\d.]+)M\s+used = ([\d.]+)M/', $text, $m) !== 1) {
            return null;
        }

        return ['total' => (int) round((float) $m[1]), 'used' => (int) round((float) $m[2])];
    }

    /** `sysctl -n hw.memsize` and the like: one integer. */
    public static function integer(string $text): ?int
    {
        $text = trim($text);

        return preg_match('/^\d+$/D', $text) === 1 ? (int) $text : null;
    }

    /** `VmRSS` of a Linux `/proc/<pid>/status`, in MB. */
    public static function statusRssMb(string $text): ?int
    {
        return preg_match('/^VmRSS:\s+(\d+) kB$/m', $text, $m) === 1 ? intdiv((int) $m[1], 1024) : null;
    }

    /** `ps -o rss= -p <pid>`: kilobytes, in MB. */
    public static function psRssMb(string $text): ?int
    {
        $kb = self::integer($text);

        return $kb === null ? null : intdiv($kb, 1024);
    }

    /**
     * `ps -A -o %cpu=`: every process's CPU share, one per line, summed. On a machine with `$threads`
     * threads, 100 % per thread, so the whole is divided by the thread count and capped at 100.
     */
    public static function psCpuPct(string $text, int $threads): ?float
    {
        $sum = 0.0;
        $seen = 0;
        foreach (explode("\n", $text) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (preg_match('/^\d+(?:\.\d+)?$/D', $line) !== 1) {
                return null;
            }
            $sum += (float) $line;
            $seen++;
        }

        return $seen === 0 ? null : round(min(100.0, $sum / max(1, $threads)), 1);
    }

    /** `df -Pk <dir>`: the free space (Available column) in MB. */
    public static function dfFreeMb(string $text): ?int
    {
        $lines = array_values(array_filter(array_map('trim', explode("\n", $text)), fn(string $l) => $l !== ''));
        if (count($lines) < 2) {
            return null;
        }
        // The filesystem name may hold spaces; the four numbers after it don't
        if (preg_match('/\s(\d+)\s+(\d+)\s+(\d+)\s+\d+%\s+\S/', $lines[1], $m) !== 1) {
            return null;
        }

        return intdiv((int) $m[3], 1024);
    }

    /**
     * The Windows host's memory, from `Get-CimInstance Win32_OperatingSystem | Select
     * FreePhysicalMemory,TotalVisibleMemorySize | ConvertTo-Json` (both in kB).
     */
    public static function windowsHost(string $text): ?HostMetrics
    {
        try {
            $data = Json::decodeObject(trim($text, "\xEF\xBB\xBF \r\n\t"), 'powershell output');
        } catch (\JsonException) {
            return null;
        }
        $free = $data['FreePhysicalMemory'] ?? null;
        $total = $data['TotalVisibleMemorySize'] ?? null;
        if (!is_int($free) || !is_int($total)) {
            return null;
        }

        return new HostMetrics(intdiv($free, 1024), intdiv($total, 1024));
    }
}
