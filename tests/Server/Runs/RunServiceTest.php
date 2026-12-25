<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Runs;

use Botfarm\Server\Projects\ProjectError;
use Botfarm\Server\Projects\ProjectRegistry;
use Botfarm\Server\Bundles\Pruner;
use Botfarm\Server\Runs\RunError;
use Botfarm\Server\Runs\RunOptions;
use Botfarm\Server\Runs\RunService;
use Botfarm\Server\Scheduler\RunLifecycle;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Tests\Server\Bundles\BundlesTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class RunServiceTest extends BundlesTestCase
{
    private FakeLister $lister;
    private RunService $service;
    private Runs $runs;
    private Jobs $jobs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lister = new FakeLister();
        $this->runs = new Runs($this->store);
        $this->jobs = new Jobs($this->store);
        $this->service = new RunService(
            $this->store,
            $this->clock,
            new ProjectRegistry(new Projects($this->store), $this->clock),
            $this->codeBundles,
            new Pruner($this->bundles, $this->codes, $this->runs),
            $this->lister,
            new RunLifecycle($this->store),
            $this->runs,
            $this->jobs,
            new Clients($this->store),
        );
    }

    private function enroll(string $name): int
    {
        return (new Clients($this->store))->add($name, null, hash('sha256', $name), ['os' => 'linux'], ['paused' => false], $this->clock->now());
    }

    public function testACreatedRunHasItsGamesInSeedOrderAndItsBundle(): void
    {
        $created = $this->service->create(new RunOptions('nemesis', '1-2', note: 'first', priority: 2, weight: 1.5, offlineHours: 8.0));

        $run = $created->run;
        self::assertSame('nemesis/20261205-120000', $run->id);
        self::assertSame([RunStatus::Queued, '1-2', 4, 'cli', 'first', 2, 1.5, 8.0, null, []], [
            $run->status, $run->seeds, $run->total, $run->origin, $run->note, $run->priority, $run->weight, $run->offlineHours, $run->clients, $run->env,
        ]);
        self::assertSame($created->code, $this->codes->get($run->codeId)?->code);
        self::assertFileExists($this->bundles->srcPath('nemesis', $created->code));
        self::assertSame([], $created->replaced);
        self::assertSame([['project' => 'nemesis', 'seeds' => '1-2', 'env' => []]], $this->lister->calls);
        $ids = $this->jobs->pendingIds($run->id, 10);
        self::assertSame(
            ['2p coop, seed 1', '3p coop, seed 1', '2p coop, seed 2', '3p coop, seed 2'],
            array_map(fn(int $id): string => $this->jobs->get($id)->name ?? '', $ids),
        );
        self::assertSame([2, 'coop', 1], $this->jobs->get($ids[0])?->data);
    }

    public function testASpecIsPassedAsTheShortestSpec(): void
    {
        $this->service->create(new RunOptions('nemesis', '3,1,2,3,7'));

        self::assertSame('1-3,7', $this->lister->calls[0]['seeds']);
    }

    public function testNewSeedsSkipWhatAnyRunOfTheProjectHasPlayedExceptCancelledGames(): void
    {
        $first = $this->service->create(new RunOptions('nemesis', '1-3'))->run;
        $this->jobs->setState($this->jobs->idsInState($first->id, JobState::Pending), JobState::Cancelled, $this->clock->now()); // none played
        $ids = $this->jobs->idsInState($first->id, JobState::Cancelled);
        $this->jobs->setState(array_slice($ids, 0, 2), JobState::Done, $this->clock->now()); // seed 1 played

        $second = $this->service->create(new RunOptions('nemesis', 'new:2'))->run;

        self::assertSame('2-3', $second->seeds);
        self::assertSame('2-3', $this->lister->calls[1]['seeds']);
        // A pending game counts too: a third run goes on after the second
        self::assertSame('4-5', $this->service->create(new RunOptions('nemesis', 'new:2'))->run->seeds);
    }

    /**
     * Has another run take `$seeds` while the games of the first `$times` listings are listed.
     *
     * @return \ArrayObject<int, string> their ids
     */
    private function takeMeanwhile(string $seeds, int $times): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $ids */
        $ids = new \ArrayObject();
        $other = new RunService(
            $this->store, $this->clock, new ProjectRegistry(new Projects($this->store), $this->clock), $this->codeBundles,
            new Pruner($this->bundles, $this->codes, $this->runs), new FakeLister(), new RunLifecycle($this->store),
            $this->runs, $this->jobs, new Clients($this->store),
        );
        $this->lister->meanwhile = static function (int $call) use ($other, $seeds, $times, $ids): void {
            if ($call <= $times) {
                $ids->append($other->create(new RunOptions('nemesis', $seeds))->run->id);
            }
        };

        return $ids;
    }

    public function testNewSeedsTakenByAnotherRunMeanwhileArePickedAgain(): void
    {
        $this->takeMeanwhile('new:2', 1);

        $run = $this->service->create(new RunOptions('nemesis', 'new:3'))->run;

        self::assertSame('3-5', $run->seeds);
        self::assertSame(['1-3', '3-5'], array_column($this->lister->calls, 'seeds'));
        self::assertEqualsCanonicalizing(['1-2', '3-5'], array_column($this->runs->all(), 'seeds'));
    }

    public function testReplaceDoesNotFreeTheSeedsTakenMeanwhile(): void
    {
        $other = $this->takeMeanwhile('new:2', 1);

        $created = $this->service->create(new RunOptions('nemesis', 'new:2', replace: true));

        self::assertSame('3-4', $created->run->seeds);
        self::assertSame([$other[0]], $created->replaced); // named once, by the pick that was stored
    }

    public function testNewSeedsTakenEveryTimeIsAnErrorThatStopsAndStoresNothing(): void
    {
        $first = $this->service->create(new RunOptions('nemesis', '100'))->run;
        $this->lister->calls = [];
        $this->takeMeanwhile('new:1', RunService::MAX_PICKS);

        try {
            $this->service->create(new RunOptions('nemesis', 'new:1', replace: true));
            self::fail('no exception');
        } catch (RunError $e) {
            self::assertSame('Other runs of nemesis keep taking the new seeds; try again', $e->getMessage());
        }
        self::assertCount(RunService::MAX_PICKS, $this->lister->calls);
        self::assertSame(RunStatus::Queued, $this->runs->get($first->id)?->status);
        self::assertCount(1 + RunService::MAX_PICKS, $this->runs->all());
    }

    public function testNamedSeedsMayBeTakenByAnotherRunMeanwhile(): void
    {
        $this->takeMeanwhile('1-2', 1);

        self::assertSame('1-2', $this->service->create(new RunOptions('nemesis', '1-2'))->run->seeds);
        self::assertCount(1, $this->lister->calls);
    }

    public function testASecondRunInTheSameSecondTakesTheNextOne(): void
    {
        $ids = [];
        foreach ([1, 2, 3] as $seed) {
            $ids[] = $this->service->create(new RunOptions('nemesis', (string) $seed))->run->id;
        }

        self::assertSame(['nemesis/20261205-120000', 'nemesis/20261205-120001', 'nemesis/20261205-120002'], $ids);
    }

    public function testOnlyKeepsTheGamesWhoseNameMatches(): void
    {
        $run = $this->service->create(new RunOptions('nemesis', '1-3', only: '^3p .*seed [13]$'))->run;

        self::assertSame(2, $run->total);
        self::assertSame('^3p .*seed [13]$', $run->onlyFilter);
        self::assertSame('1,3', $run->seeds);
        $names = array_map(fn(int $id): string => $this->jobs->get($id)->name ?? '', $this->jobs->pendingIds($run->id, 10));
        self::assertSame(['3p coop, seed 1', '3p coop, seed 3'], $names);
    }

    public function testOnlyMayHoldSlashesAndTildes(): void
    {
        // The pattern is wrapped in ~…~, so neither needs escaping by whoever types it
        self::assertSame(1, $this->service->create(new RunOptions('nemesis', '1', only: '^2p coop, seed 1$|a/b|c~d'))->run->total);
    }

    public function testNoGamesIsAnError(): void
    {
        try {
            $this->service->create(new RunOptions('nemesis', '1-2', only: 'nothing'));
            self::fail('no exception');
        } catch (RunError $e) {
            self::assertSame('No games to play: bot.list gave none for seeds 1-2 matching /nothing/', $e->getMessage());
        }
        $this->lister->calls = [];
        $empty = new class implements \Botfarm\Server\Runs\GameLister {
            public function list(\Botfarm\Server\Store\Record\Project $project, string $seeds, array $env): array
            {
                return [];
            }
        };
        $service = new RunService(
            $this->store, $this->clock, new ProjectRegistry(new Projects($this->store), $this->clock), $this->codeBundles,
            new Pruner($this->bundles, $this->codes, $this->runs), $empty, new RunLifecycle($this->store), $this->runs, $this->jobs, new Clients($this->store),
        );
        $this->expectExceptionObject(new RunError('No games to play: bot.list gave none for seeds 1'));
        $service->create(new RunOptions('nemesis'));
    }

    public function testAnInvalidOnlyPatternIsAnError(): void
    {
        $this->expectExceptionObject(new RunError('--only is not a valid regular expression: /(unclosed/'));
        $this->service->create(new RunOptions('nemesis', only: '(unclosed'));
    }

    public function testReplaceStopsTheProjectsOtherActiveRunsOnly(): void
    {
        $other = $this->register('robinson', $this->repo);
        $mine = $this->service->create(new RunOptions('nemesis', '1'))->run;
        $paused = $this->service->create(new RunOptions('nemesis', '2'))->run;
        (new RunLifecycle($this->store))->pause($paused->id);
        $done = $this->service->create(new RunOptions('nemesis', '3'))->run;
        $this->jobs->setState($this->jobs->idsInState($done->id, JobState::Pending), JobState::Done, $this->clock->now());
        (new RunLifecycle($this->store))->refresh($done->id, $this->clock->now());
        $robinson = $this->service->create(new RunOptions($other->name, '1'))->run;

        $created = $this->service->create(new RunOptions('nemesis', '4', replace: true));

        self::assertSame([$mine->id, $paused->id], $created->replaced);
        self::assertSame(RunStatus::Stopped, $this->runs->get($mine->id)?->status);
        self::assertSame(RunStatus::Stopped, $this->runs->get($paused->id)?->status);
        self::assertSame(RunStatus::Done, $this->runs->get($done->id)?->status);
        self::assertSame(RunStatus::Queued, $this->runs->get($robinson->id)?->status);
        self::assertSame(RunStatus::Queued, $created->run->status);
        self::assertCount(2, $this->jobs->idsInState($mine->id, JobState::Cancelled));
    }

    public function testWithoutReplaceTheOtherRunsKeepPlaying(): void
    {
        $first = $this->service->create(new RunOptions('nemesis', '1'))->run;
        $this->service->create(new RunOptions('nemesis', '2'));

        self::assertSame(RunStatus::Queued, $this->runs->get($first->id)?->status);
    }

    public function testNothingIsStoppedOrStoredWhenTheListFails(): void
    {
        $first = $this->service->create(new RunOptions('nemesis', '1'))->run;
        $this->lister->fail = new RunError('list broke');

        try {
            $this->service->create(new RunOptions('nemesis', '2', replace: true));
            self::fail('no exception');
        } catch (RunError $e) {
            self::assertSame('list broke', $e->getMessage());
        }
        self::assertSame(RunStatus::Queued, $this->runs->get($first->id)?->status);
        self::assertCount(1, $this->runs->all());
    }

    public function testNothingIsStoppedOrStoredWhenTheBundleFails(): void
    {
        $first = $this->service->create(new RunOptions('nemesis', '1'))->run;
        unlink("{$this->repo}/composer.lock"); // the vendor key can't be made

        try {
            $this->service->create(new RunOptions('nemesis', '2', replace: true));
            self::fail('no exception');
        } catch (RunError $e) {
            self::assertStringStartsWith('Cannot bundle nemesis: ', $e->getMessage());
        }
        self::assertSame(RunStatus::Queued, $this->runs->get($first->id)?->status);
        self::assertCount(1, $this->runs->all());
    }

    public function testAnUnknownProjectIsAProjectError(): void
    {
        $this->expectException(ProjectError::class);
        $this->expectExceptionMessage('No project named "nope" (registered: nemesis)');
        $this->service->create(new RunOptions('nope'));
    }

    public function testRunEnvMustBeAllowedByTheManifest(): void
    {
        $this->register('robinson', $this->repo, ['bot' => ['env_allowed' => ['BOT_BRANCH', 'BOT_CANT_LOSE']]]);

        $run = $this->service->create(new RunOptions('robinson', '1', ['BOT_BRANCH' => '0.5']))->run;

        self::assertSame(['BOT_BRANCH' => '0.5'], $run->env);
        self::assertSame(['BOT_BRANCH' => '0.5'], $this->lister->calls[0]['env']);
        try {
            $this->service->create(new RunOptions('robinson', '1', ['HARNESS_TRACE' => '1']));
            self::fail('no exception');
        } catch (RunError $e) {
            self::assertSame("HARNESS_TRACE is not in robinson's bot.env_allowed (BOT_BRANCH, BOT_CANT_LOSE)", $e->getMessage());
        }
        $this->expectExceptionMessage("X is not in nemesis's bot.env_allowed (it allows none)");
        $this->service->create(new RunOptions('nemesis', '1', ['X' => '1']));
    }

    public function testClientsMustBeEnrolledAndNotRetired(): void
    {
        $this->enroll('attic-laptop');
        $retired = $this->enroll('old-pc');
        (new Clients($this->store))->retire($retired, $this->clock->now());

        $run = $this->service->create(new RunOptions('nemesis', '1', clients: ['attic-laptop']))->run;
        self::assertSame(['attic-laptop'], $run->clients);

        foreach (['old-pc', 'nobody'] as $name) {
            try {
                $this->service->create(new RunOptions('nemesis', '1', clients: ['attic-laptop', $name]));
                self::fail('no exception');
            } catch (RunError $e) {
                self::assertSame("No client named \"{$name}\" (enrolled: attic-laptop)", $e->getMessage());
            }
        }
    }

    public function testNoClientsEnrolledAtAll(): void
    {
        $this->expectExceptionObject(new RunError('No client named "x" (enrolled: none)'));
        $this->service->create(new RunOptions('nemesis', '1', clients: ['x']));
    }

    public function testAnEmptyClientListIsAnError(): void
    {
        $this->expectExceptionObject(new RunError('--clients is empty; leave it out to let any client play'));
        $this->service->create(new RunOptions('nemesis', '1', clients: []));
    }

    /** @return iterable<string, array{RunOptions, string}> */
    public static function badOptions(): iterable
    {
        yield 'weight' => [new RunOptions('nemesis', weight: 0.0), '--weight must be above 0, got 0'];
        yield 'offline' => [new RunOptions('nemesis', offlineHours: 0.0), '--offline-hours must be above 0, got 0'];
        yield 'seeds word' => [new RunOptions('nemesis', 'all'), '--seeds must be new:N or a spec like 7, 3,9, 1-20 or 1-3,7, got "all"'];
        yield 'seeds trailing comma' => [new RunOptions('nemesis', '1,'), '--seeds must be new:N or a spec like 7, 3,9, 1-20 or 1-3,7, got "1,"'];
        yield 'new zero' => [new RunOptions('nemesis', 'new:0'), '--seeds must be new:N or a spec like 7, 3,9, 1-20 or 1-3,7, got "new:0"'];
        yield 'new huge' => [new RunOptions('nemesis', 'new:100001'), 'new:100001 is more than 100000 games'];
        yield 'range huge' => [new RunOptions('nemesis', '1-100001'), '--seeds 1-100001 is more than 100000 games'];
        yield 'ranges add up' => [new RunOptions('nemesis', '1-60000,100000-40000'), '--seeds 1-60000,100000-40000 is more than 100000 games'];
    }

    #[DataProvider('badOptions')]
    public function testBadOptionsAreRefusedBeforeAnythingIsDone(RunOptions $options, string $message): void
    {
        try {
            $this->service->create($options);
            self::fail('no exception');
        } catch (RunError $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertSame([], $this->lister->calls);
        self::assertSame([], $this->runs->all());
    }

    public function testAReversedRangeIsAllowedAsInTheGameRepos(): void
    {
        self::assertSame('3-5', $this->service->create(new RunOptions('nemesis', '5-3'))->run->seeds);
    }

    public function testOldCodesAreStillPrunedAfterARun(): void
    {
        $first = $this->service->create(new RunOptions('nemesis', '1'));
        for ($edit = 1; $edit <= 10; $edit++) {
            $this->write($this->repo, ['a.txt' => "edit {$edit}"]);
            $this->service->create(new RunOptions('nemesis', '1'));
        }

        self::assertFileDoesNotExist($this->bundles->srcPath('nemesis', $first->code));
        self::assertCount(10, $this->codes->bundled($this->project->id));
    }

    public function testStopPauseAndResume(): void
    {
        $id = $this->service->create(new RunOptions('nemesis', '1'))->run->id;

        self::assertSame(RunStatus::Paused, $this->service->pause($id)->status);
        self::assertSame(RunStatus::Queued, $this->service->resume($id)->status);
        self::assertSame(RunStatus::Stopped, $this->service->stop($id)->status);
    }

    /** @return iterable<string, array{string, string}> */
    public static function impossibleChanges(): iterable
    {
        yield 'pause a paused run' => ['pause', 'Cannot pause nemesis/20261205-120000: it is paused'];
        yield 'resume a queued run' => ['resume', 'Cannot resume nemesis/20261205-120000: it is queued'];
    }

    #[DataProvider('impossibleChanges')]
    public function testAChangeThatDoesNotApplyNamesTheStatus(string $verb, string $message): void
    {
        $id = $this->service->create(new RunOptions('nemesis', '1'))->run->id;
        if ($verb === 'pause') {
            $this->service->pause($id);
        }

        $this->expectExceptionObject(new RunError($message));
        $verb === 'pause' ? $this->service->pause($id) : $this->service->resume($id);
    }

    public function testStoppingAStoppedRunAndAnUnknownRun(): void
    {
        $id = $this->service->create(new RunOptions('nemesis', '1'))->run->id;
        $this->service->stop($id);
        try {
            $this->service->stop($id);
            self::fail('no exception');
        } catch (RunError $e) {
            self::assertSame("Cannot stop {$id}: it is stopped", $e->getMessage());
        }
        $this->expectExceptionObject(new RunError('No run nemesis/20200101-000000'));
        $this->service->stop('nemesis/20200101-000000');
    }

    public function testRestartOnCurrentReplaysTheRunsGamesWithItsSettingsOnTheRepoAsItIsNow(): void
    {
        $this->enroll('attic-laptop');
        $old = $this->service->create(new RunOptions(
            'nemesis', '1-3', only: '3p', clients: ['attic-laptop'], priority: 4, weight: 2.0, offlineHours: 6.0, note: 'night',
        ));
        $this->write($this->repo, ['fix.php' => "<?php\n"]);
        $this->clock->advance(60);

        $new = $this->service->restartOnCurrent($old->run->id, 'ui');

        self::assertSame([$old->run->id], $new->replaced);
        self::assertSame(RunStatus::Stopped, $this->runs->get($old->run->id)?->status);
        self::assertNotSame($old->code, $new->code);
        $run = $new->run;
        self::assertSame(['1-3', 3, '3p', ['attic-laptop'], 4, 2.0, 6.0, 'night', 'ui'], [
            $run->seeds, $run->total, $run->onlyFilter, $run->clients, $run->priority, $run->weight, $run->offlineHours, $run->note, $run->origin,
        ]);
    }

    public function testPriorityAndClientsChangeOnAnActiveRunOnly(): void
    {
        $this->enroll('attic-laptop');
        $id = $this->service->create(new RunOptions('nemesis'))->run->id;

        self::assertSame(-3, $this->service->setPriority($id, -3)->priority);
        self::assertSame(['attic-laptop'], $this->service->setClients($id, ['attic-laptop'])->clients);
        self::assertNull($this->service->setClients($id, null)->clients);

        $this->service->stop($id);
        $problems = [];
        foreach ([
            fn() => $this->service->setPriority($id, 1),
            fn() => $this->service->setClients($id, null),
            fn() => $this->service->setClients($id, []),
            fn() => $this->service->setClients($id, ['nobody']),
        ] as $change) {
            try {
                $change();
            } catch (RunError $e) {
                $problems[] = $e->getMessage();
            }
        }
        self::assertSame([
            "Cannot change the priority of {$id}: it is stopped",
            "Cannot change the clients of {$id}: it is stopped",
            '--clients is empty; leave it out to let any client play',
            'No client named "nobody" (enrolled: attic-laptop)',
        ], $problems);
    }
}
