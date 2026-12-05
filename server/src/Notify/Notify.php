<?php

declare(strict_types=1);

namespace Botfarm\Server\Notify;

/**
 * Alerts (F5, §8 "F5 · Alerts"): the ticker calls it once per tick, after it has written that
 * tick's events (`client_lost`, `client_back`, …). F5's implementation reads the new events and
 * sends macOS notifications, rate-limited per kind and client. Until then {@see NullNotify}.
 */
interface Notify
{
    public function afterTick(\DateTimeImmutable $now): void;
}
