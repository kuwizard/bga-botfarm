<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Scheduler;

use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Common\Protocol\ResultsRequest;
use Botfarm\Common\Protocol\ResultsResponse;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Scheduler\ResultIngest;
use Botfarm\Server\Scheduler\RunLifecycle;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Job;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Store\StoreTestCase;

/** Projects with real manifests, bundled codes, runs of N games, and enrolled-looking clients. */
abstract class SchedulerTestCase extends StoreTestCase
{
    protected Scheduler $scheduler;
    protected ResultIngest $ingest;
    protected RunLifecycle $lifecycle;
    protected Jobs $jobs;
    protected Runs $runs;
    private int $runSecond = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->scheduler = new Scheduler($this->store, $this->clock);
        $this->ingest = new ResultIngest($this->store, $this->clock);
        $this->lifecycle = new RunLifecycle($this->store);
        $this->jobs = new Jobs($this->store);
        $this->runs = new Runs($this->store);
    }

    /**
     * §4.1's manifest, trimmed to what the server reads, with changes.
     *
     * @param array<string, mixed> $change merged recursively
     * @return array<string, mixed>
     */
    protected static function manifest(string $name, array $change = []): array
    {
        return array_replace_recursive([
            'name' => $name,
            'requires' => ['php' => '>=8.4', 'extensions' => ['mysqli', 'mbstring'], 'mysql' => '8.4'],
            'bot' => ['batch_size' => 10, 'job_timeout_s' => 1800, 'worker_budget_mb' => 300],
            'results' => ['tally' => ['round', 'end']],
        ], $change);
    }

    /**
     * A project with one bundled code.
     *
     * @param array<string, mixed> $manifest
     * @return array{int, int} project id, code id
     */
    protected function bundledProject(string $name, array $manifest = [], bool $bundled = true): array
    {
        $projectId = (new Projects($this->store))->add($name, ucfirst($name), "/Users/p/BGA/{$name}", self::manifest($name, $manifest), $this->clock->now());
        $codes = new Codes($this->store);
        $codeId = $codes->add($projectId, '0123456789', str_repeat('a', 40), str_repeat('b', 40), $this->clock->now());
        if ($bundled) {
            if ($codes->vendor('vk1') === null) {
                $codes->addVendor('vk1', str_repeat('d', 64), 5000, $this->clock->now());
            }
            $codes->setBundle($codeId, str_repeat('c', 64), 1234, 'vk1');
        }

        return [$projectId, $codeId];
    }

    /**
     * A run of `$games` games, seeds 1…N.
     *
     * @param array<string, mixed> $options passed to Runs::create by name
     */
    protected function makeRun(string $project, int $games, array $options = []): string
    {
        $existing = (new Projects($this->store))->byName($project);
        if ($existing === null) {
            [$projectId, $codeId] = $this->bundledProject($project);
        } else {
            $projectId = $existing->id;
            $codeId = (new Codes($this->store))->find($projectId, '0123456789')->id ?? throw new \LogicException('no code');
        }
        $id = sprintf('%s/20261205-12%04d', $project, $this->runSecond++);
        $this->runs->create($id, $projectId, $codeId, "1-{$games}", $games, $this->clock->now(), ...$options);
        $this->jobs->insertMany($id, array_map(
            static fn(int $seed): array => ['name' => "2p, seed {$seed}", 'data' => [2, $seed], 'seed' => $seed],
            $games === 0 ? [] : range(1, $games),
        ));

        return $id;
    }

    /**
     * A client as enrolled, with changed settings or info.
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $info
     */
    protected function agent(string $name, array $settings = [], array $info = []): Client
    {
        $baseInfo = array_diff_key(Fixtures::enroll(), array_flip(['enroll_token', 'name', 'location', 'agent_version']));
        $id = (new Clients($this->store))->add(
            $name, null, hash('sha256', $name), array_replace($baseInfo, $info), array_replace(Enrollment::DEFAULT_SETTINGS, $settings), $this->clock->now(),
        );

        return $this->getClient($id);
    }

    /**
     * The client has played one game of the project, taking this long: what its speed is worked out from. Call it
     * after the runs a test counts job ids of, since it makes a finished run of its own.
     */
    protected function timed(Client $client, string $project, float $seconds): void
    {
        $run = $this->makeRun($project, 1);
        $this->runs->setStatus($run, RunStatus::Done);
        $id = $this->jobs->idsInState($run, JobState::Pending)[0];
        $this->jobs->setState([$id], JobState::Done, $this->clock->now());
        (new Results($this->store))->add($id, $client->id, ResultStatus::Pass, null, $this->clock->now(), (int) round($seconds * 1000));
    }

    protected function getClient(int $id): Client
    {
        return (new Clients($this->store))->get($id) ?? throw new \LogicException("No client {$id}");
    }

    protected function lease(Client $client, int $want): LeaseResponse
    {
        return $this->scheduler->lease($client, new LeaseRequest($want, []));
    }

    /** @return list<int> */
    protected function leaseIds(Client $client, int $want): array
    {
        return array_map(static fn($j): int => $j->job, $this->lease($client, $want)->jobs);
    }

    protected function job(int $id): Job
    {
        return $this->jobs->get($id) ?? throw new \LogicException("No job {$id}");
    }

    protected function runStatus(string $runId): RunStatus
    {
        return ($this->runs->get($runId) ?? throw new \LogicException("No run {$runId}"))->status;
    }

    /**
     * A result as the agent would send it: `entry` built from the job's seed.
     *
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    protected function wire(int $jobId, string $status = 'pass', array $change = []): array
    {
        $job = $this->job($jobId);
        $result = ['job' => $jobId, 'attempt' => max(1, $job->attempt), 'status' => $status, 'finished_at' => '2026-12-05T12:00:30Z'];
        if ($status === 'pass' || $status === 'fail') {
            $result['entry'] = ['seed' => $job->seed, 'result' => $status, 'round' => 3, 'end' => 'win'];
            $result['duration_ms'] = 23411;
            $result['peak_mb'] = 143.5;
        }
        if ($status === 'fail') {
            $result['failure'] = Fixtures::failure();
        }
        if ($status === 'error') {
            $result['error'] = ['kind' => 'crash', 'text' => 'PHP Fatal error'];
        }

        return array_replace($result, $change);
    }

    /** @param array<string, mixed> ...$results wire results */
    protected function send(Client $client, array ...$results): ResultsResponse
    {
        return $this->ingest->ingest($client, ResultsRequest::fromArray(['results' => array_values($results)]));
    }

    /** @param array<string, mixed> $change */
    protected function jobResult(int $jobId, string $status = 'pass', array $change = []): JobResult
    {
        return JobResult::fromArray($this->wire($jobId, $status, $change));
    }
}
