<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workers;

use Botfarm\Agent\Runtime\Runtime;
use Botfarm\Agent\System\System;
use Botfarm\Agent\Workspace\WorkspaceException;
use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\JobError;
use Botfarm\Common\Protocol\JobLine;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\KitResult;
use Botfarm\Common\Protocol\LeasedJob;
use Botfarm\Common\Protocol\ProjectCode;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Common\Protocol\RunningJob;
use Botfarm\Common\Time;

/**
 * The workers (PLAN.md §7.2 E4, D-BF-5): held jobs are cut into batches of up to `batch_size` of one
 * run, smaller when there are too few to keep every worker busy ({@see batchSize()}). Each batch gets a fresh process, and every line it writes to its results file goes to the
 * {@see Outbox} at once.
 *
 * Only the game that was being played is blamed for a worker's death: it gets `crash` (or `timeout`)
 * and the games behind it are batched again with no error (Pavel, 2026-12-06). Blaming the whole rest
 * would let one game that always kills PHP use up the attempts of its batch mates.
 *
 * `tick()` never blocks. The tests drive it with real processes (a fake worker script) and a frozen
 * clock.
 */
final class Pool
{
    /** A worker that ignores SIGTERM is killed after this long (§7.2) */
    public const int KILL_AFTER_S = 5;
    /** The goodbye's version of it (§4.3) */
    public const int SHUTDOWN_KILL_AFTER_S = 3;
    public const int LOG_MAX_BYTES = 5 * 1024 * 1024;
    public const int LOG_KEEP_BYTES = 1024 * 1024;
    public const int LOGS_KEPT = 50;
    /** How much of the worker's log goes with a crash or a timeout */
    public const int TAIL_BYTES = 4096;

    /** @var array<int, LeasedJob> waiting for a worker, by job id, in order */
    private array $queued = [];
    /** @var array<string, Batch> by batch id */
    private array $running = [];
    /** @var array<string, array{string, WorkerSpec}> `<project>/<code>` → the workspace that is ready */
    private array $ready = [];
    private int $sequence = 0;
    /** @var array<string, int> by run: the {@see $sequence} of its latest batch */
    private array $lastBatch = [];
    private ?string $heldSnapshot = null;
    private bool $corruptHeld = false;
    private bool $corruptRate = false;
    private bool $heldUnavailable = false;
    private bool $rateUnavailable = false;
    /** @var list<int> completion timestamps for the rolling ten-minute throughput estimate */
    private array $completedAt = [];

    public function __construct(
        private readonly string $batchDir,
        private readonly string $logDir,
        private readonly string $client,
        private readonly Outbox $outbox,
        private readonly System $system,
        private readonly Clock $clock,
        private readonly Log $log,
        /** @var \Closure(int): ?int the resident MB of a process */
        private readonly \Closure $rssMb,
    ) {
    }

    /** Clears the batch files a killed agent left: a new batch must never read an old result. */
    public function reset(): void
    {
        foreach (self::files("{$this->batchDir}/*.jsonl") as $file) {
            @unlink($file);
        }
        $heldFile = dirname($this->batchDir) . '/held.json';
        if (is_file($heldFile)) {
            try {
                $rows = json_decode((string) file_get_contents($heldFile), true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($rows) || !array_is_list($rows)) {
                    throw new \JsonException('held jobs must be a JSON list');
                }
                foreach ($rows as $row) {
                    $job = LeasedJob::fromArray($row, 'held job');
                    $this->queued[$job->job] = $job;
                }
                $this->heldSnapshot = json_encode($rows, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                $this->corruptHeld = true;
                $this->heldUnavailable = !$this->quarantine($heldFile);
            }
        }
        $this->loadRate();
    }

    /**
     * Takes leased jobs. Nothing of a code starts before {@see prepared()}. A job held already (its
     * lease expired and came back to us) only gets its new attempt number.
     *
     * @param list<LeasedJob> $jobs
     */
    public function add(array $jobs): void
    {
        $held = [];
        foreach ($this->heldCodes() as $code) {
            $held["{$code->project}/{$code->code}"] = true;
        }
        foreach ($jobs as $job) {
            // A code with nothing held may have been purged since: it is prepared again
            if (!isset($held[self::key($job)])) {
                unset($this->ready[self::key($job)]);
            }
            foreach ($this->running as $batch) {
                if (isset($batch->jobs[$job->job])) {
                    $batch->jobs[$job->job] = $job;
                    continue 2;
                }
            }
            $this->queued[$job->job] = $job;
        }
        $this->persistHeld();
    }

    /** The code's workspace is ready: its jobs may start. */
    public function prepared(string $project, string $code, string $dir): void
    {
        try {
            $this->ready["{$project}/{$code}"] = [$dir, WorkerSpec::fromDir($dir)];
        } catch (WorkspaceException $e) {
            $this->log->warn('workspace_failed', "{$project}/{$code}: {$e->getMessage()}");
            $this->setupFailed($project, $code, $e->getMessage());
        }
    }

    /** No game of this code can be played here: each queued job gets a `setup` error. */
    public function setupFailed(string $project, string $code, string $why): void
    {
        unset($this->ready["{$project}/{$code}"]);
        $unplayed = [];
        foreach ($this->queued as $id => $job) {
            if (self::key($job) === "{$project}/{$code}") {
                $unplayed[] = $this->errorResult($job, ErrorKind::Setup, $why);
                unset($this->queued[$id]);
            }
        }
        $this->outbox->addAll($unplayed);
        $this->persistHeld();
    }

    /**
     * Reads new results, ends what has ended, kills what is over time, and starts batches while
     * fewer than `$target` workers run.
     *
     * @param bool $mayStart false while no MySQL answers
     * @param \Closure(): bool $stopping true once the agent was told to stop: Ctrl-C and systemd signal
     *        the workers too, and their death then is no crash
     */
    public function tick(int $target, bool $mayStart, \Closure $stopping): void
    {
        $now = $this->clock->now()->getTimestamp();
        foreach ($this->running as $id => $batch) {
            $alive = $batch->process->running();
            // After the look at the process: what it wrote before it ended is all there
            $this->read($batch);
            if (!$alive) {
                if (!$stopping()) {
                    unset($this->running[$id]);
                    $this->finish($batch);
                }
                continue;
            }
            $this->capLog($batch);
            $job = $batch->current();
            if ($batch->killed) {
                if ($now >= $batch->killAt) {
                    $batch->process->signal(SIGKILL);
                }
            } elseif ($job !== null && $now - $batch->since >= $job->jobTimeoutS) {
                $this->log->warn('job_timeout', "Job {$job->job} ({$job->name}) has no result after {$job->jobTimeoutS} s: killing its worker");
                $batch->timedOut = $job->job;
                $this->kill($batch);
            }
        }
        while ($mayStart && !$stopping() && count($this->running) < $target && $this->startNext($target)) {
        }
    }

    /**
     * E5's critical-memory path: kill the newest worker that isn't already being stopped. All its
     * unfinished jobs get `error {kind: memory}` when it exits (§4.4: no attempt is counted).
     * Null means there was no new worker to kill, so the guard must not count a kill.
     *
     * @return array{pid: int, jobs: list<int>}|null the process and its unfinished jobs
     */
    public function killNewestForMemory(): ?array
    {
        foreach (array_reverse($this->running) as $batch) {
            // The guard runs before the normal reap: an already-dead worker is not another kill.
            if ($batch->killed || !$batch->process->running()) {
                continue;
            }
            $batch->memoryKilled = true;
            // At the critical memory floor, waiting through SIGTERM's grace period can
            // leave the machine thrashing and let another sample kill another worker.
            $batch->killed = true;
            $batch->killAt = $this->clock->now()->getTimestamp();
            $batch->process->signal(SIGKILL);

            return ['pid' => $batch->process->pid, 'jobs' => array_keys($batch->jobs)];
        }

        return null;
    }

    /** Stop all remaining held work when the guard trips its self-pause circuit breaker. */
    public function pauseForMemory(): void
    {
        $unplayed = [];
        foreach ($this->queued as $job) {
            $unplayed[] = $this->errorResult($job, ErrorKind::Memory, 'The agent paused because repeated workers were killed by memory pressure');
        }
        $this->outbox->addAll($unplayed);
        $this->queued = [];
        foreach ($this->running as $batch) {
            if ($batch->killed || !$batch->process->running()) {
                continue;
            }
            $batch->memoryKilled = true;
            $batch->killed = true;
            $batch->killAt = $this->clock->now()->getTimestamp();
            $batch->process->signal(SIGKILL);
        }
    }

    /**
     * `cancel_jobs`: queued ones are dropped at once; a worker playing a batch with one of them is
     * killed, and its other games are batched again.
     *
     * @param list<int> $ids
     */
    public function cancel(array $ids): void
    {
        $cancelled = [];
        foreach ($ids as $id) {
            if (isset($this->queued[$id])) {
                $cancelled[] = $this->cancelledResult($this->queued[$id]);
                unset($this->queued[$id]);
                continue;
            }
            foreach ($this->running as $batch) {
                if (isset($batch->jobs[$id])) {
                    $batch->cancelled[$id] = true;
                    if (!$batch->killed) {
                        $this->kill($batch);
                    }
                }
            }
        }
        $this->outbox->addAll($cancelled);
        $this->persistHeld();
    }

    /**
     * §4.3's goodbye, step 2: SIGTERM, SIGKILL after 3 s, and no result for the games cut off. Games
     * finished meanwhile are read; the rest stay held.
     *
     * @param bool $giveBack for an update with `mode: now` (§7.7): the games cut off get
     *        `error {kind: memory}` instead, which re-queues them without counting an attempt
     */
    public function shutdown(Runtime $runtime, bool $giveBack = false): void
    {
        foreach ($this->running as $batch) {
            $batch->process->signal(SIGTERM);
        }
        for ($i = 0; $i < self::SHUTDOWN_KILL_AFTER_S * 10 && $this->anyAlive(); $i++) {
            $runtime->sleep(0.1);
        }
        foreach ($this->running as $batch) {
            $batch->process->signal(SIGKILL);
            $this->read($batch);
            foreach ($batch->jobs as $id => $job) {
                if ($giveBack) {
                    $this->error($job, ErrorKind::Memory, 'The agent stopped this worker to update itself');
                } else {
                    $this->queued[$id] = $job;
                }
            }
            $this->removeFiles($batch);
        }
        $this->running = [];
        $this->persistHeld();
    }

    /** @return list<int> jobs queued or running */
    public function held(): array
    {
        $ids = array_keys($this->queued);
        foreach ($this->running as $batch) {
            $ids = [...$ids, ...array_keys($batch->jobs)];
        }

        return $ids;
    }

    /** @return list<LeasedJob> */
    public function heldJobs(): array
    {
        $jobs = array_values($this->queued);
        foreach ($this->running as $batch) {
            $jobs = [...$jobs, ...array_values($batch->jobs)];
        }

        return $jobs;
    }

    public function forgetHeld(): void
    {
        foreach ($this->running as $batch) {
            if ($batch->process->running()) {
                $batch->process->signal(SIGKILL);
            }
            $this->removeFiles($batch);
        }
        $this->queued = [];
        $this->running = [];
        $this->persistHeld();
    }

    /** Games per minute over the rolling ten-minute window; saved across restarts. */
    public function ratePerMinute(int $now, float $fallback): float
    {
        $this->completedAt = array_values(array_filter($this->completedAt, static fn(int $at): bool => $at > $now - 600));
        if ($this->completedAt === []) {
            return $fallback;
        }

        $minutes = max(1.0, min(10.0, ($now - min($this->completedAt)) / 60));

        return count($this->completedAt) / $minutes;
    }

    public function recoverableDataWasCorrupt(): bool
    {
        return $this->corruptHeld || $this->corruptRate;
    }

    /** Remove restored jobs with no local workspace; stop extending their leases so they requeue. */
    public function releaseQueuedCode(string $project, string $code): int
    {
        $removed = 0;
        foreach ($this->queued as $id => $job) {
            if (self::key($job) === "{$project}/{$code}") {
                unset($this->queued[$id]);
                $removed++;
            }
        }
        if ($removed > 0) {
            $this->persistHeld();
        }

        return $removed;
    }

    /** @return list<ProjectCode> the codes of the held jobs */
    public function heldCodes(): array
    {
        $codes = [];
        $jobs = array_values($this->queued);
        foreach ($this->running as $batch) {
            $jobs = [...$jobs, ...array_values($batch->jobs)];
        }
        foreach ($jobs as $job) {
            $codes[self::key($job)] = new ProjectCode($job->project, $job->code);
        }

        return array_values($codes);
    }

    /** @return list<RunningJob> one per worker: the game it is playing */
    public function running(): array
    {
        $running = [];
        foreach ($this->running as $batch) {
            $job = $batch->current();
            if ($job !== null) {
                $running[] = new RunningJob($job->job, $batch->process->pid, (float) (($this->rssMb)($batch->process->pid) ?? 0), Time::format(new \DateTimeImmutable("@{$batch->since}")));
            }
        }

        return $running;
    }

    /** @return list<int> */
    public function pids(): array
    {
        return array_values(array_map(static fn(Batch $b): int => $b->process->pid, $this->running));
    }

    /**
     * How many games the next batch takes, `$max` (`batch_size`) at most. Always filling batches gave a
     * run of 10 games to one worker while 19 had nothing to do (2026-12-22). So no more than:
     * - an even share of the waiting games for each free worker: none of them is left without one;
     * - an even share of all unfinished games for each of the `$target` workers. At the end of a big
     *   run workers get free one at a time, and the first must not take what the others could play.
     *
     * @param int $waiting games ready to start
     */
    private function batchSize(int $waiting, int $target, int $max): int
    {
        $playing = array_sum(array_map(static fn(Batch $b): int => count($b->jobs), $this->running));
        $free = $target - count($this->running);

        return min($max, (int) ceil($waiting / $free), (int) ceil(($waiting + $playing) / $target));
    }

    /**
     * The run the next worker plays, by the server's rule for leases (§4.5 step 2), with workers in place
     * of leased jobs: higher priority first, then the fewest workers per unit of weight, then the run
     * whose latest batch started longest ago (so one worker alternates), then the oldest held.
     * Without it, a run started while the agent held an hour of another waited for all of it (2026-12-24).
     *
     * @param non-empty-array<int, LeasedJob> $waiting
     */
    private function nextRun(array $waiting): string
    {
        $workers = [];
        foreach ($this->running as $batch) {
            $workers[$batch->run] = ($workers[$batch->run] ?? 0) + 1;
        }
        $runs = [];
        foreach ($waiting as $job) {
            $runs[$job->run] ??= [
                -$job->priority,
                $job->weight > 0 ? ($workers[$job->run] ?? 0) / $job->weight : INF,
                $this->lastBatch[$job->run] ?? 0,
            ];
        }
        asort($runs); // stable: equals stay in the order they were leased

        return array_key_first($runs);
    }

    /** Starts a batch of the run whose turn it is ({@see nextRun()}); false when no game is ready. */
    private function startNext(int $target): bool
    {
        $waiting = array_filter($this->queued, fn(LeasedJob $job): bool => isset($this->ready[self::key($job)]));
        if ($waiting === []) {
            return false;
        }
        $run = $this->nextRun($waiting);
        $first = array_find($waiting, static fn(LeasedJob $job): bool => $job->run === $run);
        assert($first !== null);
        // One process has one environment, and the games of a replay run have their own (G4)
        $jobs = array_slice(
            array_filter($waiting, static fn(LeasedJob $job): bool => $job->run === $run && $job->code === $first->code && $job->env === $first->env),
            0,
            $this->batchSize(count($waiting), $target, $first->batchSize),
            preserve_keys: true,
        );
        [$dir, $spec] = $this->ready[self::key($first)];
        $now = $this->clock->now();
        $batch = $now->format('Ymd-His') . '-' . ++$this->sequence;
        $this->lastBatch[$run] = $this->sequence;
        $this->queued = array_diff_key($this->queued, $jobs);
        try {
            if (!$this->system->ensureDir($this->batchDir) || !$this->system->ensureDir($this->logDir)) {
                throw new \RuntimeException("Cannot create {$this->batchDir} and {$this->logDir}");
            }
            $lines = '';
            foreach ($jobs as $job) {
                $lines .= Json::encode((new JobLine($job->job, $job->name, $job->data))->toArray(), "job {$job->job}") . "\n";
            }
            if (@file_put_contents($this->jobsFile($batch), $lines) === false) {
                throw new \RuntimeException("Cannot write {$this->jobsFile($batch)}");
            }
            $process = WorkerProcess::start($spec->command, $dir, [
                ...$spec->env,
                ...$first->env,
                'BOTFARM_JOBS' => $this->jobsFile($batch),
                'BOTFARM_RESULTS' => $this->resultsFile($batch),
                'BOT_RUN' => substr($first->run, (int) strrpos($first->run, '/') + 1),
                'BOT_CODE' => $first->code,
                'HARNESS_DB_SCHEMA' => $spec->schemaPrefix,
                'BOTFARM_CLIENT' => $this->client,
            ], $this->logFile($batch));
        } catch (\RuntimeException $e) {
            $this->log->error('worker_start_failed', $e->getMessage());
            foreach ($jobs as $job) {
                $this->error($job, ErrorKind::Setup, $e->getMessage());
            }

            return true;
        }
        $this->running[$batch] = new Batch($batch, $run, $jobs, $process, $now->getTimestamp());

        return true;
    }

    private function read(Batch $batch): void
    {
        $text = @file_get_contents($this->resultsFile($batch->id), false, null, $batch->offset);
        // Whole lines only: the last one may still be on its way
        $end = $text === false ? false : strrpos($text, "\n");
        if ($text === false || $end === false) {
            return;
        }
        $batch->offset += $end + 1;
        foreach (explode("\n", substr($text, 0, $end)) as $line) {
            try {
                $result = KitResult::fromArray(Json::decode($line, 'a result line'));
            } catch (\JsonException | ProtocolException $e) {
                $this->log->warn('bad_result_line', "Batch {$batch->id}: {$e->getMessage()}");
                continue;
            }
            $job = $batch->jobs[$result->job] ?? null;
            if ($job === null) {
                $this->log->warn('bad_result_line', "Batch {$batch->id}: a result for job {$result->job}, which it is not playing");
                continue;
            }
            $rss = ($this->rssMb)($batch->process->pid);
            $this->outbox->add(new JobResult(
                $job->job, $job->attempt, ResultStatus::from($result->status->value), $this->now(),
                $result->entry, $result->failure, null, $result->peakMb, $rss === null ? null : (float) $rss, $result->durationMs,
            ));
            unset($batch->jobs[$job->job]);
            $batch->since = $this->clock->now()->getTimestamp();
            $this->recordCompletion();
            $this->persistHeld();
        }
    }

    /** The worker has ended: answer for the games without a result. */
    private function finish(Batch $batch): void
    {
        $cancelled = [];
        foreach (array_keys($batch->cancelled) as $id) {
            if (isset($batch->jobs[$id])) {
                $cancelled[] = $this->cancelledResult($batch->jobs[$id]);
                unset($batch->jobs[$id]);
            }
        }
        $this->outbox->addAll($cancelled);
        if ($batch->memoryKilled) {
            // Unlike a crash, this is not one game's fault: every unfinished job is re-queued by
            // the server as a memory error, without using up an attempt (§4.4, §7.2 E5).
            foreach ($batch->jobs as $job) {
                $this->error($job, ErrorKind::Memory, 'The agent killed this worker because available memory was below the critical floor');
            }
            $batch->jobs = [];
        }
        $blamed = $batch->timedOut !== null ? ($batch->jobs[$batch->timedOut] ?? null) : ($batch->killed ? null : $batch->current());
        if ($blamed !== null) {
            [$kind, $why] = $batch->timedOut !== null
                ? [ErrorKind::Timeout, "No result after {$blamed->jobTimeoutS} s"]
                : [ErrorKind::Crash, "The worker ended with {$batch->process->ended()} and no result"];
            if ($kind === ErrorKind::Crash) {
                $this->log->warn('worker_crash', "Job {$blamed->job} ({$blamed->name}): {$why}");
            }
            $this->error($blamed, $kind, "{$why}\n" . $this->tail($batch));
            unset($batch->jobs[$blamed->job]);
        }
        // The rest goes first in line
        $this->queued = $batch->jobs + $this->queued;
        $this->removeFiles($batch);
        $this->persistHeld();
        $this->pruneLogs();
    }

    private function kill(Batch $batch): void
    {
        $batch->killed = true;
        $batch->killAt = $this->clock->now()->getTimestamp() + self::KILL_AFTER_S;
        $batch->process->signal(SIGTERM);
    }

    private function anyAlive(): bool
    {
        return array_any($this->running, static fn(Batch $b): bool => $b->process->running());
    }

    private function error(LeasedJob $job, ErrorKind $kind, string $text): void
    {
        $this->outbox->add($this->errorResult($job, $kind, $text));
        $this->recordCompletion();
    }

    /** On its own for the games that never started: they go out together, and don't count in the rate. */
    private function errorResult(LeasedJob $job, ErrorKind $kind, string $text): JobResult
    {
        return new JobResult($job->job, $job->attempt, ResultStatus::Error, $this->now(), error: new JobError($kind, $text));
    }

    /** Not counted in the rate: a stopped run would make this client look many times faster for 10 min. */
    private function cancelledResult(LeasedJob $job): JobResult
    {
        return new JobResult($job->job, $job->attempt, ResultStatus::Cancelled, $this->now());
    }

    /** The log's last 4 KB, as valid UTF-8 (it goes into JSON). */
    private function tail(Batch $batch): string
    {
        $file = $this->logFile($batch->id);
        clearstatcache(true, $file);
        $size = (int) @filesize($file);

        return mb_scrub((string) @file_get_contents($file, false, null, max(0, $size - self::TAIL_BYTES)), 'UTF-8');
    }

    /** A game gone wild must not fill the disk: past 5 MB only the last MB stays. */
    private function capLog(Batch $batch): void
    {
        $file = $this->logFile($batch->id);
        clearstatcache(true, $file);
        if ((int) @filesize($file) <= self::LOG_MAX_BYTES) {
            return;
        }
        $tail = (string) @file_get_contents($file, false, null, (int) filesize($file) - self::LOG_KEEP_BYTES);
        file_put_contents($file, "[cut by the agent]\n{$tail}");
    }

    private function pruneLogs(): void
    {
        $age = [];
        foreach (self::files("{$this->logDir}/*.log") as $file) {
            $age[$file] = (int) filemtime($file);
        }
        arsort($age);
        $inUse = array_map(fn(string $id): string => $this->logFile($id), array_keys($this->running));
        foreach (array_slice(array_keys($age), self::LOGS_KEPT) as $file) {
            if (!in_array($file, $inUse, true)) {
                @unlink($file);
            }
        }
    }

    private function removeFiles(Batch $batch): void
    {
        @unlink($this->jobsFile($batch->id));
        @unlink($this->resultsFile($batch->id));
    }

    private function jobsFile(string $batch): string
    {
        return "{$this->batchDir}/{$batch}.jobs.jsonl";
    }

    private function resultsFile(string $batch): string
    {
        return "{$this->batchDir}/{$batch}.results.jsonl";
    }

    private function logFile(string $batch): string
    {
        return "{$this->logDir}/{$batch}.log";
    }

    private function now(): string
    {
        return Time::format($this->clock->now());
    }

    /** @return list<string> */
    private static function files(string $pattern): array
    {
        $found = glob($pattern);

        return $found === false ? [] : $found;
    }

    private static function key(LeasedJob $job): string
    {
        return "{$job->project}/{$job->code}";
    }

    private function persistHeld(): void
    {
        if ($this->heldUnavailable) {
            return;
        }
        $file = dirname($this->batchDir) . '/held.json';
        $json = json_encode(array_map(static fn(LeasedJob $j) => $j->toArray(), $this->heldJobs()), JSON_THROW_ON_ERROR);
        if ($json === $this->heldSnapshot) {
            return;
        }
        self::atomicWrite($file, $json);
        $this->heldSnapshot = $json;
    }

    private function recordCompletion(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $this->completedAt[] = $now;
        $this->completedAt = array_values(array_filter($this->completedAt, static fn(int $at): bool => $at > $now - 600));
        if (!$this->rateUnavailable) {
            self::atomicWrite(dirname($this->batchDir) . '/rate.json', json_encode($this->completedAt, JSON_THROW_ON_ERROR));
        }
    }

    private function loadRate(): void
    {
        $file = dirname($this->batchDir) . '/rate.json';
        if (!is_file($file)) {
            return;
        }
        try {
            $data = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($data) || !array_is_list($data) || array_filter($data, 'is_int') !== $data) {
                throw new \JsonException('rate history must be a list of timestamps');
            }
            $now = $this->clock->now()->getTimestamp();
            $this->completedAt = array_values(array_filter($data, static fn(int $at): bool => $at > $now - 600));
        } catch (\Throwable) {
            $this->corruptRate = true;
            $this->rateUnavailable = !$this->quarantine($file);
        }
    }

    private function quarantine(string $file): bool
    {
        return @rename($file, $file . '.corrupt.' . gmdate('YmdHis') . '.' . bin2hex(random_bytes(3)));
    }

    private static function atomicWrite(string $file, string $contents): void
    {
        $dir = dirname($file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create spool directory {$dir}");
        }
        $tmp = $file . '.tmp';
        $stream = @fopen($tmp, 'wb');
        if ($stream === false) {
            throw new \RuntimeException("Cannot open spool temp file {$tmp}");
        }
        $written = fwrite($stream, $contents);
        $ok = $written === strlen($contents) && fflush($stream) && (!function_exists('fsync') || fsync($stream));
        fclose($stream);
        if (!$ok || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot persist spool file {$file}");
        }
        @chmod($file, 0600);
    }
}
