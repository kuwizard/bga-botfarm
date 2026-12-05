<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A heartbeat event's level (§4.3). */
enum EventLevel: string
{
    case Info = 'info';
    case Warn = 'warn';
    case Error = 'error';
}
