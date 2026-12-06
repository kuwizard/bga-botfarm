<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Bundles;

use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Bundles\Bundler;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Bundles\Packed;
use Botfarm\Server\Bundles\Snapshotter;

final class BundlerTest extends TempDirTestCase
{
    private Bundler $bundler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bundler = new Bundler(new BundleStore("{$this->dir}/bundles"));
    }

    public function testSrcHasUntrackedFilesAndNotIgnoredOnes(): void
    {
        $repo = $this->repo(['.gitignore' => "*.log\n", 'a.php' => "<?php\n", 'modules/b.php' => "<?php\n"]);
        $this->write($repo, ['new.php' => 'n', 'debug.log' => 'ignored', 'modules/c.php' => 'c']);
        $snapshot = (new Snapshotter())->take($repo);

        $packed = $this->bundler->src($repo, 'nemesis', $snapshot, []);

        self::assertSame("{$this->dir}/bundles/nemesis/{$snapshot->code}/src.tar.gz", $packed->path);
        self::assertSame(['.gitignore', 'a.php', 'modules/b.php', 'modules/c.php', 'new.php'], $this->listTar($packed->path));
        self::assertSame(hash_file('sha256', $packed->path), $packed->sha256);
        self::assertSame(filesize($packed->path), $packed->bytes);
    }

    public function testSrcTakesTheSnapshotNotTheWorkingTreeNow(): void
    {
        $repo = $this->repo(['a.php' => "1\n"]);
        $snapshot = (new Snapshotter())->take($repo);
        $this->write($repo, ['later.php' => 'after the snapshot']);

        $packed = $this->bundler->src($repo, 'nemesis', $snapshot, []);

        self::assertSame(['a.php'], $this->listTar($packed->path));
    }

    public function testExcludeIsHonouredAndLiteral(): void
    {
        $repo = $this->repo([
            'img/a.png' => 'x', 'doc/notes.md' => 'x', 'tools/bot-runs/runs.jsonl' => 'x',
            'tools/keep.php' => 'x', 'src/img/inner.png' => 'x', 'star*.txt' => 'x', 'starfish.txt' => 'x',
        ]);
        $snapshot = (new Snapshotter())->take($repo);

        $packed = $this->bundler->src($repo, 'nemesis', $snapshot, ['img/', 'doc/', 'tools/bot-runs/', 'star*.txt']);

        // `img/` is the top-level directory only; `star*.txt` is a file name, not a glob
        self::assertSame(['src/img/inner.png', 'starfish.txt', 'tools/keep.php'], $this->listTar($packed->path));
    }

    public function testTheSameTreeGivesTheSameBytes(): void
    {
        $repo = $this->repo(['a.php' => "1\n", 'b/c.php' => "2\n"]);
        $snapshot = (new Snapshotter())->take($repo);

        $first = $this->bundler->src($repo, 'nemesis', $snapshot, []);
        sleep(1);
        $second = $this->bundler->src($repo, 'nemesis', (new Snapshotter())->take($repo), []);

        self::assertSame($first->sha256, $second->sha256);
        self::assertSame([], $this->glob("{$this->dir}/bundles/nemesis/*/*.tmp*"), 'no temporary file is left');
    }

    public function testBadExcludeMakesNoFile(): void
    {
        $repo = $this->repo();
        $snapshot = (new Snapshotter())->take($repo);

        try {
            $this->bundler->src($repo, 'nemesis', $snapshot, ['../escape']);
            self::fail('expected a BundleException');
        } catch (BundleException) {
            self::assertFileDoesNotExist("{$this->dir}/bundles/nemesis/{$snapshot->code}/src.tar.gz");
            self::assertSame([], $this->glob("{$this->dir}/bundles/nemesis/*/*"));
        }
    }

    public function testVendorKeyFollowsTheLockAndTheKit(): void
    {
        $repo = $this->repoWithVendor();
        $key = $this->bundler->vendorKey($repo);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $key);
        self::assertSame($key, $this->bundler->vendorKey($repo));

        file_put_contents("{$this->dir}/kit/src/Kit.php", "<?php // changed\n");
        $kitChanged = $this->bundler->vendorKey($repo);
        self::assertNotSame($key, $kitChanged);

        file_put_contents("{$repo}/composer.lock", '{"packages": ["changed"]}');
        self::assertNotSame($kitChanged, $this->bundler->vendorKey($repo));
    }

    public function testVendorKeyWithoutAKitOrWithOldInstalledJson(): void
    {
        $repo = $this->repoWithVendor();
        $withKit = $this->bundler->vendorKey($repo);

        // Composer 1 wrote a plain list; a package that isn't the kit doesn't count
        file_put_contents("{$repo}/vendor/composer/installed.json", json_encode([['name' => 'phpunit/phpunit', 'version' => '12.0.0']]));
        $other = $this->bundler->vendorKey($repo);
        file_put_contents("{$repo}/vendor/composer/installed.json", json_encode([['name' => 'kuwizard/bga-bot-kit', 'version' => '1.0.0']]));
        $kitWithoutPath = $this->bundler->vendorKey($repo);
        unlink("{$repo}/vendor/composer/installed.json");
        $none = $this->bundler->vendorKey($repo);

        self::assertSame($other, $none, 'no kit is the same however installed.json says it');
        self::assertCount(3, array_unique([$withKit, $other, $kitWithoutPath]));
    }

    public function testVendorKeyNeedsALockFile(): void
    {
        $repo = $this->repo();

        $this->expectException(BundleException::class);
        $this->expectExceptionMessage('composer.lock');
        $this->bundler->vendorKey($repo);
    }

    public function testVendorFollowsSymlinksAndKeepsBinProxiesWorking(): void
    {
        $repo = $this->repoWithVendor();
        $key = $this->bundler->vendorKey($repo);

        $packed = $this->bundler->vendor($repo, $key);

        self::assertSame("{$this->dir}/bundles/vendor/{$key}.tar.gz", $packed->path);
        $names = $this->listTar($packed->path);
        self::assertContains('kuwizard/bga-bot-kit/src/Kit.php', $names, 'the kit symlink is followed');
        self::assertContains('bin/hello', $names);
        self::assertSame([], array_filter($names, static fn(string $n): bool => str_contains($n, '._')), 'no AppleDouble files');

        // Extracted somewhere else, the proxy still finds its autoloader and the kit
        $out = "{$this->dir}/extracted";
        mkdir("{$out}/vendor", 0700, true);
        Command::run(['tar', '-xzf', $packed->path, '-C', "{$out}/vendor"]);
        self::assertSame('kit says hi', Command::run(['php', 'vendor/bin/hello'], $out));
        self::assertFalse(is_link("{$out}/vendor/kuwizard/bga-bot-kit"));
    }

    public function testVendorNeedsAVendorDirectory(): void
    {
        $repo = $this->repo();

        $this->expectException(BundleException::class);
        $this->expectExceptionMessage('vendor/');
        $this->bundler->vendor($repo, str_repeat('a', 40));
    }

    public function testPackedOfAMissingFile(): void
    {
        $this->expectException(BundleException::class);
        @Packed::of("{$this->dir}/nothing.tar.gz");
    }
}
