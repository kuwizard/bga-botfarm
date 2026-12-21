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
        $process = @proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes, null, self::environment());
        if ($process === false) {
            $this->done = true;

            return;
        }
        $this->process = $process;
        $this->stdout = $pipes[1];
        stream_set_blocking($this->stdout, false);
    }

    /**
     * The agent's own, with numbers printed as `0.1`: macOS's ps and sysctl write `0,1` in a Russian or
     * German locale. LC_ALL would win over LC_NUMERIC, so its value moves to LC_CTYPE, which keeps
     * file names UTF-8 for tar.
     *
     * @return array<string, string>
     */
    private static function environment(): array
    {
        $env = getenv();
        $all = $env['LC_ALL'] ?? '';
        if ($all !== '') {
            $env['LC_CTYPE'] = $all;
        }
        unset($env['LC_ALL']);
        $env['LC_NUMERIC'] = 'C';

        return $env;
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
