<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

/** The real {@see Os}. Kept thin: the decisions are in the classes that use it. */
final class SystemOs implements Os
{
    /**
     * Runs as `php -r <this> -- <program> <args…>`: a new session, then the program in place of
     * this php, keeping the pid. `php -S` forks its workers (PHP_CLI_SERVER_WORKERS) into its own
     * process group, and a SIGTERM to the master alone leaves them serving as orphans (checked
     * by hand on 2026-12-05): with a group of its own, one signal to the group stops them all.
     */
    private const string NEW_SESSION = 'posix_setsid(); pcntl_exec($argv[1], array_slice($argv, 2), getenv());';

    /** @var array<int, resource> children of {@see startChild()} by pid */
    private array $children = [];

    public function run(array $command): array
    {
        // Commands with short output only (launchctl, tailscale): reading one pipe after the other is
        // safe. @: a missing program is a warning as well as false; the exit code 127 says it
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if ($process === false) {
            return [127, 'Cannot start ' . $command[0]];
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    public function spawn(array $command, string $cwd, string $log, array $env): int
    {
        // sh starts it in the background and exits, so it is nobody's child: init reaps it
        $script = '"$@" >> "$0" 2>&1 < /dev/null & echo $!';
        // @: a missing directory is a warning as well as false; the exception says it
        $process = @proc_open(
            ['/bin/sh', '-c', $script, $log, PHP_BINARY, '-r', self::NEW_SESSION, '--', ...$command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env,
        );
        if ($process === false) {
            throw new \RuntimeException('Cannot start ' . implode(' ', $command) . " in {$cwd}");
        }
        $pid = trim((string) stream_get_contents($pipes[1]));
        $error = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        if (preg_match('/^\d+$/D', $pid) !== 1) {
            throw new \RuntimeException('Cannot start ' . implode(' ', $command) . ": {$error}");
        }

        return (int) $pid;
    }

    public function startChild(array $command, string $cwd, string $log, array $env): int
    {
        $process = @proc_open(
            [PHP_BINARY, '-r', self::NEW_SESSION, '--', ...$command],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $cwd,
            $env,
        );
        if ($process === false) {
            throw new \RuntimeException('Cannot start ' . implode(' ', $command) . " in {$cwd}");
        }
        $pid = proc_get_status($process)['pid'];
        $this->children[$pid] = $process;

        return $pid;
    }

    public function childRunning(int $pid): bool
    {
        $process = $this->children[$pid] ?? null;
        if ($process === null) {
            return false;
        }
        if (proc_get_status($process)['running']) {
            return true;
        }
        proc_close($process);
        unset($this->children[$pid]);

        return false;
    }

    public function alive(int $pid): bool
    {
        return $pid > 0 && posix_kill($pid, 0);
    }

    public function signal(int $pid, int $signal): void
    {
        if ($pid > 0) {
            posix_kill($pid, $signal);
        }
    }

    public function signalGroup(int $pgid, int $signal): void
    {
        if ($pgid > 1) {
            posix_kill(-$pgid, $signal);
        }
    }

    public function find(string $program, array $extraDirs = []): ?string
    {
        $path = getenv('PATH');
        $dirs = [...($path === false || $path === '' ? [] : explode(PATH_SEPARATOR, $path)), ...$extraDirs];
        foreach ($dirs as $dir) {
            $file = rtrim($dir, '/') . "/{$program}";
            if ($dir !== '' && is_file($file) && is_executable($file)) {
                return $file;
            }
        }

        return null;
    }

    public function httpStatus(string $url, float $timeoutS): ?int
    {
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($timeoutS * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) ($timeoutS * 1000),
        ]);
        $ok = curl_exec($curl) !== false;
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);

        return $ok && $status > 0 ? $status : null;
    }

    public function pid(): int
    {
        return (int) getmypid();
    }

    public function uid(): int
    {
        return posix_getuid();
    }

    public function sleep(float $seconds): void
    {
        usleep((int) ($seconds * 1_000_000));
    }

    public function onStop(\Closure $handler): void
    {
        pcntl_async_signals(true);
        pcntl_signal(SIGTERM, static fn() => $handler());
        pcntl_signal(SIGINT, static fn() => $handler());
    }
}
