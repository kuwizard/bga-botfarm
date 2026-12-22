<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Scheduler;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\RunStatus;

/** Run statuses (§4.4): pause, resume, stop, and the end of a run. */
final class RunLifecycleTest extends SchedulerTestCase
{
    public function testAPausedRunLeasesNothingButItsHeldGamesFinish(): void
    {
        $run = $this->makeRun('nemesis', 20);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 10);

        self::assertTrue($this->lifecycle->pause($run));

        self::assertSame(RunStatus::Paused, $this->runStatus($run));
        self::assertSame([], $this->leaseIds($laptop, 10));
        self::assertSame([1], $this->send($laptop, $this->wire(1))->accepted);
        self::assertSame(RunStatus::Paused, $this->runStatus($run));
        self::assertFalse($this->lifecycle->pause($run), 'already paused');

        self::assertTrue($this->lifecycle->resume($run, $this->clock->now()));
        self::assertSame(RunStatus::Running, $this->runStatus($run));
        self::assertSame(range(11, 20), $this->leaseIds($laptop, 10));
        self::assertFalse($this->lifecycle->resume($run, $this->clock->now()), 'not paused');
    }

    public function testResumingARunNeverLeasedQueuesIt(): void
    {
        $run = $this->makeRun('nemesis', 5);
        $this->lifecycle->pause($run);

        $this->lifecycle->resume($run, $this->clock->now());

        self::assertSame(RunStatus::Queued, $this->runStatus($run));
    }

    public function testAPausedRunWhoseGamesAllFinishedIsDone(): void
    {
        $run = $this->makeRun('nemesis', 2);
        $laptop = $this->agent('attic-laptop');
        $this->leaseIds($laptop, 2);
        $this->lifecycle->pause($run);

        $this->send($laptop, $this->wire(1), $this->wire(2));

        self::assertSame(RunStatus::Done, $this->runStatus($run));
        self::assertFalse($this->lifecycle->resume($run, $this->clock->now()));
    }

    public function testStopCancelsPendingAndAsksTheHoldersToCancel(): void
    {
        $run = $this->makeRun('nemesis', 30);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');
        $this->leaseIds($laptop, 10);
        $this->leaseIds($abroad, 5);

        self::assertTrue($this->lifecycle->stop($run, $this->clock->now()));

        self::assertSame(RunStatus::Stopping, $this->runStatus($run));
        self::assertSame(JobState::Cancelled, $this->job(16)->state);
        self::assertSame(JobState::Leased, $this->job(1)->state);
        $commands = new Commands($this->store);
        self::assertSame([['cancel_jobs', ['jobs' => range(1, 10)]]], array_map(static fn($c): array => [$c->kind, $c->args], $commands->recent($laptop->id, 5)));
        self::assertSame([['cancel_jobs', ['jobs' => range(11, 15)]]], array_map(static fn($c): array => [$c->kind, $c->args], $commands->recent($abroad->id, 5)));
        self::assertSame([], $this->leaseIds($laptop, 10));
        self::assertFalse($this->lifecycle->stop($run, $this->clock->now()), 'already stopping');

        // A game that finished before the cancel arrived still counts
        $this->send($laptop, $this->wire(1), ...array_map(fn(int $id): array => $this->wire($id, 'cancelled'), range(2, 10)));
        self::assertSame(RunStatus::Stopping, $this->runStatus($run), 'abroad still holds 5');
        $this->send($abroad, ...array_map(fn(int $id): array => $this->wire($id, 'cancelled'), range(11, 15)));

        self::assertSame(RunStatus::Stopped, $this->runStatus($run));
        self::assertNotNull($this->runs->get($run)?->finishedAt);
        self::assertSame(['pending' => 0, 'leased' => 0, 'done' => 1, 'error' => 0, 'cancelled' => 29], $this->jobs->countsByState($run));
    }

    public function testStoppingARunWithNothingHeldStopsItAtOnce(): void
    {
        $run = $this->makeRun('nemesis', 5);

        $this->lifecycle->stop($run, $this->clock->now());

        self::assertSame(RunStatus::Stopped, $this->runStatus($run));
        self::assertFalse($this->lifecycle->stop($run, $this->clock->now()));
    }

    public function testAPausedRunCanBeStopped(): void
    {
        $run = $this->makeRun('nemesis', 5);
        $this->lifecycle->pause($run);

        self::assertTrue($this->lifecycle->stop($run, $this->clock->now()));
        self::assertSame(RunStatus::Stopped, $this->runStatus($run));
    }

    /** @return list<array{?string, string, string}> run, text, at; oldest first */
    private function finishedEvents(): array
    {
        $events = new Events($this->store);

        return array_map(static fn($e): array => [$e->runId, $e->text, Time::format($e->at)], $events->between(0, $events->maxId(), ['run_finished']));
    }

    public function testADoneRunWritesItsSummaryOnce(): void
    {
        $run = $this->makeRun('nemesis', 4);
        $laptop = $this->agent('attic-laptop');
        $abroad = $this->agent('abroad');
        $this->store->execute('UPDATE jobs SET attempt = 2 WHERE id = 4');
        $this->leaseIds($laptop, 4);
        $this->clock->advance(3725);

        $this->send($laptop, $this->wire(1), $this->wire(2, 'fail'), $this->wire(4, 'error'));
        self::assertSame([], $this->finishedEvents(), 'one game is still being played');
        $this->send($abroad, $this->wire(3));
        $this->lifecycle->refresh($run, $this->clock->now());

        self::assertSame([[$run, "{$run}: 2 passed, 1 failed, 1 error in 1 h 2 min", '2026-12-05T13:02:05Z']], $this->finishedEvents());
    }

    public function testAStoppedRunWritesNoSummaryAndAnEmptyOneAShortOne(): void
    {
        $this->lifecycle->stop($this->makeRun('nemesis', 5), $this->clock->now());
        self::assertSame([], $this->finishedEvents());

        $empty = $this->makeRun('nemesis', 0);
        $this->lifecycle->refresh($empty, $this->clock->now());
        self::assertSame([[$empty, "{$empty}: 0 passed, 0 failed", '2026-12-05T12:00:00Z']], $this->finishedEvents());
    }

    public function testUnknownRuns(): void
    {
        self::assertNull($this->lifecycle->refresh('nemesis/20261205-000000', $this->clock->now()));
        self::assertFalse($this->lifecycle->pause('nemesis/20261205-000000'));
        self::assertFalse($this->lifecycle->resume('nemesis/20261205-000000', $this->clock->now()));
        self::assertFalse($this->lifecycle->stop('nemesis/20261205-000000', $this->clock->now()));
    }

    public function testRefreshLeavesFinishedRunsAlone(): void
    {
        $run = $this->makeRun('nemesis', 0);
        self::assertSame(RunStatus::Done, $this->lifecycle->refresh($run, $this->clock->now()), 'a run of no games is done');
        $this->runs->setStatus($run, RunStatus::Stopped);

        self::assertSame(RunStatus::Stopped, $this->lifecycle->refresh($run, $this->clock->now()));
    }
}
