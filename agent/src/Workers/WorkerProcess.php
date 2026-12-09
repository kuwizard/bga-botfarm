<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workers;

/**
 * One worker: a process in the workspace, its output in a log file. Nothing here blocks. The argv is
 * run as it is, without a shell, so a signal reaches PHP itself.
 */
final class WorkerProcess
{
    private ?string $ended = null;

    /** @param resource $process */
    private function __construct(private $process, public readonly int $pid)
    {
    }

    /**
     * @param non-empty-list<string> $command a leading `php` is the PHP the agent runs on: that is the
     *        one the requirements were checked against, and a service's PATH may have none
     * @param array<string, string> $env added to the agent's own
     * @throws \RuntimeException when the process can't be started
     */
    public static function start(array $command, string $cwd, array $env, string $log): self
    {
        if ($command[0] === 'php') {
            $command[0] = PHP_BINARY;
        }
        $pipes = [];
        // Appended to, so the agent can cut the file down while the worker writes
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $cwd, [...getenv(), ...$env]);
        if ($process === false) {
            throw new \RuntimeException("Cannot start {$command[0]} in {$cwd}: " . (error_get_last()['message'] ?? 'unknown reason'));
        }

        return new self($process, proc_get_status($process)['pid']);
    }

    public function running(): bool
    {
        if ($this->ended !== null) {
            return false;
        }
        $status = proc_get_status($this->process);
        if ($status['running']) {
            return true;
        }
        $this->ended = $status['signaled'] ? "signal {$status['termsig']}" : "exit code {$status['exitcode']}";
        proc_close($this->process);

        return false;
    }

    /** `exit code 255`, `signal 9`; null while it runs. */
    public function ended(): ?string
    {
        return $this->ended;
    }

    public function signal(int $signal): void
    {
        if ($this->ended === null) {
            proc_terminate($this->process, $signal);
        }
    }
}
