<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Record\Job;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\Store;

/**
 * A run's status (§4.4): `queued` (no job leased yet), `running`, `paused` (no new leases; running
 * games finish), `stopping` (cancel sent to the holders), `done`, `stopped`.
 *
 * The lease starts a run ({@see Scheduler}); {@see refresh()} finishes it, and is called after
 * anything that changes its jobs. `farm stop|pause|resume` (C3) and the UI (F1) call the rest.
 */
final class RunLifecycle
{
    private readonly Runs $runs;
    private readonly Jobs $jobs;
    private readonly Commands $commands;

    public function __construct(private readonly Store $store)
    {
        $this->runs = new Runs($store);
        $this->jobs = new Jobs($store);
        $this->commands = new Commands($store);
    }

    /**
     * Ends a run whose jobs are all finished: `done` when none is `pending` or `leased`; a
     * `stopping` run is `stopped` once none is `leased` (its pending ones were cancelled).
     */
    public function refresh(string $runId, \DateTimeImmutable $now): ?RunStatus
    {
        $run = $this->runs->get($runId);
        if ($run === null) {
            return null;
        }
        $counts = $this->jobs->countsByState($runId);
        $next = match ($run->status) {
            RunStatus::Queued, RunStatus::Running, RunStatus::Paused
                => $counts['pending'] === 0 && $counts['leased'] === 0 ? RunStatus::Done : $run->status,
            RunStatus::Stopping => $counts['leased'] === 0 ? RunStatus::Stopped : $run->status,
            RunStatus::Done, RunStatus::Stopped => $run->status,
        };
        if ($next !== $run->status) {
            if ($next === RunStatus::Stopped) {
                // A memory error or an expiry may have put a job back meanwhile
                $this->jobs->setState($this->jobs->idsInState($runId, JobState::Pending), JobState::Cancelled, $now);
            }
            $this->runs->setStatus($runId, $next);
            $this->runs->markFinished($runId, $now);
        }

        return $next;
    }

    /** No new leases; held games finish. Only a `queued` or `running` run pauses. */
    public function pause(string $runId): bool
    {
        return $this->store->transaction(function () use ($runId): bool {
            $run = $this->runs->get($runId);
            if ($run === null || !in_array($run->status, [RunStatus::Queued, RunStatus::Running], true)) {
                return false;
            }
            $this->runs->setStatus($runId, RunStatus::Paused);

            return true;
        });
    }

    /** Back to `running`, or to `queued` when nothing was ever leased. */
    public function resume(string $runId, \DateTimeImmutable $now): bool
    {
        return $this->store->transaction(function () use ($runId, $now): bool {
            $run = $this->runs->get($runId);
            if ($run === null || $run->status !== RunStatus::Paused) {
                return false;
            }
            $this->runs->setStatus($runId, $run->startedAt === null ? RunStatus::Queued : RunStatus::Running);
            $this->refresh($runId, $now); // it may have finished while paused

            return true;
        });
    }

    /**
     * Cancels the pending jobs, sends `cancel_jobs` to each client holding one of the run's jobs,
     * and leaves the run `stopping` until their `cancelled` results (or lease expiries) come back.
     * A run with nothing held is `stopped` at once.
     */
    public function stop(string $runId, \DateTimeImmutable $now): bool
    {
        return $this->store->transaction(function () use ($runId, $now): bool {
            $run = $this->runs->get($runId);
            if ($run === null || in_array($run->status, [RunStatus::Stopping, RunStatus::Stopped, RunStatus::Done], true)) {
                return false;
            }
            $this->jobs->setState($this->jobs->idsInState($runId, JobState::Pending), JobState::Cancelled, $now);
            foreach ($this->jobs->leasedByClient($runId) as $clientId => $ids) {
                $this->commands->add($clientId, CommandKind::CancelJobs->value, ['jobs' => $ids], $now);
            }
            $this->runs->setStatus($runId, RunStatus::Stopping);
            $this->refresh($runId, $now);

            return true;
        });
    }

    /**
     * A job that will be played again: back to `pending`, or `cancelled` when its run is being
     * stopped (or has been), since nobody would lease it.
     */
    public function requeue(Job $job, ?RunStatus $runStatus, bool $countAttempt, \DateTimeImmutable $at): void
    {
        if ($runStatus === RunStatus::Stopping || $runStatus === RunStatus::Stopped) {
            $this->jobs->setState([$job->id], JobState::Cancelled, $at);
        } else {
            $this->jobs->requeue($job->id, $countAttempt);
        }
    }
}
