<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

/**
 * The server's two LaunchAgents (B5): `dev.botfarm.server` runs `serve` and `dev.botfarm.ticker`
 * runs `tick`, each with `KeepAlive` (launchd starts it again when it exits) and `RunAtLoad`
 * (it starts at login). Their output goes to `~/.botfarm/server/logs/`.
 */
final class Launchd
{
    public const string SERVER = 'dev.botfarm.server';
    public const string TICKER = 'dev.botfarm.ticker';
    public const array LABELS = [self::SERVER, self::TICKER];

    /**
     * launchd's own PATH is `/usr/bin:/bin:/usr/sbin:/sbin`; Homebrew's directories are added so
     * the server finds `tailscale` (and later `git`, for bundles) as it does in a terminal.
     */
    public const string PATH = '/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin';

    public function __construct(private readonly Os $os, private readonly string $agentsDir)
    {
    }

    /** @param array<string, mixed> $env */
    public static function agentsDir(array $env): string
    {
        $home = $env['HOME'] ?? null;
        if (!is_string($home) || $home === '') {
            throw new \RuntimeException('HOME is not set: cannot find ~/Library/LaunchAgents');
        }

        return rtrim($home, '/') . '/Library/LaunchAgents';
    }

    public function plistPath(string $label): string
    {
        return "{$this->agentsDir}/{$label}.plist";
    }

    /** Whether both plists are in place: then `start`, `stop` and `status` go through launchctl. */
    public function installed(): bool
    {
        foreach (self::LABELS as $label) {
            if (!is_file($this->plistPath($label))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $env
     */
    public static function plist(string $label, array $arguments, string $workingDir, string $outLog, array $env): string
    {
        $x = static fn(string $s): string => htmlspecialchars($s, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $args = implode('', array_map(static fn(string $a): string => "\n        <string>{$x($a)}</string>", $arguments));
        ksort($env);
        $vars = '';
        foreach ($env as $name => $value) {
            $vars .= "\n        <key>{$x($name)}</key>\n        <string>{$x($value)}</string>";
        }

        return <<<XML
            <?xml version="1.0" encoding="UTF-8"?>
            <!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
            <!-- Written by `botfarm-server install-launchd`; `botfarm-server uninstall-launchd` removes it. -->
            <plist version="1.0">
            <dict>
                <key>Label</key>
                <string>{$x($label)}</string>
                <key>ProgramArguments</key>
                <array>{$args}
                </array>
                <key>WorkingDirectory</key>
                <string>{$x($workingDir)}</string>
                <key>EnvironmentVariables</key>
                <dict>{$vars}
                </dict>
                <key>RunAtLoad</key>
                <true/>
                <key>KeepAlive</key>
                <true/>
                <key>ThrottleInterval</key>
                <integer>10</integer>
                <key>StandardOutPath</key>
                <string>{$x($outLog)}</string>
                <key>StandardErrorPath</key>
                <string>{$x($outLog)}</string>
            </dict>
            </plist>

            XML;
    }

    public function loaded(string $label): bool
    {
        return $this->os->run(['launchctl', 'print', $this->target($label)])[0] === 0;
    }

    /** The pid of the job's process, null when it isn't loaded or isn't running. */
    public function pid(string $label): ?int
    {
        [$code, $output] = $this->os->run(['launchctl', 'print', $this->target($label)]);

        return $code === 0 && preg_match('/^\s*pid = (\d+)$/m', $output, $m) === 1 ? (int) $m[1] : null;
    }

    /**
     * Loads the plist; the job starts (RunAtLoad).
     *
     * @return array{int, string}
     */
    public function bootstrap(string $label): array
    {
        return $this->os->run(['launchctl', 'bootstrap', $this->domain(), $this->plistPath($label)]);
    }

    /**
     * Unloads it, stopping the job with SIGTERM.
     *
     * @return array{int, string}
     */
    public function bootout(string $label): array
    {
        return $this->os->run(['launchctl', 'bootout', $this->target($label)]);
    }

    /**
     * Starts a loaded job that isn't running (KeepAlive restarts it anyway, after a throttle).
     *
     * @return array{int, string}
     */
    public function kickstart(string $label): array
    {
        return $this->os->run(['launchctl', 'kickstart', $this->target($label)]);
    }

    private function domain(): string
    {
        return 'gui/' . $this->os->uid();
    }

    private function target(string $label): string
    {
        return $this->domain() . "/{$label}";
    }
}
