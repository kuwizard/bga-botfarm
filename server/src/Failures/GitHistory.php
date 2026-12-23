<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\Command;

/**
 * {@see History} from `git`. Answers are kept: an import asks about the same few commits for hundreds
 * of failures.
 *
 * `rev-list <fix> ^<commit>` lists what the fix has and the commit doesn't, so it is empty exactly when
 * `merge-base --is-ancestor <fix> <commit>` says yes. Its exit code is 0 for both answers, so a commit
 * that isn't in the repo, or a missing repo, can't be taken for a "no".
 */
final class GitHistory implements History
{
    /** @var array<string, ?bool> */
    private array $known = [];

    public function contains(string $repoPath, string $commit, string $fix): ?bool
    {
        $key = "{$repoPath}\n{$commit}\n{$fix}";
        if (!array_key_exists($key, $this->known)) {
            try {
                $this->known[$key] = Command::run(['git', 'rev-list', '-n', '1', '--end-of-options', $fix, "^{$commit}"], $repoPath) === '';
            } catch (BundleException) {
                $this->known[$key] = null;
            }
        }

        return $this->known[$key];
    }

    public function resolve(string $repoPath, string $commit): ?string
    {
        // rev-parse would take a leading dash for an option
        if (str_starts_with($commit, '-')) {
            return null;
        }
        try {
            $sha = Command::run(['git', 'rev-parse', '--verify', '--quiet', "{$commit}^{commit}"], $repoPath);
        } catch (BundleException) {
            return null;
        }

        // `^HEAD` is valid too, and means everything but HEAD
        return preg_match('/^[0-9a-f]{40,64}$/D', $sha) === 1 ? $sha : null;
    }
}
