<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

use Botfarm\Server\Http\Auth;

/** The Mac's Tailscale, through its CLI (D-BF-4, H1). `doc/NETWORK.md` says how it is set up. */
final readonly class Tailscale
{
    /** Where the CLI is when launchd's short PATH doesn't have it. */
    private const array DIRS = ['/opt/homebrew/bin', '/usr/local/bin'];
    private const string APP_DIR = '/Applications/Tailscale.app/Contents/MacOS';

    private const int PINGS = 3;
    private const int PING_TIMEOUT_S = 3;

    public function __construct(private Os $os)
    {
    }

    /** The CLI, or the app's own binary, which is one too; null when Tailscale isn't installed. */
    public function program(): ?string
    {
        return $this->os->find('tailscale', self::DIRS) ?? $this->os->find('Tailscale', [self::APP_DIR]);
    }

    /** This Mac's address on the tailnet; null when Tailscale is missing or down. */
    public function ip(): ?string
    {
        $program = $this->program();
        if ($program === null) {
            return null;
        }
        [$code, $output] = $this->os->run([$program, 'ip', '-4']);
        $ip = trim(explode("\n", $output)[0]);

        return $code === 0 && self::isTailnetIp($ip) ? $ip : null;
    }

    /** null when Tailscale is missing or doesn't answer with its status. */
    public function status(): ?TailscaleStatus
    {
        $program = $this->program();

        // No look at the exit code: a stopped Tailscale may exit 1 and still say so in its JSON
        return $program === null ? null : TailscaleStatus::parse($this->os->run([$program, 'status', '--json'])[1]);
    }

    /**
     * How a device answers: `12ms, direct` or `80ms, relayed by DERP(fra)`; null when it doesn't.
     *
     * The exit code says nothing here: `tailscale ping` tries for a direct path, and also fails when
     * the device answered through a relay only, which is slower but works.
     */
    public function ping(string $ip): ?string
    {
        [, $output] = $this->os->run([
            (string) $this->program(), 'ping', '--c=' . self::PINGS, '--timeout=' . self::PING_TIMEOUT_S . 's', $ip,
        ]);
        if (preg_match_all('/^pong from .* via (\S+) in (\S+)/m', $output, $pongs, PREG_SET_ORDER) < 1) {
            return null;
        }
        [, $via, $time] = $pongs[count($pongs) - 1]; // the first ones may be relayed while it looks for a direct path

        return $time . (filter_var(preg_replace('/:\d+$/D', '', $via), FILTER_VALIDATE_IP) !== false || str_starts_with($via, '[')
            ? ', direct' : ", relayed by {$via}");
    }

    /** Only an address of the tailnet's range: never the LAN (D-BF-4). */
    public static function isTailnetIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && !str_starts_with($ip, '127.') && Auth::isUiAddress($ip);
    }
}
