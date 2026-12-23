<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/** What a cluster can be linked to (`clusters.links`, §4.7). */
enum LinkKind: string
{
    /** A commit of the game's repo, its full hash. */
    case Commit = 'commit';
    /** A bug report on BGA, its number. */
    case Bug = 'bug';
    /** Another cluster, its id. */
    case Cluster = 'cluster';
}
