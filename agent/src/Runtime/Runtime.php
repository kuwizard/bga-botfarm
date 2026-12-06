<?php

declare(strict_types=1);

namespace Botfarm\Agent\Runtime;

/** What the agent's loop asks of its process: sleeping, stop signals, its pid. The tests fake it. */
interface Runtime
{
    public function sleep(float $seconds): void;

    /**
     * Calls `$handler` on SIGTERM (systemd, launchd) and SIGINT (Ctrl-C) instead of dying, so the
     * loop can run the goodbye sequence (PLAN.md §4.3).
     *
     * @param \Closure(): void $handler
     */
    public function onStop(\Closure $handler): void;

    public function pid(): int;
}
