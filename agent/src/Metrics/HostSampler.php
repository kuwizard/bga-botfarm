<?php

declare(strict_types=1);

namespace Botfarm\Agent\Metrics;

use Botfarm\Agent\System\Capture;
use Botfarm\Agent\System\ProcessCapture;
use Botfarm\Agent\System\System;
use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\HostMetrics;

/**
 * On WSL, once a minute, the Windows host's own memory (PLAN.md §7.2): it shows whether Windows
 * is short, not just the WSL VM. `powershell.exe` takes about a second, so it runs in the
 * background and the heartbeat reports the last finished sample.
 */
final class HostSampler
{
    public const int EVERY_S = 60;

    private const array COMMAND = [
        'powershell.exe', '-NoProfile', '-Command',
        '(Get-CimInstance Win32_OperatingSystem) | Select FreePhysicalMemory,TotalVisibleMemorySize | ConvertTo-Json',
    ];

    private ?Capture $running = null;
    private ?int $startedAt = null;
    private ?HostMetrics $last = null;

    public function __construct(private readonly System $system, private readonly Clock $clock)
    {
    }

    /** Call on every heartbeat; it starts a sample when one is due. */
    public function current(): ?HostMetrics
    {
        $now = $this->clock->now()->getTimestamp();
        if ($this->running instanceof ProcessCapture && $this->startedAt !== null && $now - $this->startedAt >= self::EVERY_S) {
            $this->running->terminate(); // hung: the numbers would stay the old ones for ever
        }
        if ($this->running !== null && $this->running->finished()) {
            $output = $this->running->output();
            $this->last = $output === null ? null : Parse::windowsHost($output);
            $this->running = null;
        }
        if ($this->running === null && ($this->startedAt === null || $now - $this->startedAt >= self::EVERY_S)) {
            $this->running = $this->system->start(self::COMMAND);
            $this->startedAt = $now;
        }

        return $this->last;
    }
}
