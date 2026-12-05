<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Projects;

use Botfarm\Common\Json;
use Botfarm\Server\Projects\ProjectError;
use Botfarm\Server\Projects\ProjectRegistry;
use Botfarm\Server\Store\Projects;
use Botfarm\Tests\Server\Store\StoreTestCase;

final class ProjectRegistryTest extends StoreTestCase
{
    /** @var list<string> */
    private array $dirs = [];

    protected function tearDown(): void
    {
        foreach ($this->dirs as $dir) {
            @unlink("{$dir}/botfarm.json");
            @rmdir($dir);
        }
    }

    /**
     * A directory standing for a game repo; `$manifest` array → JSON, string → written as it is, null → no file.
     *
     * @param array<string, mixed>|string|null $manifest
     */
    private function repo(array|string|null $manifest): string
    {
        $dir = sys_get_temp_dir() . '/botfarm-repo-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $this->dirs[] = $dir;
        if ($manifest !== null) {
            file_put_contents("{$dir}/botfarm.json", is_string($manifest) ? $manifest : Json::encode($manifest, 'fixture', true));
        }

        return (string) realpath($dir);
    }

    private function registry(): ProjectRegistry
    {
        return new ProjectRegistry(new Projects($this->store), $this->clock);
    }

    public function testAddStoresTheValidatedManifestWithItsDefaults(): void
    {
        $repo = $this->repo(ManifestFixtures::minimal());

        $project = $this->registry()->add($repo);

        self::assertSame(['tiny', null, $repo], [$project->name, $project->title, $project->repoPath]);
        self::assertSame(10, $project->manifest['bot']['batch_size'] ?? null);
        self::assertSame('2026-12-05T12:00:00Z', $project->addedAt->format('Y-m-d\TH:i:s\Z'));
        self::assertEquals($project, $this->registry()->get('tiny'));
        self::assertSame(['tiny'], array_map(fn($p) => $p->name, $this->registry()->all()));
    }

    public function testAddResolvesARelativePathAndKeepsTheTitle(): void
    {
        $repo = $this->repo(ManifestFixtures::nemesis());
        $relative = $repo . '/../' . basename($repo) . '/.';

        $project = $this->registry()->add($relative);

        self::assertSame([$repo, 'Nemesis: Retaliation'], [$project->repoPath, $project->title]);
    }

    public function testAddingTheSameProjectTwiceTellsToRefresh(): void
    {
        $repo = $this->repo(ManifestFixtures::minimal());
        $this->registry()->add($repo);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('Project tiny is already registered; use `farm project refresh tiny`');
        $this->registry()->add($repo);
    }

    public function testAnotherRepoWithTheSameNameIsRefused(): void
    {
        $first = $this->repo(ManifestFixtures::minimal());
        $second = $this->repo(ManifestFixtures::minimal());
        $this->registry()->add($first);

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage("Project tiny is already registered, at {$first}; this manifest is at {$second}");
        $this->registry()->add($second);
    }

    public function testNothingIsStoredWhenTheManifestIsInvalid(): void
    {
        $manifest = ManifestFixtures::minimal();
        $manifest['bot']['batch_size'] = 0;
        $repo = $this->repo($manifest);

        try {
            $this->registry()->add($repo);
            self::fail('expected a ProjectError');
        } catch (ProjectError $e) {
            self::assertSame("Invalid manifest in {$repo}: botfarm.json.bot.batch_size: expected at least 1, got 0", $e->getMessage());
        }
        self::assertSame([], $this->registry()->all());
    }

    public function testAddReportsAMissingDirectoryAMissingFileAndBrokenJson(): void
    {
        $empty = $this->repo(null);
        foreach ([
            ['/no/such/dir', '/no/such/dir is not a directory'],
            [$empty, "No botfarm.json in {$empty}"],
            [$this->repo('{"name": '), 'Cannot decode'],
            [$this->repo('[1, 2]'), 'Invalid manifest in'],
            [$this->repo('"tiny"'), 'botfarm.json: expected an object, got "tiny"'],
        ] as [$path, $message]) {
            try {
                $this->registry()->add($path);
                self::fail("expected a ProjectError for {$path}");
            } catch (ProjectError $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }

    public function testAnUnreadableManifestIsReported(): void
    {
        $repo = $this->repo(ManifestFixtures::minimal());
        chmod("{$repo}/botfarm.json", 0);

        try {
            $this->registry()->add($repo);
            self::fail('expected a ProjectError');
        } catch (ProjectError $e) {
            self::assertSame("Cannot read {$repo}/botfarm.json", $e->getMessage());
        } finally {
            chmod("{$repo}/botfarm.json", 0600);
        }
    }

    public function testRefreshStoresWhatChangedAndSaysWhich(): void
    {
        $repo = $this->repo(ManifestFixtures::nemesis());
        $before = $this->registry()->add($repo);

        $manifest = ManifestFixtures::nemesis();
        $manifest['title'] = 'Nemesis';
        $manifest['bot']['batch_size'] = 20;
        $manifest['results']['tally'] = ['round'];
        file_put_contents("{$repo}/botfarm.json", Json::encode($manifest));

        [$project, $changed] = $this->registry()->refresh('nemesis');

        self::assertSame(['title', 'bot', 'results'], $changed);
        self::assertSame($before->id, $project->id);
        self::assertSame('Nemesis', $project->title);
        self::assertSame(20, $project->manifest['bot']['batch_size'] ?? null);
        self::assertEquals($project, $this->registry()->get('nemesis'));
        self::assertEquals($before->addedAt, $project->addedAt);
    }

    public function testRefreshWithAPathFollowsAMovedRepo(): void
    {
        $old = $this->repo(ManifestFixtures::nemesis());
        $before = $this->registry()->add($old);
        $new = $this->repo(ManifestFixtures::nemesis());
        unlink("{$old}/botfarm.json");

        [$project, $changed] = $this->registry()->refresh('nemesis', $new);

        self::assertSame(['repo_path'], $changed);
        self::assertSame([$before->id, $new], [$project->id, $project->repoPath]);
        self::assertSame($new, $this->registry()->get('nemesis')->repoPath);
    }

    public function testRefreshWithAPathRefusesAnotherProjectsRepo(): void
    {
        $this->registry()->add($this->repo(ManifestFixtures::nemesis()));
        $other = $this->repo(ManifestFixtures::minimal());

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage("{$other}/botfarm.json now says name \"tiny\", but the project is registered as nemesis");
        $this->registry()->refresh('nemesis', $other);
    }

    public function testRefreshOfAnUnchangedManifestChangesNothing(): void
    {
        $this->registry()->add($this->repo(ManifestFixtures::nemesis()));

        [$project, $changed] = $this->registry()->refresh('nemesis');

        self::assertSame([], $changed);
        self::assertSame('Nemesis: Retaliation', $project->title);
    }

    public function testRefreshNoticesAKeyThatWentAway(): void
    {
        $repo = $this->repo(ManifestFixtures::nemesis());
        $this->registry()->add($repo);
        // A key an older farm stored and this one doesn't know any more
        $stored = $this->registry()->get('nemesis')->manifest + ['legacy' => true];
        (new Projects($this->store))->update($this->registry()->get('nemesis')->id, 'Nemesis: Retaliation', $repo, $stored);

        [, $changed] = $this->registry()->refresh('nemesis');

        self::assertSame(['legacy'], $changed);
        self::assertArrayNotHasKey('legacy', $this->registry()->get('nemesis')->manifest);
    }

    public function testRefreshKeepsTheOldManifestWhenTheNewOneIsInvalid(): void
    {
        $repo = $this->repo(ManifestFixtures::nemesis());
        $this->registry()->add($repo);
        file_put_contents("{$repo}/botfarm.json", '{"name": "nemesis"}');

        try {
            $this->registry()->refresh('nemesis');
            self::fail('expected a ProjectError');
        } catch (ProjectError $e) {
            self::assertStringContainsString('botfarm.json.bot: missing', $e->getMessage());
        }
        self::assertSame(10, $this->registry()->get('nemesis')->manifest['bot']['batch_size'] ?? null);
    }

    public function testRefreshRefusesARenamedProject(): void
    {
        $repo = $this->repo(ManifestFixtures::nemesis());
        $this->registry()->add($repo);
        $manifest = ManifestFixtures::nemesis();
        $manifest['name'] = 'nemesis-retaliation';
        file_put_contents("{$repo}/botfarm.json", Json::encode($manifest));

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('now says name "nemesis-retaliation", but the project is registered as nemesis');
        $this->registry()->refresh('nemesis');
    }

    public function testRefreshWhenTheRepoIsGone(): void
    {
        $repo = $this->repo(ManifestFixtures::nemesis());
        $this->registry()->add($repo);
        unlink("{$repo}/botfarm.json");

        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage("No botfarm.json in {$repo}");
        $this->registry()->refresh('nemesis');
    }

    public function testAnUnknownProjectNamesTheKnownOnes(): void
    {
        try {
            $this->registry()->get('nemesis');
            self::fail('expected a ProjectError');
        } catch (ProjectError $e) {
            self::assertSame('No project named "nemesis" (none registered; `farm project add <path>`)', $e->getMessage());
        }

        $this->registry()->add($this->repo(ManifestFixtures::minimal()));
        $this->registry()->add($this->repo(['name' => 'other'] + ManifestFixtures::minimal()));
        try {
            $this->registry()->get('nemesis');
            self::fail('expected a ProjectError');
        } catch (ProjectError $e) {
            self::assertSame('No project named "nemesis" (registered: other, tiny)', $e->getMessage());
        }
    }
}
