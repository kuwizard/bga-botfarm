<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Server\Failures\GitHistory;
use Botfarm\Tests\Server\Bundles\TempDirTestCase;

final class GitHistoryTest extends TempDirTestCase
{
    public function testWhetherACommitHasTheFix(): void
    {
        $repo = $this->repo();
        $before = $this->git($repo, 'rev-parse', 'HEAD');
        $this->git($repo, '-c', 'user.name=T', '-c', 'user.email=t@example.test', 'commit', '-q', '--allow-empty', '-m', 'the fix');
        $fix = $this->git($repo, 'rev-parse', 'HEAD');
        $this->git($repo, '-c', 'user.name=T', '-c', 'user.email=t@example.test', 'commit', '-q', '--allow-empty', '-m', 'later');
        $later = $this->git($repo, 'rev-parse', 'HEAD');
        $history = new GitHistory();

        self::assertTrue($history->contains($repo, $later, $fix));
        self::assertTrue($history->contains($repo, $fix, $fix));
        self::assertTrue($history->contains($repo, $later, substr($fix, 0, 10)), 'an imported code has 10 digits');
        self::assertFalse($history->contains($repo, $before, $fix));
        self::assertNull($history->contains($repo, str_repeat('0', 40), $fix), 'a commit that is gone is not a "no"');
        self::assertNull($history->contains("{$this->dir}/missing", $later, $fix));
        self::assertNull($history->contains($repo, $later, '--all'), 'never an option');

        self::assertSame($fix, $history->resolve($repo, substr($fix, 0, 10)));
        self::assertSame($later, $history->resolve($repo, 'main'));
        foreach (['nope', '--all', '^main', "{$fix}..main", 'main:README.md', ''] as $notACommit) {
            self::assertNull($history->resolve($repo, $notACommit), $notACommit);
        }
        self::assertNull($history->resolve("{$this->dir}/missing", 'main'));

        $this->git($this->dir, 'init', '-q');
        rename($repo, "{$repo}-moved");
        self::assertTrue($history->contains($repo, $later, $fix), 'answered once, remembered');
    }
}
