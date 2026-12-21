<?php

declare(strict_types=1);

namespace Botfarm\Agent\Mysql;

use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Events;
use Botfarm\Agent\Metrics\Parse;
use Botfarm\Agent\Runtime\Runtime;
use Botfarm\Agent\System\System;
use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\Event;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;

/**
 * The agent's MySQL (PLAN.md §7.2 E2), ported from the games' `tools/harness/start-db.sh`: MySQL 8.4
 * running natively on 127.0.0.1:3307 as root/root, each project in schemas of its own.
 *
 * Native, not in a container: a game makes ~13,000 queries, and a round trip through a container's
 * network was 0.2–0.35 ms against 0.03 ms natively (the whole suite took 65 s instead of 30 s).
 * Two options of the stock server are off, neither of which changes what a query does: the binary
 * log, and the flush to disk on every commit (plus the doublewrite buffer). The data lives in RAM
 * on Linux ({@see MysqlPaths::choose()}).
 *
 * A MySQL that already answers on 3307 and wasn't started by the agent (a game's old start-db.sh,
 * or another user's) is used as it is, with an event, and is never stopped or restarted by us.
 *
 * Everything here talks to the computer through {@see System}, {@see MysqlProbe} and
 * {@see Runtime}, so the tests run it all against fakes; the real start is checked by hand
 * (`botfarm-agent mysql start|status|stop`).
 */
final class MysqlManager
{
    public const string HOST = '127.0.0.1';
    public const int PORT = 3307;
    public const int DEFAULT_BUFFER_POOL_MB = 1024;
    public const int CHECK_EVERY_S = 10;
    public const int FAILURES_BEFORE_RESTART = 3;
    /** Seconds to wait for a new server to answer; a first start initializes the data directory first */
    public const int START_WAIT_S = 60;
    /** Seconds a stopping server gets to flush and exit before it is killed */
    public const int STOP_WAIT_S = 30;

    private bool $external = false;
    private bool $up = false;
    private int $failures = 0;
    private int $nextCheckAt = 0;
    private bool $reportedExternalDown = false;

    public function __construct(
        private readonly System $system,
        private readonly MysqlProbe $probe,
        private readonly Runtime $runtime,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly Events $events,
        private readonly AgentHome $home,
        private readonly int $bufferPoolMb = self::DEFAULT_BUFFER_POOL_MB,
    ) {
    }

    public function paths(): MysqlPaths
    {
        return MysqlPaths::choose($this->home, $this->system);
    }

    public function bufferPoolMb(): int
    {
        return $this->bufferPoolMb;
    }

    /** The version `mysqld --version` reports, null when there is no MySQL here (enroll's `mysql_version`). */
    public function version(): ?string
    {
        try {
            $binary = (new MysqlLocator($this->system))->find($this->paths());
        } catch (\RuntimeException) {
            return null;
        }

        return MysqlBinary::parseVersion($this->system->run($binary->wrap([$binary->mysqld, '--version'])) ?? '');
    }

    /**
     * The pid file's process, when it lives: the server this agent started. The file outlives a WSL
     * restart or a crash, and its pid is then soon another program's, which must never be signalled:
     * so the process must have been started with our `--pid-file`. When ps can't tell, it is ours.
     */
    public function ownPid(): ?int
    {
        $pid = Parse::integer($this->system->readFile($this->paths()->pidFile()) ?? '');

        if ($pid === null || !$this->system->alive($pid)) {
            return null;
        }
        $command = $this->system->run(['ps', '-o', 'args=', '-p', (string) $pid]);

        return $command === null || str_contains($command, "--pid-file={$this->paths()->pidFile()}") ? $pid : null;
    }

    /** True when the server answering on 3307 is not the agent's. */
    public function isExternal(): bool
    {
        return $this->external;
    }

    /** Whether the last look found a MySQL that answers: no game is started without one. */
    public function isUp(): bool
    {
        return $this->up;
    }

    /**
     * Makes sure a MySQL answers: uses the one that does, or starts one.
     *
     * @throws \RuntimeException when it can't be started; the message says why and where to look
     */
    public function ensureUp(): void
    {
        if ($this->probe->ping()) {
            $this->up = true;
            $this->external = $this->ownPid() === null;
            if ($this->external) {
                $this->note('mysql_external', 'A MySQL already answers on ' . self::HOST . ':' . self::PORT . ' and was not started by the agent: using it, and leaving it alone');
            }

            return;
        }
        $this->external = false;
        $this->start();
    }

    /**
     * The health check, called from the agent's loop: a connect every 10 s, a restart after 3
     * failures in a row (§7.2). A restart that fails is retried 30 s later, and says so each time.
     */
    public function tick(): void
    {
        $now = $this->clock->now()->getTimestamp();
        if ($now < $this->nextCheckAt) {
            return;
        }
        $this->nextCheckAt = $now + self::CHECK_EVERY_S;
        if ($this->probe->ping()) {
            $this->up = true;
            $this->failures = 0;
            $this->reportedExternalDown = false;

            return;
        }
        $this->up = false;
        if (++$this->failures < self::FAILURES_BEFORE_RESTART) {
            return;
        }
        $this->failures = 0;
        try {
            if ($this->external) {
                if (!$this->reportedExternalDown) {
                    $this->reportedExternalDown = true;
                    $this->log->warn('mysql_external_down', 'The MySQL on ' . self::PORT . ' that the agent found running stopped answering; starting its own');
                }
                $this->external = false;
                $this->start();
            } else {
                $this->log->warn('mysql_restart', 'MySQL did not answer ' . self::FAILURES_BEFORE_RESTART . ' times in a row: restarting it');
                $this->restart();
            }
        } catch (\RuntimeException $e) {
            $this->log->error('mysql_restart_failed', "MySQL could not be restarted: {$e->getMessage()}");
        }
    }

    /**
     * The `restart_mysql` command, and the health check's remedy.
     *
     * @throws \RuntimeException
     */
    public function restart(): void
    {
        if ($this->external) {
            throw new \RuntimeException('The MySQL on ' . self::PORT . ' was not started by the agent; not touching it');
        }
        $this->stop();
        $this->start();
    }

    /**
     * Stops the agent's own server: SIGTERM, 30 s to exit, then SIGKILL.
     *
     * @return bool false when the agent has none running
     */
    public function stop(): bool
    {
        $pid = $this->ownPid();
        if ($pid === null) {
            return false;
        }
        $this->up = false;
        $this->system->kill($pid, SIGTERM);
        for ($i = 0; $i < self::STOP_WAIT_S && $this->system->alive($pid); $i++) {
            $this->runtime->sleep(1.0);
        }
        if ($this->system->alive($pid)) {
            $this->log->warn('mysql_killed', "MySQL (pid {$pid}) did not stop in " . self::STOP_WAIT_S . ' s: killed');
            $this->system->kill($pid, SIGKILL);
            // Its pid file and socket lock stay behind a killed server
            $paths = $this->paths();
            foreach ([$paths->pidFile(), $paths->socket(), "{$paths->socket()}.lock"] as $file) {
                $this->system->deleteFile($file);
            }
        }
        $this->log->info('mysql_stopped', "MySQL (pid {$pid}) stopped");

        return true;
    }

    /**
     * What `botfarm-agent mysql status` shows.
     *
     * @return array{running: bool, managed: bool, pid: int|null, version: string|null, binary: string|null, data: string, socket: string, buffer_pool_mb: int}
     */
    public function status(): array
    {
        $paths = $this->paths();
        try {
            $binary = (new MysqlLocator($this->system))->find($paths)->mysqld;
        } catch (\RuntimeException) {
            $binary = null;
        }
        $pid = $this->ownPid();

        return [
            'running' => $this->probe->ping(),
            'managed' => $pid !== null,
            'pid' => $pid,
            'version' => $this->version(),
            'binary' => $binary,
            'data' => $paths->data,
            'socket' => $paths->socket(),
            'buffer_pool_mb' => $this->bufferPoolMb,
        ];
    }

    /**
     * The flags of `start-db.sh`, plus the buffer pool size and the pid file. Public for the tests.
     *
     * @return list<string>
     */
    public function flags(MysqlPaths $paths): array
    {
        return [
            '--no-defaults',
            "--datadir={$paths->data}",
            '--port=' . self::PORT,
            '--bind-address=' . self::HOST,
            "--socket={$paths->socket()}",
            "--pid-file={$paths->pidFile()}",
            '--mysqlx=OFF',
            '--skip-log-bin',
            '--innodb-flush-log-at-trx-commit=2',
            '--innodb-doublewrite=OFF',
            '--max-connections=500',
            "--innodb-buffer-pool-size={$this->bufferPoolMb}M",
        ];
    }

    /** @throws \RuntimeException */
    private function start(): void
    {
        $paths = $this->paths();
        $binary = (new MysqlLocator($this->system))->find($paths);
        if (!$this->system->ensureDir($paths->root)) {
            throw new \RuntimeException("Cannot create {$paths->root}");
        }
        if (!$this->system->isDir($paths->data)) {
            $this->initialize($binary, $paths);
        }
        // A server killed hard (wsl --shutdown, a power cut) leaves its socket lock, holding a pid
        // that a fresh boot soon hands to something else: mysqld then refuses to start
        if ($this->system->run(['pgrep', '-f', '--', "--datadir={$paths->data}"]) === null) {
            $this->system->deleteFile($paths->socket());
            $this->system->deleteFile("{$paths->socket()}.lock");
            $this->system->deleteFile($paths->pidFile());
        }
        $this->system->run(self::background($paths->log(), $binary->wrap([$binary->mysqld, ...$this->flags($paths)])));
        $this->waitUntilItAnswers($binary, $paths);
        $this->setRootPassword($binary, $paths);
        if (!$this->probe->ping()) {
            throw new \RuntimeException('mysqld runs, but ' . self::HOST . ':' . self::PORT . " does not answer as root/root; see {$paths->log()}");
        }
        $this->up = true;
        $version = $this->version() ?? 'unknown version';
        $this->note('mysql_started', "MySQL {$version} started on " . self::HOST . ':' . self::PORT . ", data in {$paths->data}, buffer pool {$this->bufferPoolMb} MB");
    }

    /** @throws \RuntimeException */
    private function initialize(MysqlBinary $binary, MysqlPaths $paths): void
    {
        $this->log->info('mysql_init', "Initializing MySQL's data directory {$paths->data}");
        $ok = $this->system->run(self::foreground($paths->initLog(), $binary->wrap(
            [$binary->mysqld, '--no-defaults', '--initialize-insecure', "--datadir={$paths->data}"],
        )));
        if ($ok === null) {
            // Leave nothing half made: the next start would take it for a data directory
            $this->system->run(['rm', '-rf', '--', $paths->data]);
            throw new \RuntimeException("mysqld --initialize-insecure failed; see {$paths->initLog()}");
        }
    }

    /** @throws \RuntimeException */
    private function waitUntilItAnswers(MysqlBinary $binary, MysqlPaths $paths): void
    {
        for ($i = 0; $i < self::START_WAIT_S; $i++) {
            if ($this->clientRuns($binary, $paths, withPassword: false) || $this->clientRuns($binary, $paths, withPassword: true)) {
                return;
            }
            $this->runtime->sleep(1.0);
        }
        throw new \RuntimeException("mysqld did not come up in " . self::START_WAIT_S . " s; see {$paths->log()}");
    }

    /** Root without a password: a fresh data dir, or one whose first start was cut short before this ran. */
    private function setRootPassword(MysqlBinary $binary, MysqlPaths $paths): void
    {
        if (!$this->clientRuns($binary, $paths, withPassword: false)) {
            return;
        }
        $sql = "ALTER USER 'root'@'localhost' IDENTIFIED BY 'root'; CREATE USER IF NOT EXISTS 'root'@'%' IDENTIFIED BY 'root'; GRANT ALL ON *.* TO 'root'@'%' WITH GRANT OPTION;";
        if ($this->system->run($binary->wrap([$binary->client, '-uroot', '-S', $paths->socket(), '-e', $sql])) === null) {
            throw new \RuntimeException("Could not set MySQL's root password; see {$paths->log()}");
        }
    }

    private function clientRuns(MysqlBinary $binary, MysqlPaths $paths, bool $withPassword): bool
    {
        $command = [$binary->client, '-uroot', ...($withPassword ? ['-proot'] : []), '-S', $paths->socket(), '-e', 'SELECT 1'];

        return $this->system->run($binary->wrap($command)) !== null;
    }

    /**
     * `command` with stdout and stderr in `$log`, run to its end; its exit code is the result's.
     *
     * @param list<string> $command
     * @return list<string>
     */
    private static function foreground(string $log, array $command): array
    {
        return ['sh', '-c', 'log="$1"; shift; exec "$@" >"$log" 2>&1', 'sh', $log, ...$command];
    }

    /**
     * `command` left running after this process, as `nohup … &` did in start-db.sh: the server
     * must outlive an agent that restarts.
     *
     * @param list<string> $command
     * @return list<string>
     */
    private static function background(string $log, array $command): array
    {
        return ['sh', '-c', 'log="$1"; shift; nohup "$@" >"$log" 2>&1 </dev/null &', 'sh', $log, ...$command];
    }

    /** An info line in the log that also rides to the dashboard with the next heartbeat. */
    private function note(string $kind, string $text): void
    {
        $this->log->info($kind, $text);
        $this->events->add(new Event(Time::format($this->clock->now()), EventLevel::Info, $kind, $text));
    }
}
