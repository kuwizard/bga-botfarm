<?php

declare(strict_types=1);

namespace Botfarm\Common;

/** `info`, `warn` and `error` are also the levels of a heartbeat event (PROTOCOL.md §4.3). */
enum LogLevel: string
{
    case Debug = 'debug';
    case Info = 'info';
    case Warn = 'warn';
    case Error = 'error';

    public function rank(): int
    {
        return match ($this) {
            self::Debug => 0,
            self::Info => 1,
            self::Warn => 2,
            self::Error => 3,
        };
    }

    public function atLeast(self $other): bool
    {
        return $this->rank() >= $other->rank();
    }
}
