<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workers;

use Botfarm\Agent\Backoff;
use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Guard\MemoryGuard;
use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Runtime\Runtime;
use Botfarm\Agent\Tasks;
use Botfarm\Agent\Workspace\WorkspaceException;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\AgentState;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Common\Protocol\ProjectCode;
use Botfarm\Common\Protocol\ResultsRequest;
use Botfarm\Common\Protocol\RunningJob;

/**
 * Everything about jobs (PLAN.md §7.2): lease when a worker would be idle, prepare the code, feed the
 * {@see Pool}, and send the results. The {@see \Botfarm\Agent\Agent} calls it each tick and asks it
 * what to put in the heartbeat.
 */
final class Work
{
    /** Asked again this long after a lease that gave nothing */
    public const int LEASE_IDLE_S = 5;
    /** And this long after a code couldn't be prepared, so its jobs' 3 attempts aren't gone in seconds */
    public const int LEASE_AFTER_SETUP_FAILURE_S = 30;
    private int $nextLeaseAt = 0;
    private int $nextPostAt = 0;
    /** Results to send one at a time, after the server refused a whole request */
    private int $oneByOne = 0;
    private bool $draining = false;
    /** Before `power_off`: as draining, but apart from it, so that giving up leaves a `drain` in force */
    private bool $finishing = false;
    private bool $standBy = false;
    private ?float $currentRatePerMinute = null;
    private readonly Backoff $leaseBackoff;
    private readonly Backoff $postBackoff;

    public function __construct(
        private readonly Pool $pool,
        private readonly Outbox $outbox,
        private readonly Workspaces $workspaces,
        private readonly ServerApi $api,
        private readonly HostInfo $host,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly ?MemoryGuard $guard = null,
    ) {
        $this->leaseBackoff = new Backoff();
        $this->postBackoff = new Backoff();
    }

    public function start(): void
    {
        $this->pool->reset();
        if ($this->outbox->recoverableDataWasCorrupt() || $this->pool->recoverableDataWasCorrupt()) {
            $this->log->error('spool_corrupt', 'A corrupt spool was detected and quarantined when possible; affected leases or results may be reissued');
        }
        foreach ($this->pool->heldCodes() as $code) {
            $dir = $this->workspaces->path($code->project, $code->code);
            if (is_file("{$dir}/.ready")) {
                $this->pool->prepared($code->project, $code->code, $dir);
            } else {
                $released = $this->pool->releaseQueuedCode($code->project, $code->code);
                $this->log->warn('workspace_missing_on_resume', "Released {$released} restored job(s) for {$code->project}/{$code->code}; the server will requeue them when their leases expire");
            }
        }
        $this->workspaces->gc($this->pool->heldCodes());
    }

    /**
     * @param ?ClientSettings $settings from the last heartbeat reply; null before the first
     * @param bool $mayLease the server answered the last heartbeat and the disk is not short
     * @param bool $mysqlUp
     * @param \Closure(): bool $stopping
     */
    public function tick(?ClientSettings $settings, bool $mayLease, bool $mysqlUp, Tasks $tasks, \Closure $stopping): void
    {
        // E5's guard applies the memory-sized automatic target and its pressure reductions.
        $target = $this->guard?->target($settings) ?? ($settings->maxWorkers ?? 2 * $this->host->threads);
        $now = $this->clock->now()->getTimestamp();
        $this->currentRatePerMinute = $this->pool->ratePerMinute($now, $target * 2.0);
        $this->pool->tick($target, $mysqlUp && !$this->standBy && ($this->guard?->mayStart() ?? true), $stopping);
        if ($this->outbox->count() > 0 && $now >= $this->nextPostAt) {
            $tasks->start('results', fn() => $this->post());
        }
        if ($settings === null || $settings->paused || $target === 0 || $this->draining || $this->finishing || $this->standBy || !$mayLease || !$mysqlUp
            || ($this->guard !== null && !$this->guard->allowsLeasing()) || $now < $this->nextLeaseAt) {
            return;
        }
        $held = count($this->pool->held());
        $ratePerMinute = $this->currentRatePerMinute ?? ($target * 2.0);
        $desired = count($this->pool->running()) + (int) ceil($ratePerMinute * $settings->offlineBufferMin);
        // A zero-want poll still lets the server top up runs with offline_hours.
        $want = max(0, $desired - $held);
        $tasks->start('lease', fn() => $this->lease($want));
    }

    /** @return array{pid: int, jobs: list<int>}|null */
    public function killNewestForMemory(): ?array
    {
        return $this->pool->killNewestForMemory();
    }

    /** @param list<int> $jobs */
    public function cancel(array $jobs): void
    {
        $this->pool->cancel($jobs);
    }

    /** `drain` and `undrain`: no new leases; what is held is finished. */
    public function drain(bool $drain): void
    {
        $this->draining = $drain;
    }

    /** H6: finish what is held and take nothing new, because the computer is about to go off. */
    public function finish(bool $finish): void
    {
        $this->finishing = $finish;
    }

    /**
     * An update waits for the running batches (§7.7): no new leases and no new batches. Unlike
     * `drain`, the held jobs that haven't started stay held, for the new version.
     */
    public function standBy(bool $standBy): void
    {
        $this->standBy = $standBy;
    }

    /** No worker runs */
    public function quiet(): bool
    {
        return $this->pool->pids() === [];
    }

    /** Removes the workspaces no held job needs: how many, or null while one is being made. */
    public function purge(?string $project): ?int
    {
        // A sweep would take the vendor from under the workspace being made
        if ($this->workspaces->preparing() !== null) {
            return null;
        }

        return count($this->workspaces->purge($project, $this->pool->heldCodes()));
    }

    public function state(): AgentState
    {
        if (($this->guard?->paused() ?? false)) {
            return AgentState::MemoryPaused;
        }
        $held = $this->pool->held() !== [];

        return match (true) {
            $this->workspaces->preparing() !== null && $this->pool->pids() === [] => AgentState::Preparing,
            $held && ($this->draining || $this->finishing) => AgentState::Draining,
            $held => AgentState::Working,
            default => AgentState::Idle,
        };
    }

    /**
     * For the heartbeat: jobs whose lease must go on. Those played but not yet taken by the server
     * are among them.
     *
     * @return list<int>
     */
    public function held(): array
    {
        if (($this->guard?->paused() ?? false)) {
            return $this->outbox->jobIds();
        }
        return array_values(array_unique([...$this->pool->held(), ...$this->outbox->jobIds()]));
    }

    public function pauseForMemory(): void
    {
        $this->pool->pauseForMemory();
    }

    /** @return list<RunningJob> */
    public function running(): array
    {
        return $this->pool->running();
    }

    /** @return list<ProjectCode> */
    public function ready(): array
    {
        return $this->workspaces->ready();
    }

    /** Results waiting to be sent */
    public function spooled(): int
    {
        return $this->outbox->count();
    }

    /** Retry any durable result spool immediately. */
    public function flushSpool(): void
    {
        $this->nextPostAt = 0;
        $this->postBackoff->reset();
        $this->oneByOne = 0;
    }

    public function ratePerMinute(): float
    {
        return $this->currentRatePerMinute ?? 4.0 * $this->host->threads;
    }

    /** The server accepted a shutdown goodbye and released these leases. */
    public function shutdownAccepted(): void
    {
        $this->pool->forgetHeld();
    }

    /** §4.3's goodbye, steps 2 and 3: stop the workers, then one try at sending what is finished. */
    public function shutdown(Runtime $runtime, float $timeoutS, bool $giveBack = false): void
    {
        $this->pool->shutdown($runtime, $giveBack);
        if ($this->outbox->count() > 0) {
            $this->post($timeoutS);
        }
    }

    private function post(float $timeoutS = ServerApi::TIMEOUT_S): void
    {
        $batch = $this->outbox->batch($this->oneByOne > 0 ? 1 : ResultsRequest::MAX_RESULTS);
        try {
            $reply = $this->api->results(new ResultsRequest($batch), $timeoutS);
        } catch (ApiException $e) {
            if ($e->errorCode !== 'bad_request') {
                $this->nextPostAt = $this->clock->now()->getTimestamp() + $this->postBackoff->next();
                $this->log->info('results_failed', "Results not sent: {$e->errorCode}; trying again");
            } elseif (count($batch) > 1) {
                // One of them breaks the contract: find it, so it doesn't hold up the others for ever
                $this->oneByOne = count($batch);
            } else {
                $this->log->error('result_dropped', "The server cannot read the result of job {$batch[0]->job}: {$e->getMessage()}");
                $this->sent(1);
            }

            return;
        }
        $this->postBackoff->reset();
        foreach ($reply->rejected as $rejected) {
            $this->log->warn('result_rejected', "The server rejected the result of job {$rejected->job}: {$rejected->reason}");
        }
        $this->sent(count($batch));
    }

    private function sent(int $count): void
    {
        $this->outbox->drop($count);
        $this->oneByOne = max(0, $this->oneByOne - $count);
    }

    private function lease(int $want): void
    {
        try {
            $reply = $this->api->lease(new LeaseRequest($want, $this->workspaces->ready()));
        } catch (ApiException $e) {
            $this->nextLeaseAt = $this->clock->now()->getTimestamp() + $this->leaseBackoff->next();
            $this->log->info('lease_failed', "Lease failed: {$e->errorCode}");

            return;
        }
        $this->leaseBackoff->reset();
        if ($reply->jobs === []) {
            $this->nextLeaseAt = $this->clock->now()->getTimestamp() + self::LEASE_IDLE_S;

            return;
        }
        // Held from now on, so the heartbeats keep their leases while the code is fetched
        $this->pool->add($reply->jobs);
        $this->prepare($reply);
        $this->workspaces->gc($this->pool->heldCodes());
    }

    private function prepare(LeaseResponse $reply): void
    {
        $codes = [];
        foreach ($reply->jobs as $job) {
            $codes["{$job->project}/{$job->code}"] = [$job->project, $job->code];
        }
        foreach ($codes as $key => [$project, $code]) {
            try {
                $bundle = $reply->bundles[$key] ?? throw new WorkspaceException("The lease has no bundle for {$key}");
                $this->pool->prepared($project, $code, $this->workspaces->ensure($project, $code, $bundle, $this->host));
            } catch (WorkspaceException $e) {
                $this->nextLeaseAt = $this->clock->now()->getTimestamp() + self::LEASE_AFTER_SETUP_FAILURE_S;
                $this->pool->setupFailed($project, $code, $e->getMessage());
            }
        }
    }
}
