<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Common\FrozenClock;
use Botfarm\Server\Projects\Manifest;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Migrator;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\Store;
use PHPUnit\Framework\TestCase;

/** A migrated in-memory database and helpers for the rows that foreign keys need. */
abstract class StoreTestCase extends TestCase
{
    protected Store $store;
    protected FrozenClock $clock;

    protected function setUp(): void
    {
        $this->store = Store::memory();
        $this->clock = new FrozenClock('2026-12-05T12:00:00Z');
        (new Migrator($this->store, $this->clock))->migrate();
    }

    protected function project(string $name = 'nemesis', int $workerBudgetMb = Manifest::DEFAULT_WORKER_BUDGET_MB): int
    {
        $manifest = Manifest::parse([
            'name' => $name,
            'bot' => ['list' => ['php', 'list'], 'worker' => ['php', 'worker'], 'schema_prefix' => 'bga_test', 'worker_budget_mb' => $workerBudgetMb],
        ]);

        return (new Projects($this->store))->add($name, ucfirst($name), "/Users/p/BGA/{$name}", $manifest, $this->clock->now());
    }

    protected function code(int $projectId, string $code = '0123456789'): int
    {
        return (new Codes($this->store))->add($projectId, $code, str_repeat('a', 40), str_repeat('b', 40), $this->clock->now());
    }

    /** A project, a code and a run; returns the run id. */
    protected function newRun(string $project = 'nemesis', string $at = '20261205-120000'): string
    {
        $projectId = $this->project($project);
        $id = "{$project}/{$at}";
        (new Runs($this->store))->create($id, $projectId, $this->code($projectId), '1-10', 10, $this->clock->now());

        return $id;
    }

    protected function client(string $name = 'attic-laptop'): int
    {
        return (new Clients($this->store))->add($name, null, hash('sha256', $name), ['os' => 'linux'], ['paused' => false], $this->clock->now());
    }
}
