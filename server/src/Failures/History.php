<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

/** What {@see Clusterer} asks a game repo's history. */
interface History
{
    /** Whether `$commit` has `$fix` in its history (or is it); null when it can't be told. */
    public function contains(string $repoPath, string $commit, string $fix): ?bool;

    /** The full hash of a commit, given as git takes it (a short hash, a branch, `HEAD`); null when the repo has no such commit. */
    public function resolve(string $repoPath, string $commit): ?string;
}
