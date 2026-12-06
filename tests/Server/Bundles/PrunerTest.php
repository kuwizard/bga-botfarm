<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Bundles;

use Botfarm\Server\Bundles\Pruner;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Runs;

final class PrunerTest extends BundlesTestCase
{
    private Runs $runs;
    private Pruner $pruner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->runs = new Runs($this->store);
        $this->pruner = new Pruner($this->bundles, $this->codes, $this->runs);
    }

    /** A new code (an edit of the repo) with a run on it; returns the code id. */
    private function runOnNewCode(string $name, int $n, ?Project $project = null): int
    {
        $project ??= $this->project;
        $this->write($project->repoPath, ['edit.txt' => "edit {$n}"]);
        $code = $this->codeBundles->prepare($project);
        $this->clock->advance(60);
        $this->runs->create(sprintf('%s/20261205-%06d', $name, $n), $project->id, $code->id, '1-10', 10, $this->clock->now());

        return $code->id;
    }

    public function testKeepsTheCodesOfTheLastTenRuns(): void
    {
        $ids = [];
        for ($n = 1; $n <= 12; $n++) {
            $ids[$n] = $this->runOnNewCode('nemesis', $n);
        }

        self::assertSame(2, $this->pruner->prune($this->project));

        foreach ($ids as $n => $id) {
            $code = $this->codes->get($id);
            self::assertNotNull($code);
            self::assertSame($n > 2, $code->srcSha256 !== null, "code of run {$n}");
            self::assertSame($n > 2, is_file($this->bundles->srcPath('nemesis', $code->code)), "file of run {$n}");
        }
        self::assertSame(0, $this->pruner->prune($this->project), 'nothing more to prune');
    }

    public function testACodeWithoutARunIsNotKeptButOtherProjectsAreLeftAlone(): void
    {
        $kept = $this->runOnNewCode('nemesis', 1);
        $this->write($this->repo, ['edit.txt' => 'no run on this one']);
        $orphan = $this->codeBundles->prepare($this->project);
        $other = $this->register('robinson', $this->repoWithVendorNamed('other'));
        $otherCode = $this->codeBundles->prepare($other);

        self::assertSame(1, $this->pruner->prune($this->project));

        self::assertNull($this->codes->get($orphan->id)?->srcSha256);
        self::assertNotNull($this->codes->get($kept)?->srcSha256);
        self::assertNotNull($this->codes->get($otherCode->id)?->srcSha256, 'robinson has no runs, but is not nemesis');
    }

    public function testAVendorTarballGoesWhenNoKeptCodeUsesIt(): void
    {
        $this->runOnNewCode('nemesis', 1);
        $first = $this->store->value('SELECT vendor_key FROM codes');
        file_put_contents("{$this->repo}/composer.lock", '{"packages": ["bumped"]}');
        $this->runOnNewCode('nemesis', 2);
        $second = $this->store->value('SELECT vendor_key FROM codes ORDER BY id DESC LIMIT 1');
        self::assertNotSame($first, $second);
        for ($n = 3; $n <= 12; $n++) {
            $this->runOnNewCode('nemesis', $n);
        }

        $this->pruner->prune($this->project);

        self::assertFileDoesNotExist($this->bundles->vendorPath((string) $first));
        self::assertNull($this->codes->vendor((string) $first));
        self::assertFileExists($this->bundles->vendorPath((string) $second));
        self::assertNotNull($this->codes->vendor((string) $second));
    }

    private function repoWithVendorNamed(string $name): string
    {
        $repo = $this->repo(['composer.json' => '{}'], $name);
        $this->write($repo, ['composer.lock' => '{"packages": ["other"]}', 'vendor/autoload.php' => '<?php']);

        return $repo;
    }
}
