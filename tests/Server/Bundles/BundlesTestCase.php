<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Bundles;

use Botfarm\Common\FrozenClock;
use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Bundles\Bundler;
use Botfarm\Server\Bundles\CodeBundles;
use Botfarm\Server\Bundles\Snapshotter;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Migrator;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Store;

/** A migrated database, a bundle directory and a registered project on a fixture repo. */
abstract class BundlesTestCase extends TempDirTestCase
{
    protected Store $store;
    protected FrozenClock $clock;
    protected BundleStore $bundles;
    protected Codes $codes;
    protected CodeBundles $codeBundles;
    protected string $repo;
    protected Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->store = Store::memory();
        $this->clock = new FrozenClock('2026-12-05T12:00:00Z');
        (new Migrator($this->store, $this->clock))->migrate();
        $this->bundles = new BundleStore("{$this->dir}/bundles");
        $this->codes = new Codes($this->store);
        $this->codeBundles = new CodeBundles(new Snapshotter(), new Bundler($this->bundles), $this->codes, $this->clock);
        $this->repo = $this->repoWithVendor();
        $this->project = $this->register('nemesis', $this->repo, [
            'bundle' => ['exclude' => ['doc/']], 'bot' => ['batch_size' => 10, 'job_timeout_s' => 1800, 'worker_budget_mb' => 300],
        ]);
    }

    /** @param array<string, mixed> $manifest */
    protected function register(string $name, string $repo, array $manifest = []): Project
    {
        $projects = new Projects($this->store);
        $id = $projects->add($name, null, $repo, ['name' => $name, ...$manifest], $this->clock->now());

        return $projects->get($id) ?? throw new \LogicException('project vanished');
    }
}
