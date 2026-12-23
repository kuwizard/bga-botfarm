<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\SystemClock;
use Botfarm\Common\Time;
use Botfarm\Server\Cli\UsageError;
use Botfarm\Server\Http\App;
use Botfarm\Server\Notify\Alerts;
use Botfarm\Server\Notify\MacNotification;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Store;

/**
 * `bin/botfarm-server` (D-BF-9, B5): runs the server's two processes, `serve` (the HTTP server,
 * {@see Serve}) and `tick` ({@see Ticker}).
 *
 * Two ways to run them, chosen by whether `install-launchd` has written the plists:
 * - **launchd** (the normal way): they start at login and again whenever they exit; `start`,
 *   `stop` and `status` go through `launchctl`;
 * - **pid files** (no plists): `start` launches both in the background and records their pids in
 *   `~/.botfarm/server/run/`; nothing restarts them.
 */
final class ServerCli
{
    public const int OK = 0;
    public const int FAILED = 1;
    public const int USAGE = 2;

    /** How long `start` waits for `/` to answer, and `stop` for a process to exit. */
    private const int START_WAIT_S = 10;
    private const int STOP_WAIT_S = 5;

    /** Process name → [launchd label, the `botfarm-server` command it runs] */
    private const array PROCESSES = ['server' => [Launchd::SERVER, 'serve'], 'ticker' => [Launchd::TICKER, 'tick']];

    private const string USAGE_TEXT = <<<'TXT'
        Usage: botfarm-server <command>

        Commands:
          start              start the server and the ticker (through launchd once installed)
          stop               stop them
          status [--json]    whether they run, and whether the server answers; exit 1 if not
          doctor [--json]    check Tailscale, the server's addresses, and each client's network and clock;
                             exit 1 if something fails (doc/NETWORK.md)
          install-launchd    install both as LaunchAgents (start at login, restart on exit), and start them
          uninstall-launchd  stop them and remove the LaunchAgents
          serve              the HTTP server, in the foreground (what launchd and start run)
          tick               the ticker, in the foreground (what launchd and start run)

        Environment: BOTFARM_SERVER_HOME (default ~/.botfarm/server), BOTFARM_SERVER_PORT (default 8787).

        TXT;

    private readonly string $home;
    private readonly Launchd $launchd;
    private readonly Meta $meta;

    /**
     * @param array<string, mixed> $env `getenv()`
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly Os $os,
        private readonly array $env,
        private readonly string $root,
        private $out,
        private $err,
    ) {
        $this->home = App::home($env);
        $this->launchd = new Launchd($os, Launchd::agentsDir($env));
        $this->meta = new Meta($store);
    }

    /**
     * What `bin/botfarm-server` runs.
     *
     * @param list<string> $argv
     * @param array<string, mixed> $env
     * @param resource $out STDOUT
     * @param resource $err STDERR
     */
    public static function main(array $argv, array $env, $out, $err): int
    {
        $clock = new SystemClock();

        return (new self(App::openStore($env, $clock), $clock, new SystemOs(), $env, dirname(__DIR__, 3), $out, $err))->run(array_slice($argv, 1));
    }

    /** @param list<string> $args the arguments after the script's name */
    public function run(array $args): int
    {
        $command = array_shift($args);
        try {
            if (!in_array($command, ['status', 'doctor'], true) && $args !== []) {
                throw new UsageError("Unexpected argument: {$args[0]}");
            }

            return match ($command) {
                'start' => $this->start(),
                'stop' => $this->stop(),
                'status' => $this->status(self::jsonFlag($args)),
                'doctor' => $this->doctor(self::jsonFlag($args)),
                'install-launchd' => $this->installLaunchd(),
                'uninstall-launchd' => $this->uninstallLaunchd(),
                'serve' => $this->serve()->run(),
                'tick' => $this->tick(),
                null, 'help', '--help', '-h' => $this->usage($command === null ? $this->err : $this->out, $command === null ? self::USAGE : self::OK),
                default => throw new UsageError("Unknown command: {$command}"),
            };
        } catch (UsageError $e) {
            fwrite($this->err, "botfarm-server: {$e->getMessage()}\n\n" . self::USAGE_TEXT);

            return self::USAGE;
        }
    }

    public function serve(): Serve
    {
        return new Serve($this->os, $this->meta, $this->clock, $this->log(), $this->root, $this->home, $this->stringEnv());
    }

    private function tick(): int
    {
        $log = $this->log();
        $caffeinate = new Caffeinate($this->os, $log, "{$this->home}/logs/caffeinate.out");
        (new Ticker($this->store, $this->clock, $log, $caffeinate, new Alerts($this->store, new MacNotification($this->os), $log)))->run($this->os);

        return self::OK;
    }

    private function start(): int
    {
        if ($this->launchd->installed()) {
            foreach (self::PROCESSES as $name => [$label]) {
                [$code, $output] = $this->launchd->loaded($label) ? $this->launchd->kickstart($label) : $this->launchd->bootstrap($label);
                if ($code !== 0) {
                    fwrite($this->err, "botfarm-server: launchctl could not start {$label}: " . trim($output) . "\n");
                }
            }
        } else {
            $this->ensureDir("{$this->home}/run");
            $this->ensureDir("{$this->home}/logs");
            foreach (self::PROCESSES as $name => [, $command]) {
                $pid = $this->pidFromFile($name);
                if ($pid !== null) {
                    fwrite($this->out, "{$name} is already running (pid {$pid})\n");
                    continue;
                }
                $pid = $this->os->spawn([PHP_BINARY, "{$this->root}/bin/botfarm-server", $command], $this->root, "{$this->home}/logs/{$name}.out", $this->stringEnv());
                file_put_contents($this->pidFile($name), "{$pid}\n");
            }
        }

        $deadline = $this->clock->now()->getTimestamp() + self::START_WAIT_S;
        while ($this->httpStatus() !== 200 && $this->clock->now()->getTimestamp() < $deadline) {
            $this->os->sleep(0.25);
        }

        return $this->status(false);
    }

    private function stop(): int
    {
        if ($this->launchd->installed()) {
            foreach (self::PROCESSES as $name => [$label]) {
                if ($this->launchd->loaded($label)) {
                    // Synchronous: launchd sends SIGTERM and waits for the job to exit
                    $this->launchd->bootout($label);
                    fwrite($this->out, "{$name} stopped\n");
                } else {
                    fwrite($this->out, "{$name} was not running\n");
                }
            }
            fwrite($this->out, "They start again at login; `botfarm-server uninstall-launchd` removes them for good.\n");
        } else {
            foreach (self::PROCESSES as $name => $unused) {
                $pid = $this->pidFromFile($name);
                if ($pid === null) {
                    fwrite($this->out, "{$name} was not running\n");
                } else {
                    $this->terminate($pid, group: true);
                    fwrite($this->out, "{$name} stopped (pid {$pid})\n");
                }
                @unlink($this->pidFile($name));
            }
        }
        $this->stopLeftoverListeners();

        return self::OK;
    }

    /**
     * `serve` stops its listeners on SIGTERM and forgets them. If it was killed instead, they
     * are still serving: their pids are still in `server_meta`.
     */
    private function stopLeftoverListeners(): void
    {
        foreach ($this->listeners() as $listen => $pid) {
            if ($this->os->alive($pid)) {
                $this->terminate($pid, group: true);
                fwrite($this->out, "stopped a leftover php -S on {$listen} (pid {$pid})\n");
            }
        }
        $this->meta->delete(Serve::LISTEN_KEY);
    }

    /** SIGTERM, then SIGKILL if it hasn't exited in {@see STOP_WAIT_S}. */
    private function terminate(int $pid, bool $group): void
    {
        $group ? $this->os->signalGroup($pid, SIGTERM) : $this->os->signal($pid, SIGTERM);
        $deadline = $this->clock->now()->getTimestamp() + self::STOP_WAIT_S;
        while ($this->os->alive($pid) && $this->clock->now()->getTimestamp() < $deadline) {
            $this->os->sleep(0.1);
        }
        if ($this->os->alive($pid)) {
            $group ? $this->os->signalGroup($pid, SIGKILL) : $this->os->signal($pid, SIGKILL);
        }
    }

    private function status(bool $json): int
    {
        $managed = $this->launchd->installed();
        $process = function (string $name) use ($managed): array {
            $pid = $managed ? $this->launchd->pid(self::PROCESSES[$name][0]) : $this->pidFromFile($name);

            return ['running' => $pid !== null, 'pid' => $pid];
        };
        $processes = ['server' => $process('server'), 'ticker' => $process('ticker')];
        $now = $this->clock->now();
        $lastTick = $this->meta->get(Ticker::LAST_TICK_KEY);
        $caffeinate = $this->meta->get(Ticker::CAFFEINATE_KEY);
        $caffeinatePid = $caffeinate !== null && $this->os->alive((int) $caffeinate) ? (int) $caffeinate : null;
        $url = $this->url();
        $http = $this->httpStatus();
        $status = [
            'managed_by' => $managed ? 'launchd' : 'pid files',
            'server' => $processes['server'] + ['listen' => $processes['server']['running'] ? array_keys($this->listeners()) : []],
            'ticker' => $processes['ticker'] + [
                'last_tick' => $lastTick,
                'last_tick_age_s' => $lastTick !== null && Time::isValid($lastTick) ? $now->getTimestamp() - Time::parse($lastTick)->getTimestamp() : null,
            ],
            'http' => ['url' => $url, 'status' => $http],
            'started_at' => $this->meta->get(Ticker::STARTED_KEY),
            'caffeinate_pid' => $caffeinatePid,
        ];
        $ok = $processes['server']['running'] && $processes['ticker']['running'] && $http === 200;

        if ($json) {
            fwrite($this->out, Json::encode($status + ['ok' => $ok], 'status') . "\n");
        } else {
            $line = static fn(array $p): string => $p['running'] ? "running (pid {$p['pid']})" : 'not running';
            $listen = $status['server']['listen'] === [] ? '' : ', listening on ' . implode(', ', $status['server']['listen']);
            $tick = $status['ticker']['last_tick_age_s'] === null ? 'never ticked' : "last tick {$status['ticker']['last_tick_age_s']} s ago";
            fwrite($this->out, sprintf(
                "server      %s%s\nticker      %s, %s\nhttp        %s %s\nstarted at  %s\ncaffeinate  %s\nmanaged by  %s\n",
                $line($processes['server']), $listen,
                $line($processes['ticker']), $tick,
                $url, $http === null ? 'does not answer' : "answers {$http}",
                $status['started_at'] ?? 'never',
                $caffeinatePid === null ? 'not held' : "held (pid {$caffeinatePid})",
                $status['managed_by'],
            ));
        }

        return $ok ? self::OK : self::FAILED;
    }

    private function doctor(bool $json): int
    {
        $listening = array_keys(array_filter($this->listeners(), $this->os->alive(...)));
        $checks = (new Doctor($this->store, $this->clock, $this->os, Serve::port($this->env), (string) gethostname()))->checks($listening);
        $ok = !in_array('fail', array_column($checks, 'level'), true);
        if ($json) {
            fwrite($this->out, Json::encode(['checks' => $checks, 'ok' => $ok], 'doctor') . "\n");
        } else {
            $width = max(array_map(static fn(array $c): int => strlen($c['check']), $checks));
            foreach ($checks as $c) {
                fwrite($this->out, sprintf("%-4s  %-{$width}s  %s\n", $c['level'] === 'fail' ? 'FAIL' : $c['level'], $c['check'], $c['text']));
            }
        }

        return $ok ? self::OK : self::FAILED;
    }

    private function installLaunchd(): int
    {
        foreach (self::PROCESSES as $name => $unused) {
            $pid = $this->pidFromFile($name);
            if ($pid !== null) {
                fwrite($this->err, "botfarm-server: {$name} is running from `start` (pid {$pid}); run `botfarm-server stop` first\n");

                return self::FAILED;
            }
        }
        $this->ensureDir("{$this->home}/logs");
        $this->ensureDir(Launchd::agentsDir($this->env));
        $env = ['PATH' => Launchd::PATH, 'HOME' => $this->stringEnv()['HOME'] ?? ''];
        foreach (['BOTFARM_SERVER_HOME', 'BOTFARM_SERVER_PORT'] as $name) {
            $value = $this->stringEnv()[$name] ?? '';
            if ($value !== '') {
                $env[$name] = $value;
            }
        }
        // Homebrew's PHP_BINARY is versioned (…/Cellar/php/8.5.12_1/bin/php): the first `brew upgrade`
        // would remove it from under the plists. The `php` on the PATH is a link that follows upgrades
        $php = $this->os->find('php', ['/opt/homebrew/bin', '/usr/local/bin']) ?? PHP_BINARY;
        foreach (self::PROCESSES as $name => [$label, $command]) {
            $plist = Launchd::plist($label, [$php, "{$this->root}/bin/botfarm-server", $command], $this->root, "{$this->home}/logs/{$name}.out", $env);
            file_put_contents($this->launchd->plistPath($label), $plist);
            if ($this->launchd->loaded($label)) {
                $this->launchd->bootout($label); // an older plist: load the new one
            }
            [$code, $output] = $this->launchd->bootstrap($label);
            if ($code !== 0) {
                fwrite($this->err, "botfarm-server: launchctl could not load {$label}: " . trim($output) . "\n");

                return self::FAILED;
            }
            fwrite($this->out, "installed {$this->launchd->plistPath($label)}\n");
        }

        return $this->start();
    }

    private function uninstallLaunchd(): int
    {
        foreach (self::PROCESSES as $name => [$label]) {
            if ($this->launchd->loaded($label)) {
                $this->launchd->bootout($label);
            }
            $plist = $this->launchd->plistPath($label);
            if (is_file($plist)) {
                unlink($plist);
                fwrite($this->out, "removed {$plist}\n");
            }
        }
        $this->stopLeftoverListeners();

        return self::OK;
    }

    private function log(): Log
    {
        return new Log("{$this->home}/logs/server.log", $this->clock);
    }

    private function url(): string
    {
        return 'http://127.0.0.1:' . Serve::port($this->env) . '/';
    }

    private function httpStatus(): ?int
    {
        return $this->os->httpStatus($this->url(), 1.0);
    }

    /** @return array<string, int> pid by `<address>:<port>` */
    private function listeners(): array
    {
        $stored = $this->meta->get(Serve::LISTEN_KEY);
        $listeners = [];
        foreach ($stored === null ? [] : Json::decodeObject($stored, Serve::LISTEN_KEY) as $listen => $pid) {
            if (is_int($pid)) {
                $listeners[$listen] = $pid;
            }
        }

        return $listeners;
    }

    private function pidFile(string $name): string
    {
        return "{$this->home}/run/{$name}.pid";
    }

    /** The pid in the file, if that process still runs. */
    private function pidFromFile(string $name): ?int
    {
        $text = @file_get_contents($this->pidFile($name));
        $pid = $text === false ? 0 : (int) trim($text);

        return $pid > 0 && $this->os->alive($pid) ? $pid : null;
    }

    /** @return array<string, string> */
    private function stringEnv(): array
    {
        return array_filter($this->env, is_string(...));
    }

    private function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}"); // @codeCoverageIgnore
        }
    }

    /** @param list<string> $args */
    private static function jsonFlag(array $args): bool
    {
        foreach ($args as $arg) {
            if ($arg !== '--json') {
                throw new UsageError("Unexpected argument: {$arg}");
            }
        }

        return $args !== [];
    }

    /** @param resource $stream */
    private function usage($stream, int $code): int
    {
        fwrite($stream, self::USAGE_TEXT);

        return $code;
    }
}
