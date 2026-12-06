<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Bundles;

use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\BundleStore;
use PHPUnit\Framework\Attributes\DataProvider;

final class BundleStoreTest extends TempDirTestCase
{
    public function testPaths(): void
    {
        $store = new BundleStore('/srv/bundles');

        self::assertSame('/srv/bundles/nemesis/0123456789+abcdef01/src.tar.gz', $store->srcPath('nemesis', '0123456789+abcdef01'));
        self::assertSame('/srv/bundles/nemesis/0123456789/src.tar.gz', $store->srcPath('nemesis', '0123456789'));
        self::assertSame('/srv/bundles/vendor/' . str_repeat('a', 40) . '.tar.gz', $store->vendorPath(str_repeat('a', 40)));
    }

    /** @return iterable<string, array{string, string}> */
    public static function badNames(): iterable
    {
        yield 'project with a slash' => ['a/b', '0123456789'];
        yield 'project with ..' => ['..', '0123456789'];
        yield 'empty project' => ['', '0123456789'];
        yield 'code with ..' => ['nemesis', '../0123456789'];
        yield 'short code' => ['nemesis', '0123'];
        yield 'uppercase code' => ['nemesis', '012345678A'];
    }

    #[DataProvider('badNames')]
    public function testANameThatCouldEscapeTheDirectoryIsRefused(string $project, string $code): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BundleStore('/srv/bundles'))->srcPath($project, $code);
    }

    public function testBadVendorKey(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new BundleStore('/srv/bundles'))->vendorPath('../../x');
    }

    public function testPrepareRemoveCodeAndRemoveVendor(): void
    {
        $store = new BundleStore("{$this->dir}/bundles");
        $src = $store->srcPath('nemesis', '0123456789');
        $store->prepare($src);
        file_put_contents($src, 'x');
        $vendor = $store->vendorPath(str_repeat('b', 40));
        $store->prepare($vendor);
        file_put_contents($vendor, 'y');

        $store->removeCode('nemesis', '0123456789');
        $store->removeVendor(str_repeat('b', 40));

        self::assertDirectoryDoesNotExist(dirname($src));
        self::assertFileDoesNotExist($vendor);
        $store->removeCode('nemesis', '0123456789');
    }

    public function testPrepareFailsUnderAFile(): void
    {
        file_put_contents("{$this->dir}/file", 'x');

        $this->expectException(BundleException::class);
        @(new BundleStore("{$this->dir}/file/bundles"))->prepare("{$this->dir}/file/bundles/a/b.tar.gz");
    }
}
