<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Time;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Store\Meta;

/**
 * `botfarm-server serve` (B5): the HTTP server, in the foreground (launchd runs it; so does
 * `start`, in the background).
 *
 * It listens on 127.0.0.1 and on the Mac's Tailscale address, never on the LAN (D-BF-4). One
 * `php -S` listens on one address only, so there is one per address, each with
 * `PHP_CLI_SERVER_WORKERS=8` (Pavel, 2026-12-05), and this process supervises them:
 * - a listener that exits is started again, after 1 s, then 2, 4, … up to 30 s while it keeps
 *   failing (the port is taken);
 * - the addresses are looked up again every minute: Tailscale may come up after the server at
 *   boot, or change its address;
 * - on SIGTERM/SIGINT it stops them all and exits.
 *
 * Each listener runs in a process group of its own and is stopped through the group: a SIGTERM
 * to `php -S` alone leaves its workers serving as orphans ({@see SystemOs::NEW_SESSION}).
 */
final class Serve
{
    public const int DEFAULT_PORT = 8787;
    public const int WORKERS = 8;
    /** `server_meta`: `{"<address>:<port>": <pid>}` of the running listeners, for `status` and `stop`. */
    public const string LISTEN_KEY = 'server.listen';

    private const int ADDRESSES_EVERY_S = 60;
    private const int MAX_BACKOFF_S = 30;
    /** A listener up this long is healthy again: its next failure restarts it after 1 s. */
    private const int HEALTHY_AFTER_S = 60;
    private const int STOP_WAIT_S = 3;

    /** Where the Tailscale CLI is when launchd's short PATH doesn't have it. */
    private const array TAILSCALE_DIRS = ['/opt/homebrew/bin', '/usr/local/bin'];
    private const string TAILSCALE_APP_DIR = '/Applications/Tailscale.app/Contents/MacOS';

    /** @var array<string, int> pid by address */
    private array $listeners = [];
    /** @var array<string, int> when each listener started (unix time) */
    private array $since = [];
    /** @var array<string, int> unix time before which an address isn't started again */
    private array $retryAt = [];
    /** @var array<string, int> seconds to wait after its next failure */
    private array $backoff = [];
    private bool $stopping = false;

    /** @param array<string, string> $env the environment for the listeners */
    public function __construct(
        private readonly Os $os,
        private readonly Meta $meta,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly string $root,
        private readonly string $home,
        private readonly array $env,
    ) {
    }

    /** @param array<string, mixed> $env */
    public static function port(array $env): int
    {
        $port = $env['BOTFARM_SERVER_PORT'] ?? null;

        return is_string($port) && preg_match('/^[1-9]\d{0,4}$/D', $port) === 1 && (int) $port <= 65535 ? (int) $port : self::DEFAULT_PORT;
    }

    /**
     * 127.0.0.1, and the Tailscale IPv4 address when Tailscale is installed and up.
     * `BOTFARM_SERVER_BIND` (comma-separated) replaces them, for tests.
     *
     * @return list<string>
     */
    public function addresses(): array
    {
        $bind = $this->env['BOTFARM_SERVER_BIND'] ?? '';
        if ($bind !== '') {
            return array_values(array_filter(array_map(trim(...), explode(',', $bind)), static fn(string $a): bool => $a !== ''));
        }
        $addresses = ['127.0.0.1'];
        $tailscale = $this->os->find('tailscale', self::TAILSCALE_DIRS) ?? $this->os->find('Tailscale', [self::TAILSCALE_APP_DIR]);
        if ($tailscale !== null) {
            [$code, $output] = $this->os->run([$tailscale, 'ip', '-4']);
            $ip = trim(explode("\n", $output)[0]);
            // Only an address of the tailnet's range: never the LAN (D-BF-4)
            if ($code === 0 && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && $ip !== '127.0.0.1' && Auth::isUiAddress($ip)) {
                $addresses[] = $ip;
            }
        }

        return $addresses;
    }

    /** Supervises until SIGTERM/SIGINT (or `$loops` seconds, for tests); returns the exit code. */
    public function run(?int $loops = null): int
    {
        $this->os->onStop(function (): void {
            $this->stopping = true;
        });
        $now = $this->clock->now();
        $this->meta->set(Ticker::STARTED_KEY, Time::format($now));
        $this->log->info('server_started', 'Server started', ['pid' => $this->os->pid(), 'port' => self::port($this->env)]);

        $wanted = [];
        $nextLookup = 0;
        for ($n = 0; !$this->stopping && ($loops === null || $n < $loops); $n++) {
            $time = $this->clock->now()->getTimestamp();
            if ($time >= $nextLookup) {
                $found = $this->addresses();
                if ($found !== $wanted) {
                    $this->log->info('server_addresses', 'Listening on ' . implode(', ', $found), ['addresses' => $found]);
                }
                $wanted = $found;
                $nextLookup = $time + self::ADDRESSES_EVERY_S;
            }
            $this->supervise($wanted, $time);
            $this->os->sleep(1);
        }
        $this->stopAll();
        $this->log->info('server_stopped', 'Server stopped');

        return 0;
    }

    /** @param list<string> $wanted */
    private function supervise(array $wanted, int $time): void
    {
        $changed = false;
        foreach ($this->listeners as $address => $pid) {
            if (!in_array($address, $wanted, true)) {
                $this->log->info('listener_removed', "{$address} is no longer an address of this Mac");
                $this->stopListeners([$address => $pid]);
                $changed = true;
            } elseif (!$this->os->childRunning($pid)) {
                // Its workers may still hold the port: stop the whole group before starting again
                $this->os->signalGroup($pid, SIGTERM);
                unset($this->listeners[$address]);
                $wait = ($time - $this->since[$address] >= self::HEALTHY_AFTER_S) ? 1 : ($this->backoff[$address] ?? 1);
                $this->retryAt[$address] = $time + $wait;
                $this->backoff[$address] = min(2 * $wait, self::MAX_BACKOFF_S);
                $this->log->warn('listener_exited', "php -S on {$address} exited; starting it again in {$wait} s", ['pid' => $pid]);
                $changed = true;
            }
        }
        foreach ($wanted as $address) {
            if (!isset($this->listeners[$address]) && $time >= ($this->retryAt[$address] ?? 0)) {
                $this->listeners[$address] = $this->start($address);
                $this->since[$address] = $time;
                $changed = true;
            }
        }
        if ($changed) {
            $this->recordListeners();
        }
    }

    private function start(string $address): int
    {
        $listen = $this->listenAddress($address);
        $pid = $this->os->startChild(
            [
                PHP_BINARY,
                // No line per request (every heartbeat of every client), but PHP's own errors still
                // reach a file: the Kernel logs exceptions, this catches fatal errors
                '-q', '-d', 'log_errors=1', '-d', "error_log={$this->home}/logs/php-errors.log",
                '-S', $listen, "{$this->root}/server/public/router.php",
            ],
            $this->root,
            "{$this->home}/logs/http.out",
            [...$this->env, 'PHP_CLI_SERVER_WORKERS' => (string) self::WORKERS],
        );
        $this->log->info('listener_started', "php -S on {$listen}", ['pid' => $pid]);

        return $pid;
    }

    private function listenAddress(string $address): string
    {
        return (str_contains($address, ':') ? "[{$address}]" : $address) . ':' . self::port($this->env);
    }

    private function stopAll(): void
    {
        $this->stopListeners($this->listeners);
        $this->meta->delete(self::LISTEN_KEY);
    }

    /** @param array<string, int> $listeners */
    private function stopListeners(array $listeners): void
    {
        foreach ($listeners as $pid) {
            $this->os->signalGroup($pid, SIGTERM);
        }
        $deadline = $this->clock->now()->getTimestamp() + self::STOP_WAIT_S;
        foreach ($listeners as $address => $pid) {
            while ($this->os->childRunning($pid) && $this->clock->now()->getTimestamp() < $deadline) {
                $this->os->sleep(0.1);
            }
            // The master may be gone while a worker still serves: the group gets SIGKILL either way
            $this->os->signalGroup($pid, SIGKILL);
            $this->os->childRunning($pid); // reaps it
            unset($this->listeners[$address]);
        }
    }

    private function recordListeners(): void
    {
        $listen = [];
        foreach ($this->listeners as $address => $pid) {
            $listen[$this->listenAddress($address)] = $pid;
        }
        $this->meta->set(self::LISTEN_KEY, Json::encode((object) $listen, 'listeners'));
    }
}
