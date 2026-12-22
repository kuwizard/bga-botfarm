<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

/** What {@see Clusterer} asks a game repo's history. */
interface History
{
    /** Whether `$commit` has `$fix` in its history (or is it); null when it can't be told. */
    public function contains(string $repoPath, string $commit, string $fix): ?bool;
}
