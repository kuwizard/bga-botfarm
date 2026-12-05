<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

use Botfarm\Common\Log;

/**
 * Keeps the Mac awake while a run is playing (D-BF-11): `caffeinate -is` prevents idle sleep and,
 * on AC power, system sleep. It doesn't stop a closed lid on battery.
 *
 * Started and stopped by pid. `-w <ticker pid>` makes caffeinate exit by itself when the ticker
 * does, so a ticker killed with -9 (or restarted by launchd) never leaves the Mac awake forever.
 */
final class Caffeinate
{
    private ?int $pid = null;
    private bool $missingLogged = false;

    public function __construct(
        private readonly Os $os,
        private readonly Log $log,
        private readonly string $logFile,
    ) {
    }

    /** Holds it (starting caffeinate again if it died); null when there is no caffeinate (not a Mac). */
    public function hold(): ?int
    {
        if ($this->pid !== null && $this->os->alive($this->pid)) {
            return $this->pid;
        }
        $caffeinate = $this->os->find('caffeinate', ['/usr/bin']);
        if ($caffeinate === null) {
            if (!$this->missingLogged) {
                $this->log->warn('caffeinate_missing', 'No caffeinate on this machine: it may sleep during a run');
                $this->missingLogged = true;
            }

            return null;
        }
        $this->pid = $this->os->spawn([$caffeinate, '-is', '-w', (string) $this->os->pid()], '/', $this->logFile, []);
        $this->log->info('caffeinate_held', 'A run is playing: holding caffeinate', ['pid' => $this->pid]);

        return $this->pid;
    }

    public function release(): void
    {
        if ($this->pid === null) {
            return;
        }
        $this->os->signal($this->pid, SIGTERM);
        $this->log->info('caffeinate_released', 'No run is playing: caffeinate released', ['pid' => $this->pid]);
        $this->pid = null;
    }
}
