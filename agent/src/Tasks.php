<?php

declare(strict_types=1);

namespace Botfarm\Agent;

/**
 * The agent's slow calls (heartbeat, lease with its downloads, results), each in a Fiber of its own,
 * so none of them stops the loop (PLAN.md §7.2: everything is non-blocking). The code inside reads as
 * ordinary blocking code: {@see Http\CurlHttp} and the extraction of a bundle yield while they wait,
 * and {@see resume()}, called every tick, carries them on. One task per name at a time.
 */
final class Tasks
{
    /** @var array<string, \Fiber<mixed, mixed, mixed, mixed>> */
    private array $fibers = [];

    /** Runs `$task` until it first yields (or ends). False when one of this name is still running. */
    public function start(string $name, \Closure $task): bool
    {
        if (isset($this->fibers[$name])) {
            return false;
        }
        $fiber = new \Fiber($task);
        $this->fibers[$name] = $fiber;
        $fiber->start();
        $this->drop($name, $fiber);

        return true;
    }

    public function resume(): void
    {
        foreach ($this->fibers as $name => $fiber) {
            if ($fiber->isSuspended()) {
                $fiber->resume();
            }
            $this->drop($name, $fiber);
        }
    }

    public function running(string $name): bool
    {
        return isset($this->fibers[$name]);
    }

    public function any(): bool
    {
        return $this->fibers !== [];
    }

    /** @param \Fiber<mixed, mixed, mixed, mixed> $fiber */
    private function drop(string $name, \Fiber $fiber): void
    {
        if ($fiber->isTerminated()) {
            unset($this->fibers[$name]);
        }
    }
}
