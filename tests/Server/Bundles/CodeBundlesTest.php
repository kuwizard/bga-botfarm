<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Bundles;

use Botfarm\Server\Bundles\BundleException;

final class CodeBundlesTest extends BundlesTestCase
{
    public function testPrepareRecordsTheCodeAndBothTarballs(): void
    {
        $this->write($this->repo, ['doc/notes.md' => 'excluded', 'new.php' => 'n']);

        $code = $this->codeBundles->prepare($this->project);

        self::assertMatchesRegularExpression('/^[0-9a-f]{10}\+[0-9a-f]{8}$/', $code->code);
        self::assertSame($this->git($this->repo, 'rev-parse', 'HEAD'), $code->commitSha);
        $src = $this->bundles->srcPath('nemesis', $code->code);
        self::assertSame([hash_file('sha256', $src), filesize($src)], [$code->srcSha256, $code->srcBytes]);
        self::assertContains('new.php', $this->listTar($src));
        self::assertNotContains('doc/notes.md', $this->listTar($src));
        self::assertNotNull($code->vendorKey);
        $vendor = $this->codes->vendor($code->vendorKey);
        self::assertNotNull($vendor);
        self::assertSame(hash_file('sha256', $this->bundles->vendorPath($code->vendorKey)), $vendor->sha256);
    }

    public function testTheSameCodeIsBundledOnceAndTheVendorIsReused(): void
    {
        $first = $this->codeBundles->prepare($this->project);
        $vendorFile = $this->bundles->vendorPath((string) $first->vendorKey);
        touch($vendorFile, 1_000_000_000);
        $this->clock->advance(60);

        $second = $this->codeBundles->prepare($this->project);

        self::assertSame($first->id, $second->id);
        self::assertSame(1, (int) $this->store->value('SELECT COUNT(*) FROM codes'));
        self::assertSame(1_000_000_000, filemtime($vendorFile), 'the vendor tarball was not packed again');
    }

    public function testAnEditMakesAnotherCodeOnTheSameVendor(): void
    {
        $first = $this->codeBundles->prepare($this->project);
        $this->write($this->repo, ['a.txt' => 'edited']);

        $second = $this->codeBundles->prepare($this->project);

        self::assertNotSame($first->code, $second->code);
        self::assertSame($first->vendorKey, $second->vendorKey);
        self::assertSame(2, (int) $this->store->value('SELECT COUNT(*) FROM codes'));
        self::assertSame(1, (int) $this->store->value('SELECT COUNT(*) FROM vendors'));
    }

    public function testAVendorFileThatWentMissingIsPackedAgain(): void
    {
        $first = $this->codeBundles->prepare($this->project);
        unlink($this->bundles->vendorPath((string) $first->vendorKey));

        $this->codeBundles->prepare($this->project);

        self::assertFileExists($this->bundles->vendorPath((string) $first->vendorKey));
        self::assertSame(1, (int) $this->store->value('SELECT COUNT(*) FROM vendors'));
    }

    public function testAProjectWithoutAnExcludeListOrWithAnOddOne(): void
    {
        $plain = $this->register('plain', $this->repo);
        $odd = $this->register('odd', $this->repo, ['bundle' => 'nope']);
        $oddList = $this->register('oddlist', $this->repo, ['bundle' => ['exclude' => 'doc/']]);

        foreach ([$plain, $odd, $oddList] as $project) {
            self::assertNotNull($this->codeBundles->prepare($project)->srcSha256);
        }
    }

    public function testNothingIsRecordedAsBundledWhenThePackingFails(): void
    {
        unlink("{$this->repo}/composer.lock");

        try {
            $this->codeBundles->prepare($this->project);
            self::fail('expected a BundleException');
        } catch (BundleException) {
            self::assertNull($this->codes->find($this->project->id, (string) $this->store->value('SELECT code FROM codes'))?->srcSha256);
        }
    }
}
