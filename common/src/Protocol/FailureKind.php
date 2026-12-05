<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** What kind of game failure (§4.6). */
enum FailureKind: string
{
    case Exception = 'exception';
    case Assertion = 'assertion';
    case Validate = 'validate';
    case Payload = 'payload';
    case Timeout = 'timeout';
    case Stuck = 'stuck';
}
