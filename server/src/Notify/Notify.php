<?php

declare(strict_types=1);

namespace Botfarm\Server\Notify;

/**
 * The ticker calls it once per tick, after it has written that tick's events (`client_lost`,
 * `client_back`, …). {@see Alerts} is the real one.
 */
interface Notify
{
    public function afterTick(\DateTimeImmutable $now): void;
}
