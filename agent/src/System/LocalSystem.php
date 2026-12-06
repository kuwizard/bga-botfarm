<?php

declare(strict_types=1);

namespace Botfarm\Agent\System;

/** The real computer. */
final class LocalSystem implements System
{
    public function family(): string
    {
        return strtolower(PHP_OS_FAMILY);
    }

    public function arch(): string
    {
        return php_uname('m');
    }

    public function hostname(): string
    {
        return (string) gethostname();
    }

    public function env(string $name): ?string
    {
        $value = getenv($name);

        return $value === false ? null : $value;
    }

    public function readFile(string $path): ?string
    {
        $text = @file_get_contents($path);

        return $text === false ? null : $text;
    }

    public function run(array $command): ?string
    {
        $capture = $this->start($command);
        while (!$capture->finished()) {
            usleep(10_000);
        }

        return $capture->output();
    }

    public function start(array $command): Capture
    {
        return new ProcessCapture($command);
    }

    public function alive(int $pid): bool
    {
        // EPERM (1) means the process exists and belongs to someone else
        return $pid > 0 && (posix_kill($pid, 0) || posix_get_last_error() === 1);
    }

    public function kill(int $pid, int $signal): bool
    {
        return $pid > 0 && posix_kill($pid, $signal);
    }

    public function isDir(string $path): bool
    {
        return is_dir($path);
    }

    public function isExecutable(string $path): bool
    {
        return is_file($path) && is_executable($path);
    }

    public function ensureDir(string $path): bool
    {
        return is_dir($path) || @mkdir($path, 0700, true) || is_dir($path);
    }

    public function deleteFile(string $path): bool
    {
        return !file_exists($path) || @unlink($path);
    }
}
