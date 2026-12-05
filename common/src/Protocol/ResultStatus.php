<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A job result's status as the agent reports it (§4.3). */
enum ResultStatus: string
{
    case Pass = 'pass';
    case Fail = 'fail';
    case Error = 'error';
    case Cancelled = 'cancelled';
}
