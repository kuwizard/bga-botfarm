<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** Why a job has no game result (§4.3, §4.4): a memory error does not count as an attempt. */
enum ErrorKind: string
{
    case Crash = 'crash';
    case Timeout = 'timeout';
    case Memory = 'memory';
    case Setup = 'setup';
}
