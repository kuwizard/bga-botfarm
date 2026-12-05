<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/** A job's state in its lifecycle (PLAN.md §4.4). */
enum JobState: string
{
    case Pending = 'pending';
    case Leased = 'leased';
    /** A pass or fail result arrived. */
    case Done = 'done';
    /** Three crashes, timeouts or setup errors. */
    case Error = 'error';
    case Cancelled = 'cancelled';
}
