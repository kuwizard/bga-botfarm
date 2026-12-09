<?php

declare(strict_types=1);

namespace Botfarm\Agent\System;

/** A background command with its stdout read without blocking. */
final class ProcessCapture implements Capture
{
    /** @var resource|null */
    private $process;
    /** @var resource|null */
    private $stdout;
    private string $buffer = '';
    private ?int $exit = null;
    private bool $done = false;
    private readonly int $startedAt;

    /** @param list<string> $command */
    public function __construct(array $command)
    {
        $this->startedAt = hrtime(true);
        $pipes = [];
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if ($process === false) {
            $this->done = true;

            return;
        }
        $this->process = $process;
        $this->stdout = $pipes[1];
        stream_set_blocking($this->stdout, false);
    }

    public function finished(): bool
    {
        if ($this->done || $this->process === null || $this->stdout === null) {
            return true;
        }
        $chunk = fread($this->stdout, 65536);
        $this->buffer .= $chunk === false ? '' : $chunk;
        $status = proc_get_status($this->process);
        if ($status['running']) {
            return false;
        }
        // The pipe may still hold what the command wrote last
        $this->buffer .= (string) stream_get_contents($this->stdout);
        $this->exit = $status['exitcode'];
        fclose($this->stdout);
        proc_close($this->process);
        $this->done = true;

        return true;
    }

    public function output(): ?string
    {
        return $this->done && $this->exit === 0 ? $this->buffer : null;
    }

    /** Stop a diagnostic command that stalls under system pressure. */
    public function terminate(): void
    {
        if ($this->done || $this->process === null) {
            return;
        }
        @proc_terminate($this->process, SIGKILL);
        $this->finished();
    }

    public function elapsedS(): float
    {
        return (hrtime(true) - $this->startedAt) / 1_000_000_000;
    }
}
