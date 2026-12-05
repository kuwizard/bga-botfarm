<?php

declare(strict_types=1);

namespace Botfarm\Server\Notify;

/** No alerts: the ticker's Notify until F5 builds the real one. */
final class NullNotify implements Notify
{
    public function afterTick(\DateTimeImmutable $now): void
    {
    }
}
