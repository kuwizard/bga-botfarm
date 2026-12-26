<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Scheduler;

use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\ProjectCode;
use Botfarm\Common\Time;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Scheduler\Speeds;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\StoreException;

/** `Scheduler::lease` (§4.5) and lease expiry (§4.4, D-BF-11). */
final class SchedulerTest extends SchedulerTestCase
{
    public function testALeaseHandsOutTheLowestPendingJobsAndStartsTheRun(): void
    {
        $run = $this->makeRun('nemesis', 30, ['env' => ['BOT_CANT_LOSE' => '0.5']]);
        $laptop = $this->agent('attic-laptop');
        self::assertSame(RunStatus::Queued, $this->runStatus($run));

        $reply = $this->lease($laptop, 15);

        self::assertCount(15, $reply->jobs);
        $first = $reply->jobs[0];
        self::assertSame(
            [1, $run, 'nemesis', '0123456789', '2p, seed 1', [2, 1], 1, ['BOT_CANT_LOSE' => '0.5'], 10, 1800, 1],
            [$first->job, $first->run, $first->project, $first->code, $first->name, $first->data, $first->seed, $first->env, $first->batchSize, $first->jobTimeoutS, $first->attempt],
        );
        self::assertSame(range(1, 15), array_map(static fn($j): int => $j->job, $reply->jobs));
        self::assertSame(['nemesis/0123456789'], array_keys($reply->bundles));
        $bundle = $reply->bundles['nemesis/0123456789']->toArray();
        self::assertSame(['url' => '/api/agent/bundle/nemesis/0123456789/src.tar.gz', 'sha256' => str_repeat('c', 64), 'bytes' => 1234], $bundle['src']);
        self::assertSame(['url' => '/api/agent/bundle/vendor/vk1.tar.gz', 'sha256' => str_repeat('d', 64), 'bytes' => 5000], $bundle['vendor']);

        $job = $this->job(1);
        self::assertSame([JobState::Leased, $laptop->id, 1], [$job->state, $job->clientId, $job->attempt]);
        self::assertSame('2026-12-05T12:05:00Z', Time::format($job->leaseUntil ?? throw new \LogicException()));
        self::assertSame('2026-12-05T12:00:00Z', Time::format($job->startedAt ?? throw new \LogicException()));
        self::assertSame(RunStatus::Running, $this->runStatus($run));
        self::assertSame('2026-12-05T12:00:00Z', Time::format($this->runs->get($run)->startedAt ?? throw new \LogicException()));
        self::assertSame(JobState::Pending, $this->job(16)->state);
    }

    public function testTwoClientsShareOneRunWithoutOverlap(): void
    {
        $this->makeRun('nemesis', 50);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');

        $a = $this->leaseIds($laptop, 20);
        $this->clock->advance(10);
        $b = $this->leaseIds($abroad, 20);
        $c = $this->leaseIds($laptop, 20);

        self::assertSame(range(1, 20), $a);
        self::assertSame(range(21, 40), $b);
        self::assertSame(range(41, 50), $c, 'only what is left');
        self::assertSame([], $this->leaseIds($abroad, 20));
        self::assertSame($abroad->id, $this->job(21)->clientId);
        self::assertSame($laptop->id, $this->job(50)->clientId);
    }

    public function testClientsTakeOnlyTheProjectsTheyAreAllowed(): void
    {
        $nemesis = $this->makeRun('nemesis', 20);
        $robinson = $this->makeRun('robinson', 20);
        $onlyRobinson = $this->agent('robinson-box', ['projects' => ['robinson']]);
        $onlyNemesis = $this->agent('nemesis-box', ['projects' => ['nemesis']]);
        $nothing = $this->agent('idle-box', ['projects' => []]);

        $r = $this->lease($onlyRobinson, 40);
        $n = $this->lease($onlyNemesis, 40);

        self::assertSame([$robinson], array_values(array_unique(array_map(static fn($j): string => $j->run, $r->jobs))));
        self::assertSame([$nemesis], array_values(array_unique(array_map(static fn($j): string => $j->run, $n->jobs))));
        self::assertSame(['robinson/0123456789'], array_keys($r->bundles));
        self::assertSame([], $this->leaseIds($nothing, 10));
    }

    public function testARunNamingItsClientsGoesOnlyToThem(): void
    {
        $this->makeRun('nemesis', 20, ['clients' => ['abroad']]);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');

        self::assertSame([], $this->leaseIds($laptop, 10));
        self::assertSame(range(1, 10), $this->leaseIds($abroad, 10));
    }

    public function testHigherPriorityGoesFirst(): void
    {
        $low = $this->makeRun('nemesis', 20);
        $high = $this->makeRun('robinson', 20, ['priority' => 5]);
        $laptop = $this->agent('attic-laptop');

        $reply = $this->lease($laptop, 30);

        $runs = array_map(static fn($j): string => $j->run, $reply->jobs);
        self::assertSame(array_merge(array_fill(0, 20, $high), array_fill(0, 10, $low)), $runs, 'the low run only gets what the high one cannot use');
    }

    public function testOneLeaseIsSplitByFairShareInWholeBatches(): void
    {
        $nemesis = $this->makeRun('nemesis', 100);
        $robinson = $this->makeRun('robinson', 100);
        $laptop = $this->agent('attic-laptop');

        $reply = $this->lease($laptop, 40);

        // Batches of 10 went to whichever run was behind: two each, the lowest ids of each run.
        // The reply lists them by run, which is how the agent batches them anyway
        self::assertSame([...range(1, 20), ...range(101, 120)], array_map(static fn($j): int => $j->job, $reply->jobs));
        self::assertSame([$nemesis => 20, $robinson => 20], array_count_values(array_map(static fn($j): string => $j->run, $reply->jobs)));
    }

    public function testFairShareCountsWhatOtherClientsHoldAndTheRunsWeight(): void
    {
        $nemesis = $this->makeRun('nemesis', 200, ['weight' => 2.0]);
        $robinson = $this->makeRun('robinson', 200);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad', ['projects' => ['robinson']]);
        $this->lease($abroad, 30); // robinson: 30 leased

        $counts = array_count_values(array_map(static fn($j): string => $j->run, $this->lease($laptop, 90)->jobs));

        // Batch by batch to the lowest leased-per-weight: nemesis (weight 2) takes 6 batches to
        // reach 60 / 2 = 30, robinson's 30; the tie goes to the older run (nemesis, 70 / 2 = 35);
        // then robinson (30 → 40), then nemesis again (35 < 40)
        self::assertSame([$nemesis => 80, $robinson => 10], $counts);
    }

    public function testAWeightOfZeroGoesLast(): void
    {
        $zero = $this->makeRun('nemesis', 20, ['weight' => 0.0]);
        $normal = $this->makeRun('robinson', 20);
        $laptop = $this->agent('attic-laptop');

        $runs = array_map(static fn($j): string => $j->run, $this->lease($laptop, 30)->jobs);

        self::assertSame(array_merge(array_fill(0, 20, $normal), array_fill(0, 10, $zero)), $runs);
    }

    /** The agent shares its workers by them ({@see \Botfarm\Agent\Workers\Pool}) */
    public function testALeasedJobSaysItsRunsPriorityAndWeight(): void
    {
        $this->makeRun('nemesis', 1, ['priority' => 3, 'weight' => 1.5]);

        $job = $this->lease($this->agent('laptop'), 1)->jobs[0];

        self::assertSame([3, 1.5], [$job->priority, $job->weight]);
    }

    public function testOlderRunWinsATie(): void
    {
        $older = $this->makeRun('nemesis', 20);
        $this->clock->advance(60);
        $this->makeRun('robinson', 20);

        self::assertSame($older, $this->lease($this->agent('attic-laptop'), 10)->jobs[0]->run);
    }

    public function testAClientThatDoesNotMeetTheRequirementsGetsNothing(): void
    {
        $this->makeRun('nemesis', 20);

        self::assertSame([], $this->leaseIds($this->agent('old-php', [], ['php_version' => '8.3.9']), 10));
        self::assertSame([], $this->leaseIds($this->agent('no-mbstring', [], ['php_extensions' => ['mysqli']]), 10));
        self::assertSame([], $this->leaseIds($this->agent('no-mysql', [], ['mysql_version' => null]), 10));
        self::assertSame([], $this->leaseIds($this->agent('mysql-8.0', [], ['mysql_version' => '8.0.40']), 10));
        self::assertCount(10, $this->leaseIds($this->agent('fine', [], ['php_version' => '8.5.0', 'php_extensions' => ['MySQLi', 'mbstring', 'pcntl']]), 10));
    }

    public function testACodeWithoutBundlesIsNotLeased(): void
    {
        $this->bundledProject('nemesis', [], bundled: false);
        $this->makeRun('nemesis', 20);

        self::assertSame([], $this->leaseIds($this->agent('attic-laptop'), 10));
    }

    public function testPausedDoneAndStoppedRunsAreNotLeased(): void
    {
        $paused = $this->makeRun('nemesis', 10);
        $this->runs->setStatus($paused, RunStatus::Paused);
        $done = $this->makeRun('robinson', 10);
        $this->runs->setStatus($done, RunStatus::Done);
        $stopped = $this->makeRun('bomb', 10);
        $this->runs->setStatus($stopped, RunStatus::Stopped);

        self::assertSame([], $this->leaseIds($this->agent('attic-laptop'), 30));
    }

    public function testNothingForAPausedClientAZeroWantOrZeroWorkers(): void
    {
        $this->makeRun('nemesis', 20);

        self::assertSame([], $this->leaseIds($this->agent('paused', ['paused' => true]), 10));
        self::assertSame([], $this->leaseIds($this->agent('wants-none'), 0));
        self::assertSame([], $this->leaseIds($this->agent('no-workers', ['max_workers' => 0]), 10));
        self::assertSame(JobState::Pending, $this->job(1)->state);
    }

    public function testPrefetchMayExceedTwoBatchesPerWorker(): void
    {
        $this->makeRun('nemesis', 500);

        self::assertCount(500, $this->leaseIds($this->agent('three', ['max_workers' => 3]), 500));
        self::assertSame([], $this->leaseIds($this->agent('auto'), 0));
    }

    /** 2026-12-25: dell and msi took all 3500 games in 3 s, for their hour of buffer; lenovo got none. */
    public function testNoClientTakesAWholeRunFromTheOthers(): void
    {
        $this->makeRun('robinson', 3500);
        $dell = $this->agent('dell', [], ['threads' => 8]);
        $msi = $this->agent('msi', [], ['threads' => 12]);
        $lenovo = $this->agent('lenovo', [], ['threads' => 4]);

        // Shares by workers × 2 a minute: 32, 48 and 16 of 96; half of each goes out at first
        self::assertCount(584, $this->leaseIds($dell, 1920));
        self::assertCount(875, $this->leaseIds($msi, 2880));
        self::assertCount(292, $this->leaseIds($lenovo, 960));
        self::assertSame([], $this->leaseIds($dell, 1336), 'nothing more until some are played');
    }

    /** The whole run, with first guesses of the speeds that are 2 to 4 times too high */
    public function testClientsOfDifferentSpeedsFinishARunTogether(): void
    {
        $run = $this->makeRun('robinson', 3500);
        $clients = new Clients($this->store);
        $perMinute = ['dell' => 13, 'msi' => 22, 'lenovo' => 4];
        $threadsOf = ['dell' => 8, 'msi' => 12, 'lenovo' => 4];
        $ids = [];
        foreach ($threadsOf as $name => $threads) {
            $ids[$name] = $this->agent($name, [], ['threads' => $threads])->id;
        }
        $held = array_fill_keys(array_keys($ids), []);
        $idleSince = [];
        $minute = 0;
        for (; $this->jobs->countsByState($run)['done'] < 3500; $minute++) {
            self::assertLessThan(120, $minute, 'the run never ends');
            foreach ($ids as $name => $id) {
                $clients->recordHeartbeat($id, $this->clock->now(), [], 'test');
                if ($minute === 1) { // the first games are in: how long each took
                    $this->timed($this->getClient($id), 'robinson', 2 * $threadsOf[$name] * 60 / $perMinute[$name]);
                }
                $held[$name] = [...$held[$name], ...$this->leaseIds($this->getClient($id), max(0, ($minute === 0 ? 48 : $perMinute[$name]) * 60 - count($held[$name])))];
                if ($held[$name] === []) {
                    $idleSince[$name] ??= $minute;
                }
            }
            $this->clock->advance(60);
            foreach ($ids as $name => $id) {
                $this->jobs->setState(array_splice($held[$name], 0, $perMinute[$name]), JobState::Done, $this->clock->now());
            }
        }

        // 3500 games at 39 a minute are 90 minutes at best
        self::assertLessThanOrEqual(95, $minute);
        foreach ($idleSince as $name => $since) {
            self::assertGreaterThanOrEqual($minute - 5, $since, "{$name} ran out of games long before the run ended");
        }
    }

    public function testAClientMayAlwaysHoldAGamePerWorkerOrHalfAMinuteOfWork(): void
    {
        $this->makeRun('nemesis', 100);
        $clients = new Clients($this->store);
        $slow = $this->agent('slow', ['max_workers' => 6]);
        $quick = $this->agent('quick', ['max_workers' => 1]);
        $this->agent('huge', ['max_workers' => 1000]);
        $this->timed($slow, 'nemesis', 36000); // next to the others', its share is nothing
        $this->timed($quick, 'nemesis', 2); // 30 a minute
        $this->timed($this->getClient($quick->id + 1), 'nemesis', 60); // the third: 1000 a minute

        self::assertCount(6, $this->leaseIds($this->getClient($slow->id), 100), 'a game per worker, its share being 0');
        self::assertCount(15, $this->leaseIds($this->getClient($quick->id), 100), '30 s of its 30 a minute');
    }

    public function testOnlyClientsThatCouldPlayTheRunLimitEachOther(): void
    {
        (new Meta($this->store))->set(Ticker::STARTED_KEY, '2026-12-05T10:00:00Z');
        $clients = new Clients($this->store);
        $lost = $this->agent('lost');
        $stopped = $this->agent('stopped');
        $this->agent('paused', ['paused' => true]);
        $this->agent('no-workers', ['max_workers' => 0]);
        $this->agent('other-project', ['projects' => ['robinson']]);
        $this->agent('old-php', [], ['php_version' => '8.3.9']);
        $clients->recordHeartbeat($lost->id, $this->clock->now(), [], 'test');
        $this->clock->advance(61);
        $clients->recordHeartbeat($stopped->id, $this->clock->now(), ['goodbye' => ['reason' => 'shutdown']], 'test');
        foreach ([$this->agent('laptop')->id, $this->agent('abroad')->id] as $id) {
            $clients->recordHeartbeat($id, $this->clock->now(), [], 'test');
        }
        $laptop = $clients->byName('laptop') ?? throw new \LogicException();
        $this->makeRun('nemesis', 1000, ['clients' => ['laptop', 'lost', 'stopped', 'paused', 'no-workers', 'other-project', 'old-php']]);

        self::assertCount(1000, $this->leaseIds($laptop, 1000), 'nobody else could play it');

        $this->makeRun('nemesis', 1000);
        self::assertCount(250, $this->leaseIds($laptop, 1000), 'half of its half: abroad could play it too');
    }

    public function testWhatARunCannotGiveGoesToTheNextOne(): void
    {
        $high = $this->makeRun('nemesis', 200, ['priority' => 5]);
        $low = $this->makeRun('robinson', 200);
        $laptop = $this->agent('laptop', ['max_workers' => 1]);
        $this->agent('abroad', ['max_workers' => 1]);

        $counts = array_count_values(array_map(static fn($j): string => $j->run, $this->lease($laptop, 80)->jobs));

        self::assertSame([$high => 50, $low => 30], $counts);
    }

    public function testOfflineHoursLeaseIsCappedToTheClientsFleetRateShare(): void
    {
        $run = $this->makeRun('nemesis', 100, ['offlineHours' => 8.0]);
        $laptop = $this->agent('attic-laptop', ['max_workers' => 1]);
        $abroad = $this->agent('abroad', ['max_workers' => 3]);

        self::assertSame(range(1, 25), $this->leaseIds($laptop, 10));
        self::assertSame(range(26, 100), $this->leaseIds($abroad, 10));
        self::assertSame([], $this->leaseIds($laptop, 100));
        self::assertSame(RunStatus::Running, $this->runStatus($run));
    }

    public function testOfflineHoursShareGoesByHowLongGamesTook(): void
    {
        $this->makeRun('nemesis', 100, ['offlineHours' => 8.0]);
        $slower = $this->agent('slow', ['max_workers' => 2]);
        $faster = $this->agent('fast', ['max_workers' => 1]);
        $this->timed($slower, 'nemesis', 120); // 1 a minute
        $this->timed($faster, 'nemesis', 15); // 4 a minute

        self::assertSame(range(1, 20), $this->leaseIds($this->getClient($slower->id), 10));
        self::assertSame(range(21, 100), $this->leaseIds($this->getClient($faster->id), 10));
    }

    /** Bang, 2026-12-26: what a client says it did in the last 10 min counted its idle time, and no history counted as fast */
    public function testTheHeartbeatsRateDoesNotDecideTheShares(): void
    {
        $this->makeRun('nemesis', 400);
        $idle = $this->agent('oracle', ['max_workers' => 8]);
        $slow = $this->agent('lenovo', ['max_workers' => 8]);
        $this->timed($idle, 'nemesis', 20);
        $this->timed($slow, 'nemesis', 60);
        (new Clients($this->store))->recordHeartbeat($idle->id, $this->clock->now(), ['rate_per_min' => 1.5], 'test');

        self::assertCount(150, $this->leaseIds($this->getClient($idle->id), 1000), 'half of its three quarters');
        self::assertCount(50, $this->leaseIds($this->getClient($slow->id), 1000), 'half of its quarter');
    }

    public function testUntilAllOfThemHaveFinishedAGameTheyCountByTheirWorkers(): void
    {
        $this->makeRun('nemesis', 400);
        $known = $this->agent('known', ['max_workers' => 4]);
        $new = $this->agent('new', ['max_workers' => 12]);
        $this->timed($known, 'nemesis', 10);

        self::assertCount(50, $this->leaseIds($this->getClient($known->id), 1000), 'half of its quarter');
    }

    /** The memory guard may run fewer workers than the settings allow */
    public function testASpeedGoesByTheWorkersRunningWhileMoreGamesWait(): void
    {
        $client = $this->agent('dell', ['max_workers' => 16]);
        $clients = new Clients($this->store);
        $beat = function (int $workers, int $held) use ($clients, $client): int {
            $clients->recordHeartbeat($client->id, $this->clock->now(), ['metrics' => ['workers' => $workers], 'held' => array_fill(0, $held, 1)], 'test');

            return Speeds::workers($this->getClient($client->id));
        };

        self::assertSame(11, $beat(11, 26));
        self::assertSame(16, $beat(2, 2), 'it has no more to run');
        self::assertSame(16, $beat(0, 5), 'preparing its code');
    }

    /**
     * Two workers each. `slow` holds all the games of the run, and takes three times as long over one as `fast`.
     *
     * @param list<int> $playing what the slow one's workers are at
     * @return array{Client, Client} slow, fast
     */
    private function allHeldBySlow(int $games, array $playing = [1, 2]): array
    {
        $this->makeRun('nemesis', $games);
        $slow = $this->agent('slow', ['max_workers' => 2]);
        $fast = $this->agent('fast', ['max_workers' => 2]);
        self::assertCount($games, $this->jobs->pendingIds('nemesis/20261205-120000', $games));
        $this->jobs->lease(range(1, $games), $slow->id, $this->clock->now()->modify('+300 seconds'), $this->clock->now());
        (new Clients($this->store))->recordHeartbeat($slow->id, $this->clock->now(), [
            'running' => array_map(static fn(int $job): array => ['job' => $job], $playing),
        ], 'test');
        $this->timed($slow, 'nemesis', 90);
        $this->timed($fast, 'nemesis', 30);

        return [$this->getClient($slow->id), $this->getClient($fast->id)];
    }

    /** @return list<?array<string, mixed>> */
    private function cancelled(Client $client): array
    {
        return array_map(static fn($c): ?array => $c->args, (new Commands($this->store))->recent($client->id, 10));
    }

    public function testAFreeClientTakesFromTheOneThatWouldFinishLast(): void
    {
        [$slow, $fast] = $this->allHeldBySlow(40);

        self::assertSame(range(11, 40), $this->leaseIds($fast, 5), 'three times as fast, so three quarters');

        self::assertSame([['jobs' => range(11, 40)]], $this->cancelled($slow));
        self::assertSame([$fast->id, JobState::Leased, 2], [$this->job(40)->clientId, $this->job(40)->state, $this->job(40)->attempt]);
        self::assertSame([], $this->leaseIds($fast, 5), 'it has its workers busy');
        self::assertSame([], $this->leaseIds($slow, 5), 'and both finish together, so nothing goes back');
    }

    public function testTheGamesBeingPlayedStayWhereTheyAre(): void
    {
        [$slow, $fast] = $this->allHeldBySlow(8, [3, 8]);

        self::assertSame([2, 4, 5, 6, 7], array_slice($this->leaseIds($fast, 5), -5));
        self::assertSame(JobState::Leased, $this->job(8)->state);
        self::assertSame($slow->id, $this->job(8)->clientId);
    }

    /** Its worker starts the game it is at again, so a small gain isn't worth it */
    public function testNothingMovesUnlessTheHolderWouldFinishAGameSooner(): void
    {
        [, $fast] = $this->allHeldBySlow(2, []);

        self::assertSame([], $this->leaseIds($fast, 5), '1 of its 2 would be moved, under its 2 workers');
    }

    public function testNothingIsTakenByOneThatWantsNothingOrWhileGamesArePending(): void
    {
        [$slow, $fast] = $this->allHeldBySlow(40);

        self::assertSame([], $this->leaseIds($fast, 0));
        $clients = new Clients($this->store);
        $clients->recordHeartbeat($fast->id, $this->clock->now(), ['state' => 'draining'], 'test');
        self::assertSame([], $this->leaseIds($this->getClient($fast->id), 5), 'one that takes nothing new');
        $clients->recordHeartbeat($fast->id, $this->clock->now(), [], 'test');
        (new Clients($this->store))->recordHeartbeat($slow->id, $this->clock->now(), ['state' => 'draining'], 'test');
        self::assertSame([], $this->leaseIds($fast, 5), 'a draining one keeps what it has');

        $waiting = $this->makeRun('nemesis', 1000);
        self::assertSame($waiting, $this->lease($fast, 5)->jobs[0]->run, 'pending games come first');
        self::assertSame([], $this->cancelled($slow));
    }

    public function testNothingIsTakenFromARunWithOfflineHoursOrByOneThatMayNotPlayIt(): void
    {
        $this->makeRun('nemesis', 40, ['offlineHours' => 8.0]);
        $this->makeRun('robinson', 40, ['clients' => ['slow']]);
        $slow = $this->agent('slow');
        $fast = $this->agent('fast');
        $this->jobs->lease(range(1, 80), $slow->id, $this->clock->now()->modify('+300 seconds'), $this->clock->now());

        self::assertSame([], $this->leaseIds($fast, 5));
        self::assertSame([], $this->cancelled($slow));
    }

    public function testZeroOrdinaryWantStillChecksOfflineHoursDemand(): void
    {
        $this->makeRun('nemesis', 100, ['offlineHours' => 8.0]);
        $client = $this->agent('overnight', ['max_workers' => 1]);

        self::assertCount(100, $this->leaseIds($client, 0));
    }

    public function testAFullClientIsToppedUpForOfflineRunsOnly(): void
    {
        $this->makeRun('robinson', 100, ['priority' => 5]);
        $offline = $this->makeRun('nemesis', 100, ['offlineHours' => 8.0]);

        $runs = array_map(static fn($j): string => $j->run, $this->lease($this->agent('overnight', ['max_workers' => 1]), 0)->jobs);

        self::assertSame([$offline => 100], array_count_values($runs));
    }

    public function testAutoWorkersWithoutThreadsInfoIsTwo(): void
    {
        $this->makeRun('nemesis', 100);

        self::assertCount(100, $this->leaseIds($this->agent('unknown', [], ['threads' => null]), 100));
    }

    public function testBatchSizeOverrideReplacesTheManifests(): void
    {
        $this->makeRun('nemesis', 100);
        $this->makeRun('robinson', 100);
        $client = $this->agent('small', ['max_workers' => 1, 'batch_size_override' => 3]);

        $reply = $this->lease($client, 6);

        // A six-job request is split in whole batches, one per run (fair share).
        self::assertSame([1, 2, 3, 101, 102, 103], array_map(static fn($j): int => $j->job, $reply->jobs));
        self::assertSame([3], array_values(array_unique(array_map(static fn($j): int => $j->batchSize, $reply->jobs))));
    }

    public function testAPartialLastBatchStillCounts(): void
    {
        $this->makeRun('nemesis', 100);

        self::assertSame(range(1, 15), $this->leaseIds($this->agent('one', ['max_workers' => 1]), 15));
    }

    public function testProjectsReadyIsAccepted(): void
    {
        $this->makeRun('nemesis', 10);
        $reply = $this->scheduler->lease($this->agent('attic-laptop'), new LeaseRequest(10, [new ProjectCode('nemesis', '0123456789')]));

        self::assertCount(10, $reply->jobs);
        self::assertArrayHasKey('nemesis/0123456789', $reply->bundles, 'bundles always come along');
    }

    public function testBadClientSettingsAreTheServersFault(): void
    {
        $this->makeRun('nemesis', 10);
        $client = $this->agent('broken');
        (new Clients($this->store))->setSettings($client->id, ['paused' => 'no']);

        $this->expectException(StoreException::class);
        $this->expectExceptionMessage('clients.settings of broken');
        $this->lease($this->getClient($client->id), 10);
    }

    public function testALeaseThatChangesFewerRowsThanChosenRollsBack(): void
    {
        $this->makeRun('nemesis', 20);
        // Stands in for another writer: job 5's update silently does nothing
        $this->store->script('CREATE TRIGGER skip_5 BEFORE UPDATE ON jobs WHEN OLD.id = 5 BEGIN SELECT RAISE(IGNORE); END');

        try {
            $this->lease($this->agent('attic-laptop'), 20);
            self::fail('expected a StoreException');
        } catch (StoreException $e) {
            self::assertStringContainsString('chose 10 pending jobs, 9 changed', $e->getMessage());
        }
        self::assertSame(['pending' => 20, 'leased' => 0, 'done' => 0, 'error' => 0, 'cancelled' => 0], $this->jobs->countsByState('nemesis/20261205-120000'));
    }

    public function testExpiredLeasesGoBackToPendingWithTheirAttempt(): void
    {
        $run = $this->makeRun('nemesis', 20);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 20);
        $serverStart = Time::parse('2026-12-05T11:00:00Z');

        $this->clock->advance(Scheduler::LEASE_S);
        self::assertSame([], $this->scheduler->expireLeases($serverStart), 'not before lease_until has passed');
        $this->jobs->extendLeases($laptop->id, [1, 2], $this->clock->now()->modify('+5 minutes'));

        $this->clock->advance(1);
        $expired = $this->scheduler->expireLeases($serverStart);

        self::assertSame(range(3, 20), $expired);
        $job = $this->job(3);
        self::assertSame([JobState::Pending, 1, null, $laptop->id], [$job->state, $job->attempt, $job->leaseUntil, $job->clientId]);
        self::assertSame(JobState::Leased, $this->job(1)->state, 'held jobs were extended');
        self::assertSame(RunStatus::Running, $this->runStatus($run));

        $abroad = $this->agent('abroad');
        self::assertSame(range(3, 12), $this->leaseIds($abroad, 10));
        self::assertSame(2, $this->job(3)->attempt);
    }

    public function testNoLeaseExpiresInTheServersFirstTwoMinutes(): void
    {
        $this->makeRun('nemesis', 5);
        $this->leaseIds($this->agent('attic-laptop'), 5);
        $this->clock->advance(3600); // the Mac slept for an hour
        $start = $this->clock->now();

        $this->clock->advance(Scheduler::START_GRACE_S - 1);
        self::assertSame([], $this->scheduler->expireLeases($start));
        self::assertSame(JobState::Leased, $this->job(1)->state);

        $this->clock->advance(1);
        self::assertSame(range(1, 5), $this->scheduler->expireLeases($start));
    }

    public function testAnExpiredLeaseOfAStoppingRunIsCancelledAndTheRunStops(): void
    {
        $run = $this->makeRun('nemesis', 10);
        $this->leaseIds($this->agent('attic-laptop'), 5);
        $this->lifecycle->stop($run, $this->clock->now());
        self::assertSame(RunStatus::Stopping, $this->runStatus($run));

        $this->clock->advance(Scheduler::LEASE_S + 1);
        $this->scheduler->expireLeases(Time::parse('2026-12-05T00:00:00Z'));

        self::assertSame(JobState::Cancelled, $this->job(1)->state);
        self::assertSame(RunStatus::Stopped, $this->runStatus($run));
    }
}
