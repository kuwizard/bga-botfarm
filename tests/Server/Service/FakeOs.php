<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Service;

use Botfarm\Common\FrozenClock;
use Botfarm\Server\Service\Os;

/** An {@see Os} that starts nothing: it hands out pids, records calls, and moves a FrozenClock on sleep. */
final class FakeOs implements Os
{
    /** @var list<list<string>> */
    public array $ran = [];
    /** @var list<array{command: list<string>, cwd: string, log: string, env: array<string, string>}> */
    public array $spawned = [];
    /** @var list<array{command: list<string>, cwd: string, log: string, env: array<string, string>}> */
    public array $children = [];
    /** @var list<array{int, int, bool}> pid, signal, to the group */
    public array $signals = [];
    /** @var array<int, true> */
    public array $alive = [];
    /** @var array<int, true> children still running */
    public array $running = [];
    /** @var array<int, true> processes that ignore SIGTERM */
    public array $stubborn = [];
    /** @var array<string, string> program → path */
    public array $programs = [];
    /** @var list<string> */
    public array $probed = [];
    public ?int $http = 200;
    public float $slept = 0.0;
    /** Calls the stop handler on this sleep (1-based), as a SIGTERM would. */
    public ?int $stopOnSleep = null;
    /** @var ?\Closure(int): void called on each sleep with its number */
    public ?\Closure $onSleep = null;
    /** @var \Closure(list<string>): array{int, string} */
    public \Closure $runner;
    private int $nextPid = 1000;
    private int $sleeps = 0;
    private float $fraction = 0.0;
    private ?\Closure $stopHandler = null;

    public function __construct(private readonly FrozenClock $clock)
    {
        $this->runner = static fn(array $command): array => [0, ''];
    }

    public function run(array $command): array
    {
        $this->ran[] = $command;

        return ($this->runner)($command);
    }

    public function spawn(array $command, string $cwd, string $log, array $env): int
    {
        $this->spawned[] = ['command' => $command, 'cwd' => $cwd, 'log' => $log, 'env' => $env];
        $pid = $this->nextPid++;
        $this->alive[$pid] = true;

        return $pid;
    }

    public function startChild(array $command, string $cwd, string $log, array $env): int
    {
        $this->children[] = ['command' => $command, 'cwd' => $cwd, 'log' => $log, 'env' => $env];
        $pid = $this->nextPid++;
        $this->alive[$pid] = true;
        $this->running[$pid] = true;

        return $pid;
    }

    public function childRunning(int $pid): bool
    {
        return isset($this->running[$pid]);
    }

    public function alive(int $pid): bool
    {
        return isset($this->alive[$pid]);
    }

    public function signal(int $pid, int $signal): void
    {
        $this->signals[] = [$pid, $signal, false];
        $this->deliver($pid, $signal);
    }

    public function signalGroup(int $pgid, int $signal): void
    {
        $this->signals[] = [$pgid, $signal, true];
        $this->deliver($pgid, $signal);
    }

    private function deliver(int $pid, int $signal): void
    {
        if ($signal === SIGKILL || ($signal === SIGTERM && !isset($this->stubborn[$pid]))) {
            unset($this->alive[$pid], $this->running[$pid]);
        }
    }

    /** The process ended by itself. */
    public function exit(int $pid): void
    {
        unset($this->alive[$pid], $this->running[$pid]);
    }

    public function find(string $program, array $extraDirs = []): ?string
    {
        return $this->programs[$program] ?? null;
    }

    public function httpStatus(string $url, float $timeoutS): ?int
    {
        $this->probed[] = $url;

        return $this->http;
    }

    public function pid(): int
    {
        return 4242;
    }

    public function uid(): int
    {
        return 501;
    }

    public function sleep(float $seconds): void
    {
        $this->slept += $seconds;
        $this->fraction += $seconds;
        $whole = (int) floor($this->fraction);
        if ($whole > 0) {
            $this->clock->advance($whole);
            $this->fraction -= $whole;
        }
        $this->sleeps++;
        if ($this->onSleep !== null) {
            ($this->onSleep)($this->sleeps);
        }
        if ($this->sleeps === $this->stopOnSleep) {
            $this->stop();
        }
    }

    public function onStop(\Closure $handler): void
    {
        $this->stopHandler = $handler;
    }

    /** As SIGTERM: calls the handler registered with onStop. */
    public function stop(): void
    {
        if ($this->stopHandler !== null) {
            ($this->stopHandler)();
        }
    }

    /** @return list<array{int, int, bool}> */
    public function signalsTo(int $pid): array
    {
        return array_values(array_filter($this->signals, static fn(array $s): bool => $s[0] === $pid));
    }
}
