<?php

declare(strict_types=1);

namespace Botfarm\Agent\System;

/**
 * Everything the agent's probes ask of the computer it runs on: files, commands, the environment.
 * {@see LocalSystem} is the real one and stays thin; the tests fake this interface with captured
 * `/proc` and `vm_stat` text, so the parsers and the rules around them run anywhere.
 */
interface System
{
    /** `linux` or `darwin` (PHP_OS_FAMILY lowercased: `windows` and others are not supported). */
    public function family(): string;

    /** `x86_64`, `arm64`. */
    public function arch(): string;

    public function hostname(): string;

    public function env(string $name): ?string;

    /** A file's text, or null when it can't be read. */
    public function readFile(string $path): ?string;

    /**
     * Runs a command to its end: its stdout, or null when it failed (not found, exit code not 0).
     *
     * @param list<string> $command
     */
    public function run(array $command): ?string;

    /** @param list<string> $command */
    public function start(array $command): Capture;

    public function alive(int $pid): bool;

    /** Sends a signal (SIGTERM, SIGKILL); false when the process isn't there or isn't ours. */
    public function kill(int $pid, int $signal): bool;

    public function isDir(string $path): bool;

    public function isExecutable(string $path): bool;

    /** Creates the directory and its parents, mode 0700; true when it exists afterwards. */
    public function ensureDir(string $path): bool;

    /** Removes a file; true when it is gone afterwards (also when it was never there). */
    public function deleteFile(string $path): bool;
}
