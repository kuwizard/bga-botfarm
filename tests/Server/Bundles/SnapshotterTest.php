<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Bundles;

use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Bundles\Snapshotter;

final class SnapshotterTest extends TempDirTestCase
{
    public function testCleanRepoIsItsCommit(): void
    {
        $repo = $this->repo();
        $head = $this->git($repo, 'rev-parse', 'HEAD');

        $snapshot = (new Snapshotter())->take($repo);

        self::assertSame($head, $snapshot->commit);
        self::assertSame($this->git($repo, 'rev-parse', 'HEAD^{tree}'), $snapshot->tree);
        self::assertSame(substr($head, 0, 10), $snapshot->code->toString());
        self::assertSame((int) $this->git($repo, 'log', '-1', '--format=%ct'), $snapshot->commitTime->getTimestamp());
    }

    public function testUntrackedFileChangesTheCode(): void
    {
        $repo = $this->repo(['.gitignore' => "ignored.log\n", 'a.php' => "<?php\n"]);
        $clean = (new Snapshotter())->take($repo);

        $this->write($repo, ['new.php' => "<?php // new\n"]);
        $withNew = (new Snapshotter())->take($repo);

        self::assertNotSame($clean->code->toString(), $withNew->code->toString());
        self::assertMatchesRegularExpression('/^[0-9a-f]{10}\+[0-9a-f]{8}$/', $withNew->code->toString());
        self::assertTrue(str_starts_with($withNew->tree, (string) $withNew->code->tree));
        self::assertSame($clean->commit, $withNew->commit);

        // The same tree is the same code; an ignored file isn't part of it; a changed file is
        self::assertSame($withNew->code->toString(), (new Snapshotter())->take($repo)->code->toString());
        $this->write($repo, ['ignored.log' => 'noise']);
        self::assertSame($withNew->code->toString(), (new Snapshotter())->take($repo)->code->toString());
        $this->write($repo, ['a.php' => "<?php // edited\n"]);
        self::assertNotSame($withNew->code->toString(), (new Snapshotter())->take($repo)->code->toString());
    }

    public function testTheRealIndexIsLeftAlone(): void
    {
        $repo = $this->repo(['a.php' => "1\n", 'b.php' => "2\n"]);
        $this->write($repo, ['a.php' => "staged\n", 'b.php' => "unstaged\n", 'c.php' => "untracked\n"]);
        $this->git($repo, 'add', 'a.php');
        $index = (string) file_get_contents("{$repo}/.git/index");
        $status = $this->git($repo, 'status', '--porcelain');

        (new Snapshotter())->take($repo);

        self::assertSame($index, file_get_contents("{$repo}/.git/index"));
        self::assertSame($status, $this->git($repo, 'status', '--porcelain'));
        self::assertSame([], $this->glob(sys_get_temp_dir() . '/botfarm-index*'), 'the temporary index is removed');
    }

    public function testOnlyTheGivenPathsCount(): void
    {
        $repo = $this->repo(['src/a.php' => "1\n", 'src/gone.php' => "2\n", 'doc/b.md' => "3\n"]);
        $clean = (new Snapshotter())->take($repo);
        $this->write($repo, ['doc/b.md' => "staged\n", 'stray.log' => 'noise']);
        $this->git($repo, 'add', 'doc/b.md');
        $index = (string) file_get_contents("{$repo}/.git/index");

        self::assertEquals($clean, (new Snapshotter())->take($repo, ['src']), 'changes elsewhere, staged or not');

        $this->write($repo, ['src/a.php' => "edited\n", 'src/new.php' => "new\n"]);
        unlink("{$repo}/src/gone.php");
        $changed = (new Snapshotter())->take($repo, ['src']);
        self::assertStringStartsWith($clean->code->toString() . '+', $changed->code->toString());
        self::assertSame("src/a.php\nsrc/new.php", $this->git($repo, 'ls-tree', '-r', '--name-only', $changed->tree, 'src'));
        self::assertSame('3', $this->git($repo, 'show', "{$changed->tree}:doc/b.md"), "the rest is HEAD's");
        self::assertSame($index, file_get_contents("{$repo}/.git/index"));
    }

    public function testRepoWithoutAnIndexFile(): void
    {
        $repo = $this->repo();
        unlink("{$repo}/.git/index");
        $this->write($repo, ['x.txt' => 'x']);

        $snapshot = (new Snapshotter())->take($repo);

        // `add -A` on an empty index takes the whole working tree; the tree differs from HEAD's by x.txt
        self::assertMatchesRegularExpression('/\+[0-9a-f]{8}$/', $snapshot->code->toString());
        self::assertSame("README.md\nx.txt", $this->git($repo, 'ls-tree', '-r', '--name-only', $snapshot->tree));
    }

    public function testNotARepoAndNoCommit(): void
    {
        mkdir("{$this->dir}/plain");
        try {
            (new Snapshotter())->take("{$this->dir}/plain");
            self::fail('expected a BundleException');
        } catch (BundleException $e) {
            self::assertStringContainsString('failed', $e->getMessage());
        }

        mkdir("{$this->dir}/empty");
        Command::run(['git', 'init', '-q', '-b', 'main'], "{$this->dir}/empty");
        $this->expectException(BundleException::class);
        (new Snapshotter())->take("{$this->dir}/empty");
    }

    public function testCommandFailureMessageHasStderr(): void
    {
        $this->expectException(BundleException::class);
        $this->expectExceptionMessage('exit');
        Command::run(['git', 'rev-parse', '--verify', 'nope'], $this->dir);
    }

    public function testCommandThatDoesNotExist(): void
    {
        $this->expectException(BundleException::class);
        Command::run(['/nonexistent/botfarm-binary']);
    }
}
