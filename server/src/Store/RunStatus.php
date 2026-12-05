<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/** A run's status (PLAN.md §4.4). */
enum RunStatus: string
{
    /** No job leased yet. */
    case Queued = 'queued';
    case Running = 'running';
    /** No new leases; running games finish. */
    case Paused = 'paused';
    /** Cancel sent to the holders. */
    case Stopping = 'stopping';
    /** No job pending or leased. */
    case Done = 'done';
    case Stopped = 'stopped';
}
