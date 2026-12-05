<?php

declare(strict_types=1);

namespace Botfarm\Common;

/** A clock for tests: it stands still until moved. */
final class FrozenClock implements Clock
{
    private \DateTimeImmutable $now;

    public function __construct(string $at = '2026-01-01T00:00:00Z')
    {
        $this->now = Time::parse($at);
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }

    public function set(string $at): void
    {
        $this->now = Time::parse($at);
    }

    /** Negative seconds move it back. */
    public function advance(int $seconds): void
    {
        $this->now = $this->now->modify(sprintf('%+d seconds', $seconds));
    }
}
