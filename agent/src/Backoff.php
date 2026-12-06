<?php

declare(strict_types=1);

namespace Botfarm\Agent;

/** 1 s, 2 s, 4 s … up to 30 s between tries while the server can't be reached (PLAN.md §7.2). */
final class Backoff
{
    public const int FIRST_S = 1;
    public const int MAX_S = 30;

    private int $next = self::FIRST_S;

    /** The wait before the next try; each call doubles the one after. */
    public function next(): int
    {
        $wait = $this->next;
        $this->next = min(self::MAX_S, $this->next * 2);

        return $wait;
    }

    public function reset(): void
    {
        $this->next = self::FIRST_S;
    }
}
