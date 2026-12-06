<?php

declare(strict_types=1);

namespace Botfarm\Agent\Runtime;

/** The real process. */
final class SystemRuntime implements Runtime
{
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

    public function pid(): int
    {
        return (int) getmypid();
    }
}
