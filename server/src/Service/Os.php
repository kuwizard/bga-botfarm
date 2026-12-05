<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

/**
 * Everything the server's service code asks of the operating system: processes, signals, the
 * HTTP probe, sleeping. {@see SystemOs} is the real one and stays thin; the tests fake this
 * interface, so the rules in {@see Serve}, {@see Ticker} and {@see ServerCli} are tested without
 * starting anything.
 */
interface Os
{
    /**
     * Runs a command to its end.
     *
     * @param list<string> $command
     * @return array{int, string} exit code, stdout and stderr together
     */
    public function run(array $command): array;

    /**
     * Starts a command that outlives this process: in a session of its own (no terminal, so no
     * SIGHUP when the terminal that ran `start` closes), output appended to `$log`.
     *
     * @param list<string> $command
     * @param array<string, string> $env the whole environment
     * @return int its pid, which is also its process group id
     */
    public function spawn(array $command, string $cwd, string $log, array $env): int;

    /**
     * Starts a child this process watches, in a process group of its own, so that
     * {@see signalGroup()} reaches every process it forks (`php -S`'s workers).
     *
     * @param list<string> $command
     * @param array<string, string> $env the whole environment
     * @return int its pid = its process group id
     */
    public function startChild(array $command, string $cwd, string $log, array $env): int;

    /** Whether a child from {@see startChild()} still runs; reaps it once it has exited. */
    public function childRunning(int $pid): bool;

    /** Whether any process with this pid exists. */
    public function alive(int $pid): bool;

    public function signal(int $pid, int $signal): void;

    /** Signals every process of the group; a group outlives its leader while members remain. */
    public function signalGroup(int $pgid, int $signal): void;

    /**
     * The executable's path: from PATH, then from `$extraDirs` (launchd's PATH is short).
     *
     * @param list<string> $extraDirs
     */
    public function find(string $program, array $extraDirs = []): ?string;

    /** A GET's status code, or null when nothing answered. */
    public function httpStatus(string $url, float $timeoutS): ?int;

    /** This process's pid. */
    public function pid(): int;

    public function uid(): int;

    public function sleep(float $seconds): void;

    /**
     * Calls `$handler` on SIGTERM (launchd, `stop`) and SIGINT (Ctrl-C), instead of dying, so
     * the process can stop what it started.
     *
     * @param \Closure(): void $handler
     */
    public function onStop(\Closure $handler): void;
}
