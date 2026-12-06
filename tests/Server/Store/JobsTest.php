<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;

final class JobsTest extends StoreTestCase
{
    /** @return \Generator<array{name: string, data: list<mixed>, seed: int}> */
    private static function games(int $from, int $to): \Generator
    {
        foreach (range($from, $to) as $seed) {
            foreach ([2, 3, 4, 5] as $players) {
                yield ['name' => "{$players}p coop, seed {$seed}", 'data' => [$players, 'coop', $seed], 'seed' => $seed];
            }
        }
    }

    public function testInsertManyKeepsOrderAndChunks(): void
    {
        $runId = $this->newRun();
        $jobs = new Jobs($this->store);
        // 1003 rows: two full chunks of 500 and a remainder
        $games = iterator_to_array(self::games(1, 251), false);
        $games[] = ['name' => 'x, seed 999', 'data' => ['x'], 'seed' => 999];
        $games[] = ['name' => 'y, seed 1000', 'data' => [], 'seed' => 1000];
        $games[] = ['name' => 'z/é, seed 1001', 'data' => ['a/b', 'é'], 'seed' => 1001];
        self::assertSame(1007, $jobs->insertMany($runId, $games));

        $first = $jobs->get(1);
        self::assertNotNull($first);
        self::assertSame([$runId, '2p coop, seed 1', [2, 'coop', 1], 1, JobState::Pending, null, 0, null, null, null], [
            $first->runId, $first->name, $first->data, $first->seed, $first->state, $first->clientId, $first->attempt,
            $first->leaseUntil, $first->startedAt, $first->finishedAt,
        ]);
        self::assertSame(['z/é, seed 1001', ['a/b', 'é']], [$jobs->get(1007)?->name, $jobs->get(1007)?->data]);
        self::assertSame('["a/b","é"]', $this->store->value('SELECT data FROM jobs WHERE id = 1007'));
        self::assertSame([], $jobs->get(1006)?->data);
        self::assertNull($jobs->get(1008));
        self::assertSame(range(1, 5), $jobs->pendingIds($runId, 5));
        self::assertSame(0, $jobs->insertMany($runId, []));
    }

    public function testInsertManyIsAllOrNothing(): void
    {
        $runId = $this->newRun();
        $games = iterator_to_array(self::games(1, 150), false);
        $games[] = ['name' => 'bad', 'data' => [NAN], 'seed' => 1];
        try {
            (new Jobs($this->store))->insertMany($runId, $games);
            self::fail('no exception');
        } catch (\JsonException $e) {
            self::assertStringContainsString('job data of bad', $e->getMessage());
        }
        self::assertSame(0, $this->store->value('SELECT COUNT(*) FROM jobs'));
    }

    /** The run-creation path (PLAN.md B1): 5000 seeds × 5 setups, in one transaction. */
    public function testInsertsTwentyFiveThousandJobsUnderTwoSeconds(): void
    {
        $runId = $this->newRun();
        $games = (function (): \Generator {
            foreach (range(1, 5000) as $seed) {
                foreach (['1p', '2p', '3p coop', '4p', '5p coop'] as $i => $setup) {
                    yield ['name' => "{$setup}, seed {$seed}", 'data' => [$i + 1, $setup, $seed], 'seed' => $seed];
                }
            }
        })();
        $start = hrtime(true);
        $count = (new Jobs($this->store))->insertMany($runId, $games);
        $seconds = (hrtime(true) - $start) / 1e9;

        self::assertSame(25_000, $count);
        self::assertSame(25_000, $this->store->value('SELECT COUNT(*) FROM jobs WHERE run_id = ?', [$runId]));
        self::assertLessThan(2.0, $seconds, sprintf('25,000 jobs took %.2f s', $seconds));
    }

    public function testTheSameOnAFileDatabase(): void
    {
        $dir = sys_get_temp_dir() . '/botfarm-jobs-test-' . bin2hex(random_bytes(4));
        try {
            $this->store = \Botfarm\Server\Store\Store::open("{$dir}/state.db");
            (new \Botfarm\Server\Store\Migrator($this->store, $this->clock))->migrate();
            $this->testInsertsTwentyFiveThousandJobsUnderTwoSeconds();
        } finally {
            exec('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function testLeaseExtendExpireAndState(): void
    {
        $runId = $this->newRun();
        $laptop = $this->client('attic-laptop');
        $mac = $this->client('mac');
        $jobs = new Jobs($this->store);
        $jobs->insertMany($runId, self::games(1, 2)); // 8 jobs

        $now = $this->clock->now();
        $until = $now->modify('+5 minutes');
        self::assertSame(3, $jobs->lease([1, 2, 3], $laptop, $until, $now));
        // Only pending jobs change: 3 is taken already
        self::assertSame(1, $jobs->lease([3, 4], $mac, $until, $now));
        self::assertSame(0, $jobs->lease([], $mac, $until, $now));
        self::assertSame([5, 6], $jobs->pendingIds($runId, 2));

        $job = $jobs->get(3);
        self::assertNotNull($job);
        self::assertSame([JobState::Leased, $laptop, 1, '2026-12-05T12:05:00Z', '2026-12-05T12:00:00Z'], [
            $job->state, $job->clientId, $job->attempt, Time::format($job->leaseUntil ?? $now), Time::format($job->startedAt ?? $until),
        ]);

        // The laptop holds 1 and 2 (and names 4, which is the Mac's)
        $later = $now->modify('+10 minutes');
        self::assertSame(2, $jobs->extendLeases($laptop, [1, 2, 4], $later));
        self::assertSame(0, $jobs->extendLeases($laptop, [], $later));
        self::assertSame([3, 4], $jobs->expiredLeaseIds($now->modify('+6 minutes')));
        self::assertSame([], $jobs->expiredLeaseIds($now->modify('+5 minutes')));

        self::assertSame(2, $jobs->setState([3, 4], JobState::Pending));
        self::assertSame(1, $jobs->setState([1], JobState::Done, $later));
        self::assertSame(0, $jobs->setState([], JobState::Done));
        $done = $jobs->get(1);
        self::assertNotNull($done);
        self::assertSame([JobState::Done, null, $laptop, 1], [$done->state, $done->leaseUntil, $done->clientId, $done->attempt]);
        self::assertSame('2026-12-05T12:10:00Z', Time::format($done->finishedAt ?? $now));

        // A re-lease counts the attempt again
        self::assertSame(1, $jobs->lease([3], $mac, $until, $now));
        self::assertSame(2, $jobs->get(3)?->attempt);

        self::assertSame(['pending' => 4, 'leased' => 2, 'done' => 1, 'error' => 0, 'cancelled' => 1], (function () use ($jobs, $runId): array {
            $jobs->setState([8], JobState::Cancelled);

            return $jobs->countsByState($runId);
        })());
        self::assertSame(['pending' => 0, 'leased' => 0, 'done' => 0, 'error' => 0, 'cancelled' => 0], $jobs->countsByState('none/20260101-000000'));

        self::assertSame([1, 3], array_map(fn($j) => $j->id, $jobs->byIds([3, 1, 99])));
        self::assertSame([], $jobs->byIds([]));
    }

    public function testPlayedSeedsAreThoseOfTheProjectsJobsExceptCancelledOnes(): void
    {
        $jobs = new Jobs($this->store);
        $runId = $this->newRun();
        $otherRun = $this->newRun('robinson');
        $jobs->insertMany($runId, [
            ['name' => 'a', 'data' => [], 'seed' => 3],
            ['name' => 'b', 'data' => [], 'seed' => 1],
            ['name' => 'c', 'data' => [], 'seed' => 3],
            ['name' => 'd', 'data' => [], 'seed' => 2],
            ['name' => 'e', 'data' => [], 'seed' => 5],
        ]);
        $jobs->insertMany($otherRun, [['name' => 'x', 'data' => [], 'seed' => 4]]);
        $jobs->setState([4], JobState::Cancelled, $this->clock->now()); // seed 2: never played
        $jobs->setState([5], JobState::Error, $this->clock->now());     // seed 5: tried

        $nemesis = (int) $this->store->value('SELECT id FROM projects WHERE name = ?', ['nemesis']);
        self::assertSame([1, 3, 5], $jobs->playedSeeds($nemesis));
        self::assertSame([], $jobs->playedSeeds(999));
    }
}
