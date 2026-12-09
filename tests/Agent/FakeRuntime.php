<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Runtime\Runtime;
use Botfarm\Common\FrozenClock;

/** Time passes only when the loop sleeps; the "signal" arrives after the set number of sleeps. */
final class FakeRuntime implements Runtime
{
    /** @var list<float> */
    public array $sleeps = [];
    public ?\Closure $stop = null;
    private int $slept = 0;
    public int $pid = 4242;
    /** Sleeps before the stop signal; null never stops */
    public ?int $stopAfter = null;
    /** @var (\Closure(int): void)|null called with the sleep number, before the clock moves */
    public ?\Closure $onSleep = null;

    public function __construct(private readonly FrozenClock $clock)
    {
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $n = count($this->sleeps);
        if ($this->onSleep !== null) {
            ($this->onSleep)($n);
        }
        // 250 ms ticks move a whole-second clock by one second every fourth sleep
        $this->slept += (int) round($seconds * 1000);
        while ($this->slept >= 1000) {
            $this->slept -= 1000;
            $this->clock->advance(1);
        }
        if ($this->stopAfter !== null && $n >= $this->stopAfter && $this->stop !== null) {
            ($this->stop)();
        }
    }

    public function onStop(\Closure $handler): void
    {
        $this->stop = $handler;
    }

    public function pid(): int
    {
        return $this->pid;
    }
}
