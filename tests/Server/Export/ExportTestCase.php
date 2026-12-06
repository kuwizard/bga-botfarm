<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Export;

use Botfarm\Common\FrozenClock;
use Botfarm\Common\Json;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Migrator;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\Store;
use Botfarm\Tests\Server\Bundles\TempDirTestCase;

/** A database, a game repo directory with Nemesis's `botfarm.json` results rules, and real log lines. */
abstract class ExportTestCase extends TempDirTestCase
{
    protected Store $store;
    protected FrozenClock $clock;
    protected string $repo;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::memory();
        $this->clock = new FrozenClock('2026-12-06T09:00:00Z');
        (new Migrator($this->store, $this->clock))->migrate();
        $this->repo = "{$this->dir}/bga-nemesisretaliation";
        mkdir($this->repo);
        $this->project = $this->register();
    }

    /** @param array<string, mixed> $results changes to the manifest's `results` */
    protected function register(array $results = [], ?string $repo = null): Project
    {
        $projects = new Projects($this->store);
        $manifest = ['name' => 'nemesis', 'results' => array_replace([
            'export_dir' => 'tools/bot-runs',
            'tally' => ['round', 'end'],
            'import' => ['name' => '{players}p {variant}, seed {seed}', 'data' => ['players', 'variant', 'seed']],
        ], $results)];
        $id = $projects->add('nemesis', 'Nemesis', $repo ?? $this->repo, $manifest, $this->clock->now());

        return $projects->get($id) ?? throw new \LogicException('no project');
    }

    /** @return list<string> the real lines of `tools/bot-runs/runs.jsonl` the fixtures hold */
    protected static function fixtureLines(): array
    {
        $lines = file(__DIR__ . '/fixtures/runs.jsonl', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return $lines === false ? throw new \RuntimeException('no fixture') : $lines;
    }

    /** Puts the fixture log and the failure files into the repo, as the bot left them. */
    protected function installFixtures(): void
    {
        $this->write($this->repo, [
            'tools/bot-runs/runs.jsonl' => implode("\n", self::fixtureLines()) . "\n",
            'tools/bot-runs/failures/5p-coop-seed8-90afa1ff3a+22d8e3a3.txt' => (string) file_get_contents(__DIR__ . '/fixtures/failures/5p-coop-seed8-90afa1ff3a+22d8e3a3.txt'),
            'tools/bot-runs/failures/1p-first-seed100-5a33116f64.txt' => (string) file_get_contents(__DIR__ . '/fixtures/failures/1p-first-seed100-5a33116f64.txt'),
        ]);
    }

    /**
     * A finished game of a farm run, as the ingest leaves it: job, result, and the failure when it failed.
     *
     * @param array<string, mixed> $entry
     * @return int the job id
     */
    protected function played(string $runId, array $entry, int $clientId, ?string $failureText = null): int
    {
        $runs = new Runs($this->store);
        if ($runs->get($runId) === null) {
            $codes = new Codes($this->store);
            $codeId = $codes->find($this->project->id, '0123456789')->id ?? $codes->add($this->project->id, '0123456789', str_repeat('a', 40), str_repeat('b', 40), $this->clock->now());
            $runs->create($runId, $this->project->id, $codeId, '1-9', 9, $this->clock->now());
        }
        $run = $runs->get($runId) ?? throw new \LogicException('no run');
        $seed = $entry['seed'];
        $jobs = new Jobs($this->store);
        $jobs->insertMany($runId, [['name' => "game {$seed}", 'data' => [$seed], 'seed' => $seed]]);
        $pending = $jobs->idsInState($runId, \Botfarm\Server\Store\JobState::Pending);
        $jobId = $pending[array_key_last($pending)] ?? throw new \LogicException('no job inserted');
        $jobs->setState([$jobId], \Botfarm\Server\Store\JobState::Done, $this->clock->now());
        $failureId = $failureText === null ? null : (new Failures($this->store))->add(
            $this->project->id, $jobId, $run->codeId, $seed, "game {$seed}", [], 'exception', 'LogicException', 'x', null, null, null,
            sha1($failureText), $failureText, [], Failures::SOURCE_FARM, $this->clock->now(),
        );
        (new Results($this->store))->add(
            $jobId, $clientId, $failureText === null ? ResultStatus::Pass : ResultStatus::Fail, $entry, $this->clock->now(), failureId: $failureId,
        );

        return $jobId;
    }

    protected function enrolled(string $name): int
    {
        return (new Clients($this->store))->add($name, null, hash('sha256', $name), ['os' => 'linux'], ['paused' => false], $this->clock->now());
    }

    /** @return array<string, mixed> */
    protected static function decode(string $line): array
    {
        return Json::decodeObject($line, 'a test line');
    }

    protected function exportedLines(): string
    {
        return (string) @file_get_contents("{$this->repo}/tools/bot-runs/runs.jsonl");
    }
}
