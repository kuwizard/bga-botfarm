<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\RejectedResult;
use Botfarm\Common\Protocol\ResultsRequest;
use Botfarm\Common\Protocol\ResultsResponse;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Common\Time;
use Botfarm\Server\Failures\Clusterer;
use Botfarm\Server\Failures\GitHistory;
use Botfarm\Server\Failures\History;
use Botfarm\Server\Failures\Signature;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Job;
use Botfarm\Server\Store\Record\Result;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Store\StoreException;

/**
 * `/results` (§4.3): applies §4.4 to each result of a batch, in one transaction.
 *
 * - A **pass or fail** for a job not `done` yet is accepted, from whichever client sends it: also
 *   late, after the lease expired or went to another client. That other lease is then cancelled
 *   through `cancel_jobs` on its holder's next heartbeat. A fail stores its failure, in its cluster
 *   (`Failures\Clusterer`). The result waits for export (D-BF-7) with `exported_at` null.
 * - A pass or fail for a `done` job is a **duplicate**. It is stored, with `differs` set when its
 *   status or one of the manifest's `results.tally` keys (round, end) differs from the first: the
 *   same seed on the same code must replay the same game, so one that differs is also a failure of the
 *   cluster `nondeterminism`. The same result sent again by the client
 *   whose result was accepted (an agent re-sending its spool) isn't stored again.
 * - An **error** is logged in `job_errors` (once, however often it is re-sent). It moves the job
 *   only when it comes from the job's current lease: crash, timeout and setup count as attempts
 *   (`pending` again, or `error` on the third); memory doesn't (§4.4, §13.4).
 * - **cancelled** from the current lease ends the job when its run is being stopped. In any other run the
 *   game is still wanted, and goes back to `pending`: the `cancel_jobs` was for an older lease (a
 *   client taken out of the run and put back at once). From anyone else it changes nothing.
 * - **Rejected**: an unknown job, an attempt never leased, or an entry for another seed (§13.1).
 *
 * `finished_at` is the agent's own time (the result may have waited in its spool);
 * `received_at` is the server's.
 */
final class ResultIngest
{
    /** §4.4: the third crash, timeout or setup error ends a job as `error`. */
    public const int MAX_ATTEMPTS = 3;

    private readonly Jobs $jobs;
    private readonly Runs $runs;
    private readonly Projects $projects;
    private readonly Results $results;
    private readonly Failures $failures;
    private readonly Commands $commands;
    private readonly Metrics $metrics;
    private readonly RunLifecycle $lifecycle;
    private readonly Clusterer $clusterer;

    public function __construct(private readonly Store $store, private readonly Clock $clock, History $history = new GitHistory())
    {
        $this->jobs = new Jobs($store);
        $this->runs = new Runs($store);
        $this->projects = new Projects($store);
        $this->results = new Results($store);
        $this->failures = new Failures($store);
        $this->commands = new Commands($store);
        $this->metrics = new Metrics($store);
        $this->lifecycle = new RunLifecycle($store);
        $this->clusterer = new Clusterer($store, $history);
    }

    public function ingest(Client $client, ResultsRequest $request): ResultsResponse
    {
        return $this->store->transaction(function () use ($client, $request): ResultsResponse {
            $now = $this->clock->now();
            $accepted = [];
            $duplicate = [];
            $rejected = [];
            /** @var array<string, true> $touched */
            $touched = [];
            foreach ($request->results as $result) {
                $job = $this->jobs->get($result->job);
                $why = $job === null ? 'unknown job' : self::refusal($job, $result);
                if ($job === null || $why !== null) {
                    $rejected[] = new RejectedResult($result->job, $why);
                    continue;
                }
                $run = $this->runs->get($job->runId) ?? throw new StoreException("Job {$job->id} has no run {$job->runId}");
                $isDuplicate = match ($result->status) {
                    ResultStatus::Pass, ResultStatus::Fail => $this->game($client, $job, $run, $result, $now),
                    ResultStatus::Error => $this->error($client, $job, $run, $result, $now),
                    ResultStatus::Cancelled => $this->cancelled($client, $job, $run, $result),
                };
                if ($isDuplicate) {
                    $duplicate[] = $result->job;
                } else {
                    $accepted[] = $result->job;
                }
                $touched[$job->runId] = true;
            }
            foreach (array_keys($touched) as $runId) {
                $this->lifecycle->refresh($runId, $now);
            }

            return new ResultsResponse($accepted, $duplicate, $rejected);
        });
    }

    private static function refusal(Job $job, JobResult $result): ?string
    {
        if ($result->attempt > $job->attempt) {
            return "attempt {$result->attempt} was never leased (the job is at attempt {$job->attempt})";
        }
        $seed = $result->entry['seed'] ?? null;
        if (is_int($seed) && $seed !== $job->seed) {
            return "entry.seed {$seed} is not the job's seed {$job->seed}: another game was played";
        }

        return null;
    }

    /** @return bool whether it is a duplicate */
    private function game(Client $client, Job $job, Run $run, JobResult $result, \DateTimeImmutable $now): bool
    {
        $first = $this->results->get($job->id);
        if ($first !== null) {
            if ($first->clientId === $client->id && $first->status === $result->status && $first->entry === $result->entry) {
                return true; // the same result re-sent: already stored
            }
            $differs = $this->differs($run, $first, $result);
            $this->results->addDuplicate($job->id, $client->id, $result->status, $result->entry, $differs, $now);
            if ($differs) {
                $this->nondeterminism($client, $job, $run, $first, $result, $now);
            }

            return true;
        }

        $failureId = $result->failure === null ? null : $this->failures->add(
            $run->projectId, $job->id, $run->codeId, $job->seed, $job->name, $job->envIn($run),
            $result->failure->kind->value, $result->failure->class, $result->failure->message, $result->failure->frame,
            $result->failure->check, $result->failure->move, Signature::of($result->failure), $result->failure->text,
            ['moves_tail' => $result->failure->movesTail, 'args' => $result->failure->args, 'trace' => $result->failure->trace],
            Failures::SOURCE_FARM, $now,
        );
        if ($failureId !== null) {
            $this->clusterer->assign($failureId, $now);
        }
        $this->results->add($job->id, $client->id, $result->status, $result->entry, $now, $result->durationMs, $result->peakMb, $result->rssMb, $failureId);
        $this->jobs->setState([$job->id], JobState::Done, Time::parse($result->finishedAt));
        $this->metrics->addGames($client->id, $now, 1);
        if ($job->state === JobState::Leased && $job->clientId !== null && !$this->isCurrent($client, $job, $result)) {
            // A late result: whoever holds the job now shouldn't play it to the end
            $this->commands->add($job->clientId, CommandKind::CancelJobs->value, ['jobs' => [$job->id]], $now);
        }

        return false;
    }

    /** The same seed on the same code gave another game: a harness bug worth knowing about (§4.4). */
    private function nondeterminism(Client $client, Job $job, Run $run, Result $first, JobResult $second, \DateTimeImmutable $now): void
    {
        $text = "The same seed on the same code gave two different games\n\n"
            . "Client {$first->clientId}: " . Json::encode($first->entry, 'the first entry') . "\n"
            . "Client {$client->id}: " . Json::encode($second->entry, 'the second entry') . "\n"
            . ($second->failure === null ? '' : "\nThe second game's failure:\n{$second->failure->text}");
        $this->clusterer->assign($this->failures->add(
            $run->projectId, $job->id, $run->codeId, $job->seed, $job->name, $job->envIn($run),
            Signature::NONDETERMINISM, null, 'The same seed on the same code gave two different games', null, null, null,
            Signature::NONDETERMINISM, $text, [], Failures::SOURCE_FARM, $now,
        ), $now);
    }

    /** @return bool whether it is a duplicate (the job was done already) */
    private function error(Client $client, Job $job, Run $run, JobResult $result, \DateTimeImmutable $now): bool
    {
        $error = $result->error ?? throw new \LogicException('JobResult guarantees an error for an error status'); // @codeCoverageIgnore
        if (!$this->results->hasError($job->id, $client->id, $result->attempt, $error->kind)) {
            $this->results->addError($job->id, $client->id, $result->attempt, $error->kind, $error->text, $now);
        }
        if ($this->isCurrent($client, $job, $result)) {
            if ($error->kind === ErrorKind::Memory) {
                $this->lifecycle->requeue($job, $run->status, countAttempt: false, at: $now);
            } elseif ($job->attempt >= self::MAX_ATTEMPTS) {
                $this->jobs->setState([$job->id], JobState::Error, Time::parse($result->finishedAt));
            } else {
                $this->lifecycle->requeue($job, $run->status, countAttempt: true, at: $now);
            }
        }

        return $job->state === JobState::Done;
    }

    /** @return bool whether it is a duplicate (the job was done already) */
    private function cancelled(Client $client, Job $job, Run $run, JobResult $result): bool
    {
        if ($this->isCurrent($client, $job, $result)) {
            $this->lifecycle->requeue($job, $run->status, countAttempt: true, at: Time::parse($result->finishedAt));
        }

        return $job->state === JobState::Done;
    }

    /** The result comes from the lease the job is under right now. */
    private function isCurrent(Client $client, Job $job, JobResult $result): bool
    {
        return $job->state === JobState::Leased && $job->clientId === $client->id && $job->attempt === $result->attempt;
    }

    private function differs(Run $run, Result $first, JobResult $second): bool
    {
        if ($first->status !== $second->status) {
            return true;
        }
        $project = $this->projects->get($run->projectId) ?? throw new StoreException("Run {$run->id} has no project");
        foreach (ProjectRules::of($project)->compareKeys as $key) {
            if (($first->entry[$key] ?? null) !== ($second->entry[$key] ?? null)) {
                return true;
            }
        }

        return false;
    }
}
