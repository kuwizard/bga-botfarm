<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Workers;

use Botfarm\Common\Json;
use Botfarm\Agent\Workers\Pool;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\LeasedJob;
use Botfarm\Common\Protocol\ProjectCode;
use Botfarm\Tests\Agent\FakeRuntime;
use PHPUnit\Framework\Attributes\DataProvider;

final class PoolTest extends WorkerTestCase
{
    public function testABatchIsPlayedAndItsResultsGoToTheOutbox(): void
    {
        $dir = $this->hold([self::job(1, attempt: 2), self::job(2, 'fail'), self::job(3)]);

        $this->until(fn() => $this->pool->held() === []);

        self::assertSame([1 => 'pass', 2 => 'fail', 3 => 'pass'], $this->results());
        $first = $this->resultOf(1);
        self::assertSame([2, 12.5, 42.0, 7, '2026-12-06T10:00:00Z'], [$first->attempt, $first->peakMb, $first->rssMb, $first->durationMs, $first->finishedAt]);
        self::assertSame(
            ['BOT_RUN' => '20261206-100000', 'BOT_CODE' => self::CODE, 'HARNESS_DB_SCHEMA' => 'bga_bot', 'HARNESS_TRACE' => '0', 'BOT_CANT_LOSE' => '0.5', 'BOTFARM_CLIENT' => 'attic'],
            $first->entry['env'] ?? null,
        );
        self::assertSame($dir, $first->entry['cwd'] ?? null);
        self::assertSame('LogicException', $this->resultOf(2)->failure?->class);
        // What the server will read
        JobResult::fromArray($this->resultOf(2)->toArray());
        $this->until(fn() => $this->pool->pids() === []);
        self::assertSame([], glob("{$this->dir}/batches/*"), 'the batch files are removed');
        self::assertCount(1, $this->files('logs/*.log'), 'one process for the batch');
    }

    public function testJobsAreCutIntoBatchesAndNoMoreWorkersThanTheTargetRun(): void
    {
        $jobs = [];
        for ($i = 1; $i <= 5; $i++) {
            $jobs[] = self::job($i, 'hang', batchSize: 2);
        }
        $this->hold($jobs);
        $this->tick(2);

        self::assertCount(2, $this->pool->pids());
        self::assertSame([5, 1, 2, 3, 4], $this->pool->held(), 'the queued one, then the batches');
    }

    /** @return iterable<string, array{int, int, list<int>}> games held, workers, the sizes of the batches started */
    public static function shares(): iterable
    {
        yield 'fewer games than workers: one each' => [3, 5, [1, 1, 1]];
        yield 'one more game than workers: still nobody idle' => [5, 4, [2, 1, 1, 1]];
        yield 'an even share, rounded up' => [10, 4, [3, 3, 2, 2]];
        yield 'just enough for full batches' => [20, 2, [10, 10]];
        yield 'plenty: full batches, the rest waits' => [35, 2, [10, 10]];
        yield 'one worker takes what a batch holds' => [12, 1, [10]];
    }

    /** @param list<int> $sizes */
    #[DataProvider('shares')]
    public function testTheGamesAreSharedOutSoThatNoWorkerIsIdle(int $games, int $workers, array $sizes): void
    {
        $this->hold(array_map(static fn(int $id): LeasedJob => self::job($id, 'hang'), range(1, $games)));

        $this->tick($workers);

        self::assertSame($sizes, $this->batchSizes());
    }

    /** The end of a big run: workers get free one at a time, and the first must not take all that is left. */
    public function testAWorkerThatGetsFreeLeavesGamesForTheBusyOnes(): void
    {
        $this->hold([self::job(1, 'hang', batchSize: 1), self::job(2, 'hang', batchSize: 1), self::job(3, 'hang', batchSize: 1)]);
        $this->tick(3);
        $this->pool->add(array_map(static fn(int $id): LeasedJob => self::job($id, 'hang'), range(4, 9)));

        $this->tick(4); // one free worker, 6 games waiting, 3 being played: 9 for 4 workers

        self::assertSame([1, 1, 1, 3], $this->batchSizes());
    }

    public function testGamesWhoseCodeIsNotReadyDoNotCount(): void
    {
        $this->hold([self::job(1, 'hang'), self::job(2, 'hang')]);
        $this->pool->add(array_map(static fn(int $id): LeasedJob => self::job($id, 'hang', code: '9999999999'), range(3, 20)));

        $this->tick(2);

        self::assertSame([1, 1], $this->batchSizes());
    }

    /** @return list<int> games given to each batch, in the order they started */
    private function batchSizes(): array
    {
        $files = $this->files('batches/*.jobs.jsonl');
        natsort($files);

        return array_map(static fn(string $f): int => count((array) file($f)), array_values($files));
    }

    public function testEachRunHasItsOwnBatches(): void
    {
        $this->hold([self::job(1, 'hang'), self::job(2, 'hang', run: 'nemesis/20261206-110000'), self::job(3, 'hang')]);

        $this->tick(2);

        self::assertCount(2, $this->pool->pids());
        self::assertSame([1, 3, 2], $this->pool->held());
    }

    private const string LATER = 'nemesis/20261206-110000';

    /**
     * Games 1 to 6 of one run, then 11 to 16 of a run leased later.
     *
     * @return iterable<string, array{int, int, float, float, list<int>}> workers, the later run's priority, both weights, the games started, in order
     */
    public static function turns(): iterable
    {
        yield 'the workers are split evenly' => [4, 0, 1.0, 1.0, [1, 11, 2, 12]];
        yield 'twice the weight, twice the workers' => [6, 0, 2.0, 1.0, [1, 11, 2, 12, 3, 4]];
        yield 'a higher priority goes first, whoever came first' => [3, 5, 1.0, 1.0, [11, 12, 13]];
        yield 'then the lower one gets the workers left over' => [8, 5, 1.0, 1.0, [11, 12, 13, 14, 15, 16, 1, 2]];
        yield 'no weight: only when nothing else is left' => [7, 0, 0.0, 1.0, [11, 12, 13, 14, 15, 16, 1]];
    }

    /** @param list<int> $started */
    #[DataProvider('turns')]
    public function testRunsShareTheWorkers(int $workers, int $priority, float $weight, float $laterWeight, array $started): void
    {
        $this->hold([
            ...array_map(static fn(int $id): LeasedJob => self::job($id, 'hang', batchSize: 1, weight: $weight), range(1, 6)),
            ...array_map(static fn(int $id): LeasedJob => self::job($id, 'hang', batchSize: 1, run: self::LATER, priority: $priority, weight: $laterWeight), range(11, 16)),
        ]);

        $this->tick($workers);

        self::assertSame($started, array_map(static fn($r): int => $r->job, $this->pool->running()));
    }

    /** What J2 showed: a run started while the agent held another's games waited for all of them. */
    public function testOneWorkerTakesTurnsBetweenRuns(): void
    {
        $this->hold(array_map(static fn(int $id): LeasedJob => self::job($id, batchSize: 1), range(1, 4)));
        $this->tick();
        $this->pool->add([self::job(11, batchSize: 1, run: self::LATER), self::job(12, batchSize: 1, run: self::LATER)]);

        $this->until(fn() => $this->pool->held() === []);

        self::assertSame([1, 11, 2, 12, 3, 4], array_map(static fn(JobResult $r): int => $r->job, $this->outbox->batch()));
    }

    /** A replay run (G4): its games have their own environments, and a process has one. */
    public function testEveryGameIsPlayedWithItsOwnEnvironment(): void
    {
        $this->hold([self::job(1, env: ['BOT_CANT_LOSE' => '1']), self::job(2, env: ['BOT_CANT_LOSE' => '0']), self::job(3, env: ['BOT_CANT_LOSE' => '1'])]);

        $this->until(fn() => $this->pool->held() === []);

        $played = [];
        foreach ([1, 2, 3] as $id) {
            $env = $this->resultOf($id)->entry['env'] ?? null;
            self::assertIsArray($env);
            $played[$id] = $env['BOT_CANT_LOSE'];
        }
        self::assertSame([1 => '1', 2 => '0', 3 => '1'], $played);
        self::assertCount(2, $this->files('logs/*.log'), 'the two alike shared a process');
    }

    public function testResultsArriveWhileTheWorkerStillRuns(): void
    {
        $this->hold([self::job(1), self::job(2, 'hang')]);
        $this->tick();
        $this->clock->advance(5);

        $this->until(fn() => $this->outbox->count() === 1);

        self::assertSame([2], $this->pool->held());
        [$running] = $this->pool->running();
        self::assertSame([2, $this->pool->pids()[0], 42.0, '2026-12-06T10:00:05Z'], [$running->job, $running->pid, $running->rssMb, $running->startedAt]);
        self::assertEquals([new ProjectCode('nemesis', self::CODE)], $this->pool->heldCodes());
    }

    public function testOnlyTheGameBeingPlayedIsBlamedForACrash(): void
    {
        $this->hold([self::job(1), self::job(2, 'crash', attempt: 3), self::job(3), self::job(4)]);

        $this->until(fn() => $this->pool->held() === []);

        self::assertSame([1 => 'pass', 2 => 'crash', 3 => 'pass', 4 => 'pass'], $this->results());
        $crash = $this->resultOf(2);
        self::assertSame(3, $crash->attempt);
        self::assertStringContainsString('exit code 255', (string) $crash->error?->text);
        self::assertStringContainsString("playing game 2\nboom", (string) $crash->error?->text);
        self::assertCount(2, $this->files('logs/*.log'), 'the rest got a new process');
        self::assertContains('worker_crash', $this->logged);
    }

    public function testAGameOverItsTimeIsKilledAndTheRestPlayedAgain(): void
    {
        $this->hold([self::job(1, 'hang'), self::job(2)]);
        $this->untilLogged('playing game 1');
        $this->clock->advance(59);
        $this->tick();
        self::assertContains(1, $this->pool->held());
        self::assertNotContains('job_timeout', $this->logged);

        $this->clock->advance(1);
        $this->until(fn() => $this->pool->held() === []);

        self::assertSame([1 => 'timeout', 2 => 'pass'], $this->results());
        self::assertStringStartsWith('No result after 60 s', (string) $this->resultOf(1)->error?->text);
    }

    public function testAWorkerThatIgnoresSigtermIsKilled(): void
    {
        $this->hold([self::job(1, 'stubborn')]);
        $this->untilLogged('ignoring SIGTERM');
        $this->clock->advance(60);
        $this->tick();
        usleep(50_000);
        $this->tick();
        self::assertSame([1], $this->pool->held(), 'still there');

        $this->clock->advance(Pool::KILL_AFTER_S);
        $this->until(fn() => $this->pool->held() === []);

        self::assertSame([1 => 'timeout'], $this->results());
    }

    public function testCancellingAQueuedJobAndARunningOne(): void
    {
        $this->hold([self::job(1, 'hang', batchSize: 2), self::job(2, batchSize: 2), self::job(3, batchSize: 2)]);
        $this->tick(1);
        $this->untilLogged('playing game 1', 1);

        $this->pool->cancel([3, 99]);
        self::assertSame([3 => 'cancelled'], $this->results());

        $this->pool->cancel([1]);
        $this->pool->cancel([1]); // a repeat changes nothing
        $this->until(fn() => $this->pool->held() === [], 1);

        self::assertSame([1 => 'cancelled', 2 => 'pass', 3 => 'cancelled'], $this->results(), 'the other game of the batch is played');
    }

    /** 2026-12-25: rate.json was written once per cancelled job, and 1506 of them made `msi` look lost. */
    public function testGamesThatWereNeverPlayedDoNotCountInTheRate(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->hold([self::job(1, 'hang', batchSize: 1), self::job(2), self::job(3)]);
        $this->tick(1);
        $this->untilLogged('playing game 1', 1);
        $this->pool->cancel([1, 2, 3]);
        $this->until(fn() => $this->pool->held() === [], 1);
        $this->pool->add([self::job(4, code: '9999999999'), self::job(5, code: '9999999999')]);
        $this->pool->setupFailed('nemesis', '9999999999', 'no space');
        $this->pool->add([self::job(6), self::job(7)]);
        $this->pool->pauseForMemory();

        $results = $this->results();
        ksort($results);
        self::assertSame([1 => 'cancelled', 2 => 'cancelled', 3 => 'cancelled', 4 => 'setup', 5 => 'setup', 6 => 'memory', 7 => 'memory'], $results);
        self::assertSame(8.0, $this->pool->ratePerMinute($now, 8.0), 'nothing measured');
        self::assertFileDoesNotExist("{$this->dir}/rate.json");
    }

    public function testJobsWaitUntilTheirCodeIsPrepared(): void
    {
        $this->pool->add([self::job(1)]);
        $this->tick();
        self::assertSame([], $this->pool->pids());
        self::assertSame([1], $this->pool->held());

        $this->pool->setupFailed('nemesis', self::CODE, 'no space');

        self::assertSame([1 => 'setup'], $this->results());
        self::assertSame('no space', $this->resultOf(1)->error?->text);
        self::assertSame([], $this->pool->held());
    }

    public function testAManifestWithoutAWorkerIsASetupError(): void
    {
        foreach (['{"bot": {}}', '{not json', '{"bot": {"worker": ["php", 1], "schema_prefix": "p"}}'] as $n => $manifest) {
            $this->pool->add([self::job($n + 1)]);
            $this->pool->prepared('nemesis', self::CODE, $this->workspace($manifest, "bad{$n}"));
        }
        $this->pool->add([self::job(4)]);
        $this->pool->prepared('nemesis', self::CODE, "{$this->dir}/nowhere");

        self::assertSame([1 => 'setup', 2 => 'setup', 3 => 'setup', 4 => 'setup'], $this->results());
    }

    public function testAWorkerThatCannotStartIsASetupError(): void
    {
        $manifest = self::manifest();
        $manifest['bot']['worker'] = ['/no/such/program'];
        $this->pool->add([self::job(1)]);
        $this->pool->prepared('nemesis', self::CODE, $this->workspace($manifest));

        $this->tick();

        self::assertSame([1 => 'setup'], $this->results());
        self::assertStringContainsString('Cannot start /no/such/program', (string) $this->resultOf(1)->error?->text);
        self::assertContains('worker_start_failed', $this->logged);
    }

    public function testASpoolThatCannotBeWrittenIsASetupError(): void
    {
        $this->hold([self::job(1)]);
        $this->system->ensureDirFails = true;
        $this->tick();
        $this->system->ensureDirFails = false;
        rmdir("{$this->dir}/batches");
        $this->pool->add([self::job(2)]);
        $this->pool->prepared('nemesis', self::CODE, "{$this->dir}/workspace");
        $this->tick();

        self::assertSame([1 => 'setup', 2 => 'setup'], $this->results());
        self::assertStringContainsString('Cannot create', (string) $this->resultOf(1)->error?->text);
        self::assertStringContainsString('Cannot write', (string) $this->resultOf(2)->error?->text);
    }

    public function testBadLinesAreSkipped(): void
    {
        $this->hold([self::job(1, 'junk')]);

        $this->until(fn() => $this->pool->held() === []);

        self::assertSame([1 => 'pass'], $this->results());
        self::assertSame(['bad_result_line', 'bad_result_line'], $this->logged);
    }

    public function testNothingStartsWithoutMysqlOrWhileStopping(): void
    {
        $this->hold([self::job(1)]);

        $this->pool->tick(4, false, static fn(): bool => false);
        $this->pool->tick(4, true, static fn(): bool => true);

        self::assertSame([], $this->pool->pids());
    }

    public function testAWorkerThatDiesWhileTheAgentStopsIsNoCrash(): void
    {
        $this->hold([self::job(1, 'crash')]);
        $this->tick();
        for ($i = 0; $i < 100; $i++) {
            usleep(10_000);
            $this->pool->tick(4, true, static fn(): bool => true);
        }

        self::assertSame([], $this->results());
        self::assertSame([1], $this->pool->held());
    }

    public function testAJobLeasedAgainTakesItsNewAttempt(): void
    {
        $this->hold([self::job(1, 'hang'), self::job(2), self::job(3, batchSize: 1, code: self::CODE, run: 'nemesis/20261206-110000')]);
        $this->tick(1);

        $this->pool->add([self::job(2, attempt: 2), self::job(3, attempt: 2, run: 'nemesis/20261206-110000')]);
        $this->pool->cancel([2, 3]);

        self::assertSame(2, $this->resultOf(3)->attempt);
        $this->until(fn() => $this->outbox->count() === 2, 1);
        self::assertSame(2, $this->resultOf(2)->attempt);
        self::assertSame([1], $this->pool->held());
    }

    public function testMemoryKillBlamesEveryUnfinishedJobWithoutACrash(): void
    {
        $this->hold([self::job(1, 'hang'), self::job(2)]);
        $this->tick(1);

        $killed = $this->pool->killNewestForMemory();
        self::assertSame([1, 2], $killed['jobs'] ?? null);
        self::assertNull($this->pool->killNewestForMemory(), 'the same dying worker is not counted twice');
        $this->until(fn(): bool => $this->outbox->count() === 2, 1);

        self::assertSame([1 => 'memory', 2 => 'memory'], $this->results());
        self::assertSame(1, $this->resultOf(1)->attempt);
        self::assertStringContainsString('available memory', (string) $this->resultOf(2)->error?->text);
        self::assertNotContains('worker_crash', $this->logged);
    }

    public function testMemoryGuardKillsTheNewestWorker(): void
    {
        $this->hold([self::job(1, 'hang', batchSize: 1), self::job(2, 'hang', batchSize: 1)]);
        $this->tick(2);
        $pids = $this->pool->pids();
        self::assertCount(2, $pids);

        $killed = $this->pool->killNewestForMemory();
        self::assertSame([$pids[1], [2]], [$killed['pid'] ?? null, $killed['jobs'] ?? null]);
        $this->until(fn(): bool => $this->outbox->count() === 1, 2);
        self::assertSame([2 => 'memory'], $this->results());
        self::assertSame([1], $this->pool->held());

        $this->pool->cancel([1]);
        $this->until(fn(): bool => $this->pool->held() === [], 1);
    }

    public function testShutdownStopsTheWorkersAndKeepsWhatWasNotPlayed(): void
    {
        $this->hold([self::job(1), self::job(2, 'hang'), self::job(3, 'stubborn', batchSize: 1, run: 'nemesis/20261206-110000')]);
        $this->tick(2);
        $this->untilLogged('ignoring SIGTERM', 2);
        $this->untilLogged('playing game 2', 2);
        $pids = $this->pool->pids();
        $runtime = new FakeRuntime($this->clock);
        $runtime->onSleep = static function (): void {
            usleep(5_000);
        };

        $this->pool->shutdown($runtime);

        self::assertSame([1 => 'pass'], $this->results(), 'no result for the games cut off');
        self::assertSame([2, 3], $this->pool->held());
        self::assertSame([], $this->pool->pids());
        self::assertSame([], $this->pool->running());
        self::assertCount(30, $runtime->sleeps, '3 s for the stubborn one, then SIGKILL');
        usleep(100_000);
        foreach ($pids as $pid) {
            pcntl_waitpid($pid, $status, WNOHANG);
            self::assertFalse(posix_kill($pid, 0), "worker {$pid} is gone");
        }
    }

    public function testAHugeLogIsCut(): void
    {
        $this->hold([self::job(1, 'spam')]);
        $this->untilLogged('[cut by the agent]');

        $log = $this->files('logs/*.log')[0];
        clearstatcache();
        self::assertLessThan(Pool::LOG_MAX_BYTES, filesize($log));
        self::assertStringContainsString('the end of the spam', (string) file_get_contents($log));
    }

    public function testOldLogsAreRemovedAndStrayBatchFilesToo(): void
    {
        for ($i = 0; $i < 60; $i++) {
            touch("{$this->dir}/logs/old-{$i}.log", 1000 + $i);
        }
        file_put_contents("{$this->dir}/batches/x.results.jsonl", "old\n");

        $this->pool->reset();
        $this->hold([self::job(1)]);
        $this->until(fn() => $this->pool->held() === [] && $this->pool->pids() === []);

        self::assertCount(Pool::LOGS_KEPT, $this->files('logs/*.log'));
        self::assertFileDoesNotExist("{$this->dir}/logs/old-0.log");
        self::assertFileExists("{$this->dir}/logs/old-59.log");
        self::assertFileDoesNotExist("{$this->dir}/batches/x.results.jsonl");
    }

    public function testHeldJobsAreRestoredAndTheirAttemptUpdatesWhenReleasedAgain(): void
    {
        $this->pool->add([self::job(1), self::job(2)]);
        $restarted = $this->makePool();
        $restarted->reset();

        self::assertSame([1, 2], $restarted->held());
        $restarted->add([self::job(1, attempt: 2)]);
        self::assertSame(2, $restarted->heldJobs()[0]->attempt);
    }

    public function testAMemoryPauseGivesBackEverythingHeld(): void
    {
        $this->hold([self::job(1, 'hang', batchSize: 1), self::job(2, batchSize: 1)]);
        $this->untilLogged('playing game 1', target: 1);

        $this->pool->pauseForMemory();
        $this->pool->pauseForMemory(); // called on every sample while it lasts
        $this->until(fn(): bool => $this->pool->pids() === [], target: 0);

        self::assertSame([1 => 'memory', 2 => 'memory'], $this->results());
        self::assertSame(2, $this->outbox->count());
        self::assertSame('[]', file_get_contents("{$this->dir}/held.json"), 'nothing to resume: the server has them back');
    }

    /** @return iterable<string, array{string, string}> */
    public static function damagedFiles(): iterable
    {
        yield 'held.json torn' => ['held.json', '[{"job":1,'];
        yield 'held.json not a list' => ['held.json', '{"job":1}'];
        yield 'rate.json torn' => ['rate.json', '[17'];
        yield 'rate.json of something else' => ['rate.json', '["x"]'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('damagedFiles')]
    public function testADamagedFileIsPutAsideAndWrittenAnew(string $name, string $text): void
    {
        file_put_contents("{$this->dir}/{$name}", $text);
        $this->pool->reset();

        self::assertTrue($this->pool->recoverableDataWasCorrupt());
        self::assertSame([], $this->pool->held());
        $aside = $this->files("{$name}.corrupt.*");
        self::assertCount(1, $aside);
        self::assertSame($text, file_get_contents($aside[0]));

        $this->hold([self::job(2)]);
        $this->until(fn(): bool => $this->pool->held() === [] && $this->pool->pids() === []);
        $restarted = $this->makePool();
        $restarted->reset();
        self::assertFalse($restarted->recoverableDataWasCorrupt());
    }

    public function testTheRateIsMeasuredOverTenMinutesAndSurvivesARestart(): void
    {
        $now = $this->clock->now()->getTimestamp();
        self::assertSame(8.0, $this->pool->ratePerMinute($now, 8.0), 'nothing measured yet');
        file_put_contents("{$this->dir}/rate.json", Json::encode([$now - 700, $now - 300, $now - 200, $now - 100]));
        $this->pool->reset();

        self::assertSame(3 / 5, $this->pool->ratePerMinute($now, 8.0));
        self::assertSame(8.0, $this->pool->ratePerMinute($now + 600, 8.0));
    }
}
