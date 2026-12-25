<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Scheduler;

use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Common\Time;
use Botfarm\Server\Failures\Signature;
use Botfarm\Server\Scheduler\ResultIngest;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Tests\Common\Protocol\Fixtures;

/** `ResultIngest` (§4.4): accepted, late, duplicate, errors and retries, cancelled, rejected. */
final class ResultIngestTest extends SchedulerTestCase
{
    private Results $results;
    private Commands $commands;

    protected function setUp(): void
    {
        parent::setUp();
        $this->results = new Results($this->store);
        $this->commands = new Commands($this->store);
    }

    /** @return list<array{string, ?array<string, mixed>}> kind and args of the client's commands, oldest first */
    private function commandsOf(int $clientId): array
    {
        return array_reverse(array_map(static fn($c): array => [$c->kind, $c->args], $this->commands->recent($clientId, 50)));
    }

    public function testAPassIsStoredTheJobDoneAndCountedInTheMinute(): void
    {
        $run = $this->makeRun('nemesis', 2);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 2);
        $this->clock->advance(42);

        $reply = $this->send($laptop, $this->wire(1));

        self::assertSame([[1], [], []], [$reply->accepted, $reply->duplicate, $reply->rejected]);
        $job = $this->job(1);
        self::assertSame(JobState::Done, $job->state);
        self::assertNull($job->leaseUntil);
        self::assertSame('2026-12-05T12:00:30Z', Time::format($job->finishedAt ?? throw new \LogicException()), "the agent's time");
        $result = $this->results->get(1) ?? throw new \LogicException();
        self::assertSame([$laptop->id, ResultStatus::Pass, 23411, 143.5, null, null], [$result->clientId, $result->status, $result->durationMs, $result->peakMb, $result->failureId, $result->exportedAt]);
        self::assertSame(['seed' => 1, 'result' => 'pass', 'round' => 3, 'end' => 'win'], $result->entry);
        self::assertSame('2026-12-05T12:00:42Z', Time::format($result->receivedAt), "the server's time");
        self::assertSame([1], array_map(static fn($m) => $m->games, (new Metrics($this->store))->forClient($laptop->id, $this->clock->now())));
        self::assertSame(RunStatus::Running, $this->runStatus($run));

        $this->send($laptop, $this->wire(2));
        self::assertSame(RunStatus::Done, $this->runStatus($run));
        self::assertSame('2026-12-05T12:00:42Z', Time::format($this->runs->get($run)->finishedAt ?? throw new \LogicException()));
    }

    public function testAFailStoresItsFailure(): void
    {
        $run = $this->makeRun('nemesis', 3, ['env' => ['BOT_BRANCH' => '1']]);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 3);

        self::assertSame([2], $this->send($laptop, $this->wire(2, 'fail'))->accepted);

        $result = $this->results->get(2) ?? throw new \LogicException();
        self::assertSame(ResultStatus::Fail, $result->status);
        $failure = (new Failures($this->store))->get($result->failureId ?? throw new \LogicException('no failure id'));
        self::assertNotNull($failure);
        $wire = Fixtures::failure();
        self::assertSame(
            [$this->runs->get($run)?->projectId, 2, $this->runs->get($run)?->codeId, 2, '2p, seed 2', ['BOT_BRANCH' => '1']],
            [$failure->projectId, $failure->jobId, $failure->codeId, $failure->seed, $failure->name, $failure->env],
        );
        self::assertSame(
            ['exception', 'LogicException', 'Nothing to pick from', $wire['frame'], null, 107, 1, 'farm'],
            [$failure->kind, $failure->class, $failure->message, $failure->frame, $failure->checkId, $failure->move, $failure->clusterId, $failure->source],
        );
        self::assertSame($wire['text'], $failure->text);
        self::assertSame(['moves_tail' => $wire['moves_tail'], 'args' => $wire['args'], 'trace' => $wire['trace']], $failure->detail);
        self::assertSame(Signature::of($this->jobResult(2, 'fail')->failure ?? throw new \LogicException()), $failure->signature);
        self::assertSame(JobState::Done, $this->job(2)->state);
    }

    /** A replay's job has its own environment (G4), an empty one included; every other job has the run's. */
    public function testAJobsOwnEnvironmentIsLeasedAndKeptWithItsFailure(): void
    {
        $run = $this->makeRun('nemesis', 1, ['env' => ['BOT_BRANCH' => '1']]);
        $this->jobs->insertMany($run, [
            ['name' => 'own', 'data' => [], 'seed' => 2, 'env' => ['BOT_CANT_LOSE' => '0']],
            ['name' => 'none', 'data' => [], 'seed' => 3, 'env' => []],
        ]);
        $laptop = $this->agent('attic-laptop');
        $envs = [['BOT_BRANCH' => '1'], ['BOT_CANT_LOSE' => '0'], []];

        self::assertSame($envs, array_map(static fn($job): array => $job->env, $this->lease($laptop, 3)->jobs));
        $this->send($laptop, $this->wire(1, 'fail'), $this->wire(2, 'fail'), $this->wire(3, 'fail'));
        self::assertSame($envs, array_map(fn(int $id): ?array => (new Failures($this->store))->forJob($id)[0]->env, [1, 2, 3]));
    }

    public function testALateResultAfterARelease(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');
        $this->leaseIds($laptop, 1);
        $this->clock->advance(Scheduler::LEASE_S + 1);
        $this->scheduler->expireLeases(Time::parse('2026-12-05T00:00:00Z'));
        self::assertSame([1], $this->leaseIds($abroad, 1));
        self::assertSame(2, $this->job(1)->attempt);

        // The laptop was only slow: its result for attempt 1 still counts
        $reply = $this->send($laptop, $this->wire(1, 'pass', ['attempt' => 1]));

        self::assertSame([1], $reply->accepted);
        self::assertSame(JobState::Done, $this->job(1)->state);
        self::assertSame($laptop->id, $this->results->get(1)?->clientId);
        self::assertSame([['cancel_jobs', ['jobs' => [1]]]], $this->commandsOf($abroad->id), 'the other holder stops playing it');
        self::assertSame([], $this->commandsOf($laptop->id));

        // If abroad finished it anyway, it is a duplicate that matches
        $reply = $this->send($abroad, $this->wire(1, 'pass', ['attempt' => 2]));
        self::assertSame([[], [1]], [$reply->accepted, $reply->duplicate]);
        $duplicates = $this->results->duplicates(1);
        self::assertCount(1, $duplicates);
        self::assertSame([$abroad->id, ResultStatus::Pass, false], [$duplicates[0]->clientId, $duplicates[0]->status, $duplicates[0]->differs]);
    }

    public function testALateResultForAPendingJobIsAcceptedWithNoCancel(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 1);
        $this->clock->advance(Scheduler::LEASE_S + 1);
        $this->scheduler->expireLeases(Time::parse('2026-12-05T00:00:00Z'));

        self::assertSame([1], $this->send($laptop, $this->wire(1))->accepted);
        self::assertSame(JobState::Done, $this->job(1)->state);
        self::assertSame([], $this->commandsOf($laptop->id));
    }

    public function testALateResultFromAnOlderLeaseOfTheSameClientCancelsTheNewOne(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 1);
        $this->clock->advance(Scheduler::LEASE_S + 1);
        $this->scheduler->expireLeases(Time::parse('2026-12-05T00:00:00Z'));
        $this->leaseIds($laptop, 1); // attempt 2, same client

        self::assertSame([1], $this->send($laptop, $this->wire(1, 'pass', ['attempt' => 1]))->accepted);
        self::assertSame([['cancel_jobs', ['jobs' => [1]]]], $this->commandsOf($laptop->id));
    }

    public function testADuplicateThatDiffers(): void
    {
        $this->makeRun('nemesis', 3);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');
        $this->leaseIds($laptop, 3);
        $this->send($laptop, $this->wire(1), $this->wire(2), $this->wire(3));

        $reply = $this->send(
            $abroad,
            $this->wire(1, 'pass', ['entry' => ['seed' => 1, 'result' => 'pass', 'round' => 4, 'end' => 'win']]),
            $this->wire(2, 'fail'),
            $this->wire(3, 'pass', ['entry' => ['seed' => 3, 'result' => 'pass', 'round' => 3, 'end' => 'win', 'time' => 'later']]),
        );

        self::assertSame([[], [1, 2, 3]], [$reply->accepted, $reply->duplicate]);
        self::assertTrue($this->results->duplicates(1)[0]->differs, 'round differs');
        self::assertTrue($this->results->duplicates(2)[0]->differs, 'status differs');
        self::assertFalse($this->results->duplicates(3)[0]->differs, 'only keys outside the tally differ');
        self::assertSame(ResultStatus::Pass, $this->results->get(2)?->status, 'the first result stays');
        $entries = [...(new Failures($this->store))->forJob(1), ...(new Failures($this->store))->forJob(2)];
        self::assertSame(['nondeterminism', 'nondeterminism'], array_map(static fn($f): ?string => $f->kind, $entries), 'both are in §4.4\'s cluster');
        self::assertSame([], (new Failures($this->store))->forJob(3));
        self::assertStringContainsString("Client {$laptop->id}: {\"seed\":1,\"result\":\"pass\",\"round\":3", $entries[0]->text);
        self::assertStringContainsString("Client {$abroad->id}: {\"seed\":1,\"result\":\"pass\",\"round\":4", $entries[0]->text);
        self::assertStringNotContainsString("second game's failure", $entries[0]->text);
        self::assertStringEndsWith("The second game's failure:\n" . Fixtures::failure()['text'], $entries[1]->text);
        $cluster = (new Clusters($this->store))->get($entries[0]->clusterId ?? 0);
        self::assertSame(['nondeterminism', 2, $entries[1]->clusterId], [$cluster?->title, $cluster?->count, $cluster?->id]);
    }

    public function testDuplicatesCompareTheManifestsTallyKeys(): void
    {
        $this->bundledProject('robinson', ['results' => ['tally' => ['turn']]]);
        $this->makeRun('robinson', 2);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');
        $this->leaseIds($laptop, 2);
        $this->send(
            $laptop,
            $this->wire(1, 'pass', ['entry' => ['seed' => 1, 'result' => 'pass', 'turn' => 7, 'round' => 1]]),
            $this->wire(2, 'pass', ['entry' => ['seed' => 2, 'result' => 'pass', 'turn' => 7]]),
        );

        $this->send(
            $abroad,
            $this->wire(1, 'pass', ['entry' => ['seed' => 1, 'result' => 'pass', 'turn' => 7, 'round' => 2]]),
            $this->wire(2, 'pass', ['entry' => ['seed' => 2, 'result' => 'pass', 'turn' => 8]]),
        );

        self::assertFalse($this->results->duplicates(1)[0]->differs, 'round is not in its tally');
        self::assertTrue($this->results->duplicates(2)[0]->differs);
    }

    public function testTheSameResultResentIsNotStoredTwice(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 1);
        $this->send($laptop, $this->wire(1));

        $reply = $this->send($laptop, $this->wire(1));

        self::assertSame([1], $reply->duplicate);
        self::assertSame([], $this->results->duplicates(1));
        self::assertSame([1], array_map(static fn($m) => $m->games, (new Metrics($this->store))->forClient($laptop->id, $this->clock->now())));
    }

    public function testThreeCrashesEndInError(): void
    {
        $run = $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $kinds = ['crash', 'timeout', 'setup'];
        foreach ($kinds as $i => $kind) {
            self::assertSame([1], $this->leaseIds($laptop, 1), "lease {$i}");
            $reply = $this->send($laptop, $this->wire(1, 'error', ['error' => ['kind' => $kind, 'text' => "{$kind} text"]]));
            self::assertSame([1], $reply->accepted);
            self::assertSame($i < 2 ? JobState::Pending : JobState::Error, $this->job(1)->state, "after {$kind}");
        }

        $job = $this->job(1);
        self::assertSame(ResultIngest::MAX_ATTEMPTS, $job->attempt);
        self::assertSame('2026-12-05T12:00:30Z', Time::format($job->finishedAt ?? throw new \LogicException()));
        $errors = $this->results->errors(1);
        self::assertSame([[1, 'crash'], [2, 'timeout'], [3, 'setup']], array_map(static fn($e): array => [$e->attempt, $e->kind->value], $errors));
        self::assertSame(RunStatus::Done, $this->runStatus($run), 'an error job is finished too');
        self::assertNull($this->results->get(1));
    }

    public function testAMemoryErrorIsNotAnAttempt(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        for ($i = 0; $i < 5; $i++) {
            $this->leaseIds($laptop, 1);
            $this->send($laptop, $this->wire(1, 'error', ['error' => ['kind' => 'memory', 'text' => 'killed by the guard']]));
        }

        $job = $this->job(1);
        self::assertSame([JobState::Pending, 0], [$job->state, $job->attempt]);
        self::assertCount(1, $this->results->errors(1), 'the same attempt number each time: logged once per client');
        self::assertSame(ErrorKind::Memory, $this->results->errors(1)[0]->kind);

        $this->leaseIds($laptop, 1);
        $this->send($laptop, $this->wire(1, 'error'));
        self::assertSame([JobState::Pending, 1], [$this->job(1)->state, $this->job(1)->attempt]);
    }

    public function testAnErrorFromAnOldLeaseIsLoggedButMovesNothing(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');
        $this->leaseIds($laptop, 1);
        $this->clock->advance(Scheduler::LEASE_S + 1);
        $this->scheduler->expireLeases(Time::parse('2026-12-05T00:00:00Z'));
        $this->leaseIds($abroad, 1);

        $reply = $this->send($laptop, $this->wire(1, 'error', ['attempt' => 1]));

        self::assertSame([1], $reply->accepted);
        $job = $this->job(1);
        self::assertSame([JobState::Leased, $abroad->id, 2], [$job->state, $job->clientId, $job->attempt]);
        self::assertCount(1, $this->results->errors(1));
    }

    public function testAnErrorResentIsLoggedOnce(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 1);

        $this->send($laptop, $this->wire(1, 'error'));
        $this->send($laptop, $this->wire(1, 'error', ['attempt' => 1]));

        self::assertCount(1, $this->results->errors(1));
        self::assertSame([JobState::Pending, 1], [$this->job(1)->state, $this->job(1)->attempt]);
    }

    public function testAnErrorOrCancelForADoneJobIsADuplicate(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');
        $this->leaseIds($laptop, 1);
        $this->send($laptop, $this->wire(1));

        $reply = $this->send(
            $abroad,
            $this->wire(1, 'error', ['attempt' => 1, 'error' => ['kind' => 'memory', 'text' => 'killed']]),
            $this->wire(1, 'cancelled', ['attempt' => 1]),
        );

        self::assertSame([[], [1, 1]], [$reply->accepted, $reply->duplicate]);
        self::assertSame(JobState::Done, $this->job(1)->state);
        self::assertSame([], $this->results->duplicates(1), 'only game results are compared');
        self::assertCount(1, $this->results->errors(1));
    }

    /** Its client was taken out of the run and put back before `cancel_jobs` reached it: the game is still wanted. */
    public function testCancelledInARunNotBeingStoppedGoesBackToTheQueue(): void
    {
        $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 1);

        self::assertSame([1], $this->send($laptop, $this->wire(1, 'cancelled'))->accepted);

        self::assertSame([JobState::Pending, 1], [$this->job(1)->state, $this->job(1)->attempt]);
    }

    public function testCancelledFromTheHolderEndsTheJob(): void
    {
        $run = $this->makeRun('nemesis', 2);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');
        $this->leaseIds($laptop, 2);
        $this->lifecycle->stop($run, $this->clock->now());

        $reply = $this->send($laptop, $this->wire(1, 'cancelled'));
        self::assertSame([1], $reply->accepted);
        self::assertSame(JobState::Cancelled, $this->job(1)->state);

        // From a client that doesn't hold it: nothing changes
        self::assertSame([2], $this->send($abroad, $this->wire(2, 'cancelled'))->accepted);
        self::assertSame(JobState::Leased, $this->job(2)->state);
    }

    public function testAGameResultForACancelledOrErrorJobIsStillTaken(): void
    {
        $run = $this->makeRun('nemesis', 1);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 1);
        $this->lifecycle->stop($run, $this->clock->now());
        $this->send($laptop, $this->wire(1, 'cancelled'));

        self::assertSame([1], $this->send($laptop, $this->wire(1, 'fail'))->accepted, 'a game played is worth keeping');
        self::assertSame(JobState::Done, $this->job(1)->state);
    }

    public function testRejected(): void
    {
        $this->makeRun('nemesis', 2);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 2);

        $reply = $this->send(
            $laptop,
            $this->wire(1, 'pass', ['job' => 999, 'entry' => ['seed' => 1, 'result' => 'pass']]),
            $this->wire(1, 'pass', ['attempt' => 2]),
            $this->wire(2, 'pass', ['entry' => ['seed' => 7, 'result' => 'pass']]),
            $this->wire(1),
        );

        self::assertSame([1], $reply->accepted);
        self::assertSame(
            [
                [999, 'unknown job'],
                [1, 'attempt 2 was never leased (the job is at attempt 1)'],
                [2, "entry.seed 7 is not the job's seed 2: another game was played"],
            ],
            array_map(static fn($r): array => [$r->job, $r->reason], $reply->rejected),
        );
        self::assertSame(JobState::Leased, $this->job(2)->state);
    }

    public function testErrorsInAStoppingRunCancelTheJobAndStopTheRun(): void
    {
        $run = $this->makeRun('nemesis', 3);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 3);
        $this->lifecycle->stop($run, $this->clock->now());

        $this->send(
            $laptop,
            $this->wire(1, 'error', ['error' => ['kind' => 'memory', 'text' => 'killed']]),
            $this->wire(2, 'error'),
        );
        self::assertSame([JobState::Cancelled, JobState::Cancelled], [$this->job(1)->state, $this->job(2)->state]);
        self::assertSame(RunStatus::Stopping, $this->runStatus($run));

        $this->send($laptop, $this->wire(3, 'cancelled'));
        self::assertSame(RunStatus::Stopped, $this->runStatus($run));
    }
}
