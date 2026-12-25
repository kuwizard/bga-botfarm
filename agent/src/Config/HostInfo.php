<?php

declare(strict_types=1);

namespace Botfarm\Agent\Config;

use Botfarm\Agent\Metrics\Parse;
use Botfarm\Agent\System\PowerSwitch;
use Botfarm\Agent\System\System;
use Botfarm\Common\Protocol\ClientInfo;

/** What `enroll`, and the first heartbeat of each start, tell the server about this computer (PLAN.md §4.3, §7.2). */
final readonly class HostInfo
{
    /**
     * @param list<string> $phpExtensions
     */
    public function __construct(
        public string $hostname,
        public string $os,
        public string $arch,
        public bool $wsl,
        public int $cpus,
        public int $threads,
        public int $memTotalMb,
        public string $phpVersion,
        public array $phpExtensions,
        public ?string $mysqlVersion,
        public ?string $user = null,
        /** {@see PowerSwitch::state()} */
        public ?string $power = null,
    ) {
    }

    /**
     * @param ?string $mysqlVersion what the MySQL manager read from `mysqld --version`; null when there is none
     */
    public static function gather(System $system, ?string $mysqlVersion = null): self
    {
        $linux = $system->family() === 'linux';
        if ($linux) {
            [$cpus, $threads] = self::linuxCpus($system->readFile('/proc/cpuinfo') ?? '');
            $mem = Parse::meminfo($system->readFile('/proc/meminfo') ?? '')['total'] ?? 0;
        } else {
            $threads = max(1, Parse::integer($system->run(['sysctl', '-n', 'hw.ncpu']) ?? '') ?? 1);
            $cpus = max(1, Parse::integer($system->run(['sysctl', '-n', 'hw.physicalcpu']) ?? '') ?? $threads);
            $mem = intdiv(Parse::integer($system->run(['sysctl', '-n', 'hw.memsize']) ?? '') ?? 0, 1024 * 1024);
        }
        $extensions = array_map('strtolower', get_loaded_extensions());
        sort($extensions);

        return new self(
            $system->hostname(),
            $system->family(),
            $system->arch(),
            $linux && self::isWsl($system),
            $cpus,
            $threads,
            $mem,
            PHP_VERSION,
            $extensions,
            $mysqlVersion,
            // systemd and launchd set it too, for their users' services
            $system->env('USER') ?? $system->env('LOGNAME'),
            (new PowerSwitch($system))->state(),
        );
    }

    public function toClientInfo(): ClientInfo
    {
        return new ClientInfo(
            $this->hostname, $this->os, $this->arch, $this->wsl, $this->cpus, $this->threads,
            $this->memTotalMb, $this->phpVersion, $this->phpExtensions, $this->mysqlVersion, $this->user, $this->power,
        );
    }

    /** WSL sets `WSL_DISTRO_NAME`; `/proc/version` names Microsoft's kernel where the variable is lost (sudo, cron). */
    public static function isWsl(System $system): bool
    {
        return ($system->env('WSL_DISTRO_NAME') ?? '') !== ''
            || stripos($system->readFile('/proc/version') ?? '', 'microsoft') !== false;
    }

    /**
     * @return array{int, int} physical cores, hardware threads. Both are at least 1; where
     *         `/proc/cpuinfo` has no core ids (arm), the cores equal the threads.
     */
    private static function linuxCpus(string $cpuinfo): array
    {
        $threads = preg_match_all('/^processor\s*:/m', $cpuinfo);
        $threads = max(1, $threads);
        $cores = [];
        foreach (explode("\n\n", str_replace("\r", '', $cpuinfo)) as $block) {
            if (preg_match('/^physical id\s*:\s*(\d+)/m', $block, $p) === 1 && preg_match('/^core id\s*:\s*(\d+)/m', $block, $c) === 1) {
                $cores["{$p[1]}:{$c[1]}"] = true;
            }
        }

        return [$cores === [] ? $threads : count($cores), $threads];
    }
}
