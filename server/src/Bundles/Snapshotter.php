<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

use Botfarm\Common\CodeId;

/**
 * Takes a snapshot of a game repo's working tree without touching the repo (C2).
 *
 * Ported from `BotRemote::snapshot()` in the game repos: a copy of the real index, `add -A` on the
 * copy (new files in, ignored files out), `write-tree`. The real index is never written, so Pavel's
 * staged and unstaged state stays as it is. Unlike BotRemote, no commit is made from the tree:
 * `git archive` takes a tree, and a commit per run would leave a dangling object in the game's repo
 * each time.
 */
final class Snapshotter
{
    /**
     * @param list<string> $only take changes under these paths only; the rest of the tree is HEAD's, so
     *        a change elsewhere (staged, unstaged or untracked) doesn't change the code id
     * @throws BundleException when the path isn't a git repo with a commit
     */
    public function take(string $repoPath, array $only = []): Snapshot
    {
        $commit = Command::run(['git', 'rev-parse', '--verify', 'HEAD^{commit}'], $repoPath);
        $headTree = Command::run(['git', 'rev-parse', 'HEAD^{tree}'], $repoPath);
        $time = (int) Command::run(['git', 'log', '-1', '--format=%ct', 'HEAD'], $repoPath);

        $index = $this->temporaryIndex($repoPath);
        try {
            $env = ['GIT_INDEX_FILE' => $index];
            if ($only !== []) {
                // The copied index may hold staged changes to other paths
                Command::run(['git', 'read-tree', 'HEAD'], $repoPath, $env);
            }
            Command::run(['git', 'add', '-A', '--', ...$only], $repoPath, $env);
            $tree = Command::run(['git', 'write-tree'], $repoPath, $env);
        } finally {
            @unlink($index);
        }

        return new Snapshot(
            $commit,
            $tree,
            CodeId::of($commit, $tree === $headTree ? null : $tree),
            new \DateTimeImmutable("@{$time}"),
        );
    }

    /** A copy of the repo's index, or a path where git makes one when the repo has none yet. */
    private function temporaryIndex(string $repoPath): string
    {
        $path = tempnam(sys_get_temp_dir(), 'botfarm-index');
        if ($path === false) {
            throw new BundleException('Cannot make a temporary file for the snapshot');
        }
        $real = Command::run(['git', 'rev-parse', '--git-path', 'index'], $repoPath);
        $real = str_starts_with($real, '/') ? $real : "{$repoPath}/{$real}";
        // An empty file is a corrupt index to git, so without a real one the path must not exist
        if (!is_file($real)) {
            unlink($path);
        } elseif (!copy($real, $path)) {
            throw new BundleException("Cannot copy the index {$real}");
        }

        return $path;
    }
}
