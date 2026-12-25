<?php

declare(strict_types=1);

namespace Botfarm\Agent\System;

use Botfarm\Common\Protocol\ClientInfo;
use Botfarm\Common\Protocol\PowerMode;

/**
 * Switches this computer off, or puts it to sleep, until a time (PLAN.md §9.3, H6).
 *
 * That needs root, so all of it is in `botfarm-power`, a script of root's that `install.sh` writes, together
 * with the one sudo rule for it. The script checks everything itself; it prints `ok`, or why not.
 */
final class PowerSwitch
{
    public const string SCRIPT = '/usr/local/sbin/botfarm-power';

    public function __construct(private readonly System $system)
    {
    }

    /** @return ?string {@see ClientInfo::POWER_READY}, or why it can't; null when the installer didn't allow it (WSL, macOS, a rented server) */
    public function state(): ?string
    {
        return $this->system->isExecutable(self::SCRIPT) ? $this->ask('check') ?? ClientInfo::POWER_READY : null;
    }

    /** People logged in here, at the computer or through ssh; null where it can't switch itself off, and when logind doesn't say. */
    public function logins(): ?int
    {
        $sessions = $this->system->isExecutable(self::SCRIPT) ? $this->system->run(['loginctl', 'list-sessions', '--no-legend']) : null;
        if ($sessions === null) {
            return null;
        }
        // The agent's own systemd is a session too, of the class `manager`; a login screen is a `greeter`
        $people = array_filter(
            explode("\n", trim($sessions)),
            static fn(string $line): bool => trim($line) !== '' && preg_match('/\s(manager|manager-early|greeter|background)\s/', "{$line} ") !== 1,
        );

        return count($people);
    }

    /** Sets the clock and reads it back. @return ?string null = set; else why not */
    public function set(int $until): ?string
    {
        return $this->ask('set', (string) $until);
    }

    /**
     * Off: returns within a second or so, and systemd's stop signal follows. Sleep: returns when the computer
     * is awake again.
     *
     * @return ?string null = done; else why not, and the computer is still on
     */
    public function go(PowerMode $mode, int $until): ?string
    {
        return $this->ask($mode->value, (string) $until);
    }

    private function ask(string ...$args): ?string
    {
        // -n: without the rule sudo would wait for a password that nobody types
        $out = $this->system->run(['sudo', '-n', self::SCRIPT, ...array_values($args)]);
        if ($out === null) {
            return 'sudo does not allow ' . self::SCRIPT . ': run the installer once more';
        }
        $said = trim($out);

        return $said === 'ok' ? null : ($said === '' ? self::SCRIPT . ' said nothing' : $said);
    }
}
