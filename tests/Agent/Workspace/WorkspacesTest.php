<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Workspace;

use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Agent\System\LocalSystem;
use Botfarm\Agent\Workspace\WorkspaceException;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\Bundle;
use Botfarm\Common\Protocol\BundleFile;
use Botfarm\Common\Protocol\ProjectCode;
use Botfarm\Tests\Agent\FakeHttp;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

/** Real files and a real `tar` in a temporary directory; only the server is a fake. */
final class WorkspacesTest extends TestCase
{
    private const string CODE = 'a1b2c3d4e5';
    private const string KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private string $dir;
    private string $root;
    private FakeHttp $http;
    private Workspaces $workspaces;
    /** @var list<array{level: string, kind: string, text: string}> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-ws-' . bin2hex(random_bytes(4));
        $this->root = "{$this->dir}/workspaces";
        mkdir($this->dir);
        $this->http = new FakeHttp();
        $this->workspaces = $this->make(new LocalSystem());
    }

    protected function tearDown(): void
    {
        self::rm($this->dir);
    }

    private function make(\Botfarm\Agent\System\System $system): Workspaces
    {
        $log = new Log(null, new FrozenClock('2026-12-06T10:00:00Z'));
        $log->onRecord(function (array $r): void {
            $this->logged[] = ['level' => $r['level'], 'kind' => $r['kind'], 'text' => $r['text']];
        });

        return new Workspaces($this->root, $system, new ServerApi($this->http, 'http://s:8787', 'tok', '0.1.0'), $log);
    }

    private static function rm(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        foreach (is_dir($path) ? (array) scandir($path) : [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::rm("{$path}/{$name}");
            }
        }
        @rmdir($path);
    }

    /**
     * A gzipped tarball of the given files, built with the system's tar.
     *
     * @param array<string, string> $files path → text
     */
    private function tarball(array $files): string
    {
        $tree = $this->dir . '/tree-' . bin2hex(random_bytes(3));
        foreach ($files as $path => $text) {
            @mkdir(dirname("{$tree}/{$path}"), 0700, true);
            file_put_contents("{$tree}/{$path}", $text);
        }
        $tar = "{$tree}.tar.gz";
        exec('tar -czf ' . escapeshellarg($tar) . ' -C ' . escapeshellarg($tree) . ' .', $out, $code);
        self::assertSame(0, $code);
        $bytes = (string) file_get_contents($tar);
        self::rm($tree);
        unlink($tar);

        return $bytes;
    }

    private static function file(string $url, string $bytes): BundleFile
    {
        return new BundleFile($url, hash('sha256', $bytes), strlen($bytes));
    }

    /** @return array{Bundle, string, string} the bundle, the src bytes, the vendor bytes */
    private function bundle(string $code = self::CODE, string $key = self::KEY, ?string $manifest = null): array
    {
        $src = $this->tarball([
            'botfarm.json' => $manifest ?? '{"name": "nemesis", "requires": {"php": ">=8.0", "extensions": ["json"]}}',
            'src/Game.php' => "<?php // {$code}",
        ]);
        $vendor = $this->tarball(['autoload.php' => '<?php // vendor', 'bin/phpunit' => '#!/usr/bin/env php']);

        return [
            new Bundle(self::file("/api/agent/bundle/nemesis/{$code}/src.tar.gz", $src), self::file("/api/agent/bundle/vendor/{$key}.tar.gz", $vendor)),
            $src,
            $vendor,
        ];
    }

    /** @param ?list<string> $extensions */
    private function host(?string $php = null, ?array $extensions = null, ?string $mysql = '8.4.4'): HostInfo
    {
        return new HostInfo('h', 'linux', 'x86_64', false, 4, 8, 8000, $php ?? '8.4.1', $extensions ?? ['json', 'mysqli'], $mysql);
    }

    private function ready(string $code, int $mtime, string $key = self::KEY): void
    {
        $dir = "{$this->root}/nemesis/{$code}";
        mkdir($dir, 0700, true);
        if (!is_dir("{$this->root}/_vendor/{$key}/vendor")) {
            mkdir("{$this->root}/_vendor/{$key}/vendor", 0700, true);
        }
        touch("{$this->root}/_vendor/{$key}/.ready");
        mkdir("{$dir}/vendor");
        file_put_contents("{$dir}/.ready", $key);
        touch("{$dir}/.ready", $mtime);
    }

    /** @return list<string> */
    private function kinds(): array
    {
        return array_column($this->logged, 'kind');
    }

    public function testEnsureDownloadsExtractsAndLinks(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        $this->http->files = [$src, $vendor];
        $seen = null;
        $this->http->files[0] = function (string $file, int $from) use ($src, &$seen): HttpReply {
            $seen = $this->workspaces->preparing();
            file_put_contents($file, $src);

            return new HttpReply(200, '');
        };

        $dir = $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertSame("{$this->root}/nemesis/" . self::CODE, $dir);
        self::assertEquals(new ProjectCode('nemesis', self::CODE), $seen, 'preparing while it works');
        self::assertNull($this->workspaces->preparing());
        self::assertSame('<?php // ' . self::CODE, file_get_contents("{$dir}/src/Game.php"));
        self::assertSame('<?php // vendor', file_get_contents("{$dir}/vendor/autoload.php"));
        self::assertFalse(is_link("{$dir}/vendor"), 'a real directory, or Composer looks for the game in _vendor');
        self::assertSame(fileinode("{$this->root}/_vendor/" . self::KEY . '/vendor/autoload.php'), fileinode("{$dir}/vendor/autoload.php"), 'hard links');
        self::assertSame(self::KEY, file_get_contents("{$dir}/.ready"));
        self::assertFileExists("{$this->root}/_vendor/" . self::KEY . '/.ready');
        self::assertSame([], glob("{$this->root}/_downloads/*"), 'the tarballs are deleted once extracted');
        self::assertEquals([new ProjectCode('nemesis', self::CODE)], $this->workspaces->ready());
        self::assertSame(['workspace_ready'], $this->kinds());
        self::assertSame(
            ['Authorization' => 'Bearer tok', 'X-Botfarm-Agent' => '0.1.0'],
            $this->http->downloads[0]['headers'],
        );
        self::assertSame('http://s:8787/api/agent/bundle/nemesis/' . self::CODE . '/src.tar.gz', $this->http->downloads[0]['url']);
    }

    public function testAReadyWorkspaceCostsNothingAndBecomesTheNewest(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        $this->http->files = [$src, $vendor];
        $dir = $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
        touch("{$dir}/.ready", 1000);

        self::assertSame($dir, $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host()));

        self::assertCount(2, $this->http->downloads);
        self::assertGreaterThan(1000, filemtime("{$dir}/.ready"));
    }

    public function testTwoCodesWithTheSameLockShareTheVendor(): void
    {
        [$first, $src1, $vendor] = $this->bundle();
        [$second, $src2] = $this->bundle('b2c3d4e5f6');
        $this->http->files = [$src1, $vendor, $src2];

        $a = $this->workspaces->ensure('nemesis', self::CODE, $first, $this->host());
        $b = $this->workspaces->ensure('nemesis', 'b2c3d4e5f6', $second, $this->host());

        self::assertCount(3, $this->http->downloads, 'the vendor was fetched once');
        self::assertSame(fileinode("{$a}/vendor/autoload.php"), fileinode("{$b}/vendor/autoload.php"));
    }

    public function testACorruptDownloadIsFetchedAgainFromTheStart(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        $this->http->files = ['garbage', $src, $vendor];

        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertSame([0, 0, 0], array_column($this->http->downloads, 'resumeFrom'));
        self::assertCount(3, $this->http->downloads);
    }

    public function testADownloadThatIsWrongTwiceFailsAndLeavesNothing(): void
    {
        [$bundle] = $this->bundle();
        $this->http->files = ['garbage', 'more garbage'];

        try {
            $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
            self::fail('must throw');
        } catch (WorkspaceException $e) {
            self::assertStringContainsString('does not match its sha256', $e->getMessage());
            self::assertTrue($e->retryable);
        }

        self::assertDirectoryDoesNotExist("{$this->root}/nemesis/" . self::CODE);
        self::assertSame([], glob("{$this->root}/_downloads/*"));
        self::assertNull($this->workspaces->preparing());
        self::assertSame(['workspace_failed'], $this->kinds());
        self::assertSame('warn', $this->logged[0]['level']);
    }

    public function testAnInterruptedDownloadIsResumedFromWhatArrived(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        mkdir("{$this->root}/_downloads", 0700, true);
        $half = intdiv(strlen($src), 2);
        file_put_contents("{$this->root}/_downloads/{$bundle->src->sha256}.part", substr($src, 0, $half));
        $this->http->files = [$src, $vendor];

        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertSame($half, $this->http->downloads[0]['resumeFrom']);
        self::assertFileExists("{$this->root}/nemesis/" . self::CODE . '/.ready');
    }

    public function testAServerThatIgnoresRangeIsAsGoodAsOne_ThatHonoursIt(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        mkdir("{$this->root}/_downloads", 0700, true);
        file_put_contents("{$this->root}/_downloads/{$bundle->src->sha256}.part", 'the wrong start of it');
        $this->http->files = [
            // answers 200 with everything, replacing the partial file
            function (string $file) use ($src): HttpReply {
                file_put_contents($file, $src);

                return new HttpReply(200, '');
            },
            $vendor,
        ];

        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertFileExists("{$this->root}/nemesis/" . self::CODE . '/.ready');
    }

    public function testARangeTheServerRefusesStartsOver(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        mkdir("{$this->root}/_downloads", 0700, true);
        file_put_contents("{$this->root}/_downloads/{$bundle->src->sha256}.part", 'a partial file');
        $this->http->files = [new HttpReply(416, ''), $src, $vendor];

        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertSame([14, 0, 0], array_column($this->http->downloads, 'resumeFrom'));
    }

    public function testAPartialFileLongerThanTheBundleIsNotResumed(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        mkdir("{$this->root}/_downloads", 0700, true);
        file_put_contents("{$this->root}/_downloads/{$bundle->src->sha256}.part", str_repeat('x', strlen($src) + 5));
        $this->http->files = [$src, $vendor];

        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertSame(0, $this->http->downloads[0]['resumeFrom']);
    }

    public function testAPartialFileThatIsComplete_IsNotDownloadedAgain(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        mkdir("{$this->root}/_downloads", 0700, true);
        file_put_contents("{$this->root}/_downloads/{$bundle->src->sha256}.part", $src);
        $this->http->files = [$vendor];

        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertCount(1, $this->http->downloads);
        self::assertStringContainsString('vendor', $this->http->downloads[0]['url']);
    }

    public function testABrokenLineKeepsThePartialFileForTheNextTry(): void
    {
        [$bundle] = $this->bundle();
        $this->http->files = [function (string $file): HttpReply {
            file_put_contents($file, 'the first bytes');
            throw new TransportError('connection reset');
        }];

        try {
            $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
            self::fail('must throw');
        } catch (WorkspaceException $e) {
            self::assertStringContainsString('unreachable', $e->getMessage());
            self::assertTrue($e->retryable);
        }

        self::assertSame('the first bytes', file_get_contents("{$this->root}/_downloads/{$bundle->src->sha256}.part"));
    }

    public function testAPrunedBundleIsNotWorthRetrying(): void
    {
        [$bundle] = $this->bundle();
        $this->http->files = [FakeHttp::json(404, ['error' => 'not_found', 'message' => 'pruned'])];

        try {
            $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
            self::fail('must throw');
        } catch (WorkspaceException $e) {
            self::assertFalse($e->retryable);
            self::assertStringContainsString('not_found', $e->getMessage());
        }
    }

    public function testAnInterruptedExtractionIsDoneAgain(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        $dir = "{$this->root}/nemesis/" . self::CODE;
        mkdir("{$dir}/leftover", 0700, true);
        file_put_contents("{$dir}/leftover/half.php", 'x');
        $this->http->files = [$src, $vendor];

        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertFileDoesNotExist("{$dir}/leftover/half.php");
        self::assertFileExists("{$dir}/.ready");
        self::assertFileExists("{$dir}/src/Game.php");
    }

    public function testAWorkspaceWithE3sLinkedVendorIsMadeAgain(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        $this->http->files = [$src, $vendor, $src];
        $dir = $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
        self::rm("{$dir}/vendor");
        symlink('../../_vendor/' . self::KEY . '/vendor', "{$dir}/vendor");

        self::assertSame([], $this->workspaces->ready());
        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());

        self::assertFalse(is_link("{$dir}/vendor"));
        self::assertFileExists("{$dir}/vendor/autoload.php");
    }

    public function testALinkInsideTheVendorStaysALinkAndABlockedOneFails(): void
    {
        [$bundle, $src] = $this->bundle();
        mkdir("{$this->root}/_vendor/" . self::KEY . '/vendor/sub', 0700, true);
        symlink('sub', "{$this->root}/_vendor/" . self::KEY . '/vendor/alias');
        touch("{$this->root}/_vendor/" . self::KEY . '/.ready');
        $this->http->files = [$src];

        $dir = $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
        self::assertSame('sub', readlink("{$dir}/vendor/alias"));

        // A src bundle with its own vendor file in the way
        $blocked = $this->tarball(['botfarm.json' => '{}', 'vendor' => 'a file']);
        $this->http->files = [$blocked];
        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('Cannot link');
        $this->workspaces->ensure('nemesis', 'b2c3d4e5f6', new Bundle(self::file($bundle->src->url, $blocked), $bundle->vendor), $this->host());
    }

    public function testExtractionYieldsInsideAFiber(): void
    {
        [$bundle, $src, $vendor] = $this->bundle();
        $this->http->files = [$src, $vendor];
        $dir = null;
        $fiber = new \Fiber(function () use ($bundle, &$dir): void {
            $dir = $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
        });
        $fiber->start();
        $yields = 0;
        while (!$fiber->isTerminated()) {
            $yields++;
            usleep(1000);
            $fiber->resume();
        }

        self::assertGreaterThan(0, $yields, 'tar runs while the loop goes on');
        self::assertFileExists("{$dir}/.ready");
    }

    public function testATarballThatCannotBeExtracted(): void
    {
        $junk = (string) gzencode('this is not a tar archive');
        $bundle = new Bundle(
            self::file('/api/agent/bundle/nemesis/' . self::CODE . '/src.tar.gz', $junk),
            self::file('/api/agent/bundle/vendor/' . self::KEY . '.tar.gz', $junk),
        );
        $this->http->files = [$junk];

        try {
            $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
            self::fail('must throw');
        } catch (WorkspaceException $e) {
            self::assertStringContainsString('Cannot extract', $e->getMessage());
        }

        self::assertDirectoryDoesNotExist("{$this->root}/nemesis/" . self::CODE);
    }

    public function testAVendorThatCannotBeExtractedLeavesNothingBehind(): void
    {
        [$bundle, $src] = $this->bundle();
        $junk = (string) gzencode('not a tar');
        $bundle = new Bundle($bundle->src, self::file($bundle->vendor->url, $junk));
        $this->http->files = [$src, $junk];

        try {
            $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
            self::fail('must throw');
        } catch (WorkspaceException $e) {
            self::assertStringContainsString('Cannot extract', $e->getMessage());
        }

        self::assertDirectoryDoesNotExist("{$this->root}/_vendor/" . self::KEY);
        self::assertDirectoryDoesNotExist("{$this->root}/nemesis/" . self::CODE);
    }

    public function testADirectoryThatCannotBeMade(): void
    {
        $system = new FakeSystem();
        $system->ensureDirFails = true;
        $workspaces = $this->make($system);
        [$bundle] = $this->bundle();

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('Cannot create');
        $workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
    }

    /** @return iterable<string, array{?string, ?list<string>, ?string, string}> */
    public static function unmet(): iterable
    {
        yield 'php too old' => ['8.2.0', null, null, 'PHP 8.2.0 does not meet >=8.4'];
        yield 'extension missing' => [null, ['json'], null, 'missing PHP extensions: mysqli'];
        yield 'mysql too old' => [null, null, '5.7.1', 'MySQL 5.7.1 does not meet 8.4'];
        yield 'no mysql at all' => [null, null, '', 'MySQL none does not meet 8.4'];
    }

    /** @param ?list<string> $extensions */
    #[\PHPUnit\Framework\Attributes\DataProvider('unmet')]
    public function testRequirementsTheComputerDoesNotMeet(?string $php, ?array $extensions, ?string $mysql, string $why): void
    {
        $manifest = '{"name": "nemesis", "requires": {"php": ">=8.4", "extensions": ["json", "mysqli"], "mysql": "8.4"}}';
        [$bundle, $src] = $this->bundle(manifest: $manifest);
        $this->http->files = [$src];

        try {
            $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host($php, $extensions, $mysql === '' ? null : ($mysql ?? '8.4.4')));
            self::fail('must throw');
        } catch (WorkspaceException $e) {
            self::assertSame("This computer cannot play nemesis: {$why}", $e->getMessage());
            self::assertFalse($e->retryable);
        }

        self::assertDirectoryDoesNotExist("{$this->root}/nemesis/" . self::CODE);
        self::assertCount(1, $this->http->downloads, 'the vendor was not downloaded for a code that cannot run');
    }

    public function testABundleWithoutAManifest(): void
    {
        $src = $this->tarball(['src/Game.php' => 'x']);
        $bundle = new Bundle(
            self::file('/api/agent/bundle/nemesis/' . self::CODE . '/src.tar.gz', $src),
            self::file('/api/agent/bundle/vendor/' . self::KEY . '.tar.gz', 'v'),
        );
        $this->http->files = [$src];

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('has no botfarm.json');
        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
    }

    public function testABundleWithABrokenManifest(): void
    {
        [$bundle, $src] = $this->bundle(manifest: '{not json');
        $this->http->files = [$src];

        try {
            $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
            self::fail('must throw');
        } catch (WorkspaceException $e) {
            self::assertStringContainsString('is not valid', $e->getMessage());
            self::assertFalse($e->retryable);
        }
    }

    public function testAManifestWithoutUsableRequirementsAsksForNothing(): void
    {
        foreach (['{"name": "nemesis"}', '{"requires": 5}', '{"requires": {"extensions": "json", "php": 8}}'] as $n => $manifest) {
            [$bundle, $src, $vendor] = $this->bundle("c{$n}c3d4e5f6", manifest: $manifest);
            $this->http->files = [$src, $vendor];

            $dir = $this->workspaces->ensure('nemesis', "c{$n}c3d4e5f6", $bundle, $this->host('7.0.0', [], null));

            self::assertFileExists("{$dir}/.ready");
        }
    }

    public function testAVendorUrlOfAnotherShape(): void
    {
        [$bundle, $src] = $this->bundle();
        $bundle = new Bundle($bundle->src, new BundleFile('/api/agent/bundle/vendor/latest.tar.gz', str_repeat('a', 64), 1));
        $this->http->files = [$src];

        $this->expectException(WorkspaceException::class);
        $this->expectExceptionMessage('Not a vendor bundle URL');
        $this->workspaces->ensure('nemesis', self::CODE, $bundle, $this->host());
    }

    public function testNamesThatWouldBePathsAreRefused(): void
    {
        [$bundle] = $this->bundle();

        foreach ([['../x', self::CODE], ['nemesis', '../../etc'], ['_vendor', self::CODE]] as [$project, $code]) {
            try {
                $this->workspaces->ensure($project, $code, $bundle, $this->host());
                self::fail("{$project}/{$code} must be refused");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('Not a project and a code id', $e->getMessage());
            }
        }
    }

    public function testGcKeepsTheThreeNewestAndWhatIsHeld(): void
    {
        $this->ready('a000000001', 100);
        $this->ready('a000000002', 200);
        $this->ready('a000000003', 300);
        $this->ready('a000000004', 400);
        $this->ready('a000000005', 500);
        mkdir("{$this->root}/nemesis/a000000006", 0700, true); // interrupted: no .ready
        $held = [new ProjectCode('nemesis', 'a000000001')];

        $removed = $this->workspaces->gc($held);

        self::assertEqualsCanonicalizing(['nemesis/a000000002', 'nemesis/a000000006'], $removed);
        self::assertEqualsCanonicalizing(
            ['a000000001', 'a000000003', 'a000000004', 'a000000005'],
            array_map(static fn(ProjectCode $p): string => $p->code, $this->workspaces->ready()),
        );
        self::assertSame(['workspace_gc'], $this->kinds());
    }

    public function testGcKeepsTheVendorsThatRemainingWorkspacesLinkAndDropsTheRest(): void
    {
        $other = str_repeat('b', 40);
        $this->ready('a000000001', 100, $other); // the oldest of four: goes
        $this->ready('a000000002', 200);
        $this->ready('a000000003', 300);
        $this->ready('a000000004', 400);

        $removed = $this->workspaces->gc([]);

        self::assertEqualsCanonicalizing(['nemesis/a000000001', "_vendor/{$other}"], $removed);
        self::assertDirectoryExists("{$this->root}/_vendor/" . self::KEY . '/vendor');
    }

    public function testGcClearsOldPartialDownloadsOnly(): void
    {
        mkdir("{$this->root}/_downloads", 0700, true);
        file_put_contents("{$this->root}/_downloads/old.part", 'x');
        touch("{$this->root}/_downloads/old.part", time() - Workspaces::PART_MAX_AGE_S - 10);
        file_put_contents("{$this->root}/_downloads/new.part", 'x');

        $this->workspaces->gc([]);

        self::assertFileDoesNotExist("{$this->root}/_downloads/old.part");
        self::assertFileExists("{$this->root}/_downloads/new.part");
        self::assertSame([], $this->kinds(), 'nothing removed, nothing said');
    }

    public function testPurgeOfOneProjectLeavesTheOthersAndTheHeld(): void
    {
        $this->ready('a000000001', 100);
        $this->ready('a000000002', 200);
        mkdir("{$this->root}/robinson/b000000001", 0700, true);
        touch("{$this->root}/robinson/b000000001/.ready");
        symlink('../../_vendor/' . self::KEY . '/vendor', "{$this->root}/robinson/b000000001/vendor");
        mkdir("{$this->root}/_downloads", 0700, true);
        file_put_contents("{$this->root}/_downloads/new.part", 'x');

        $removed = $this->workspaces->purge('nemesis', [new ProjectCode('nemesis', 'a000000002')]);

        self::assertSame(['nemesis/a000000001'], $removed);
        self::assertDirectoryExists("{$this->root}/robinson/b000000001");
        self::assertDirectoryExists("{$this->root}/nemesis/a000000002");
        self::assertFileDoesNotExist("{$this->root}/_downloads/new.part", 'a purge clears partial downloads too');
    }

    public function testPurgeOfEverything(): void
    {
        $this->ready('a000000001', 100);
        $this->ready('a000000002', 200);

        $removed = $this->workspaces->purge(null, []);

        self::assertEqualsCanonicalizing(['nemesis/a000000001', 'nemesis/a000000002', '_vendor/' . self::KEY], $removed);
        self::assertSame([], $this->workspaces->ready());
    }

    public function testGcOnAnAgentThatNeverHadAWorkspace(): void
    {
        self::assertSame([], $this->workspaces->gc([]));
        self::assertSame([], $this->workspaces->ready());
    }

    public function testTheDiskWarningComesOnceAndHasAMargin(): void
    {
        self::assertTrue($this->workspaces->checkDisk(5000));
        self::assertFalse($this->workspaces->checkDisk(1900));
        self::assertFalse($this->workspaces->checkDisk(1800));
        self::assertFalse($this->workspaces->checkDisk(2100), 'above the low mark is not enough');
        self::assertTrue($this->workspaces->checkDisk(2600));
        self::assertTrue($this->workspaces->checkDisk(2100), 'no warning above the low mark once recovered');
        self::assertFalse($this->workspaces->checkDisk(1000), 'a new drop warns again');

        self::assertSame(['disk_low', 'disk_ok', 'disk_low'], $this->kinds());
        self::assertStringContainsString('1900 MB free', $this->logged[0]['text']);
        self::assertSame('warn', $this->logged[0]['level']);
        self::assertSame('info', $this->logged[1]['level']);
    }
}
