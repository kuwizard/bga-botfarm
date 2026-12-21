<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Releases;

use Botfarm\Common\FrozenClock;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Releases\Publisher;
use Botfarm\Server\Releases\ReleaseStore;
use Botfarm\Server\Store\Migrator;
use Botfarm\Server\Store\Store;
use Botfarm\Tests\Server\Bundles\TempDirTestCase;

/** A copy of this checkout's agent in a git repo of its own, and a database to publish it to. */
abstract class FarmCheckoutTestCase extends TempDirTestCase
{
    protected Store $store;
    protected FrozenClock $clock;
    protected ReleaseStore $files;
    protected string $checkout;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FrozenClock('2026-12-10T12:00:00Z');
        $this->store = Store::memory();
        (new Migrator($this->store, $this->clock))->migrate();
        $this->files = new ReleaseStore("{$this->dir}/release");
        $this->checkout = $this->repo(['.gitignore' => "/vendor/\n", 'doc/notes.md' => 'not for clients']);
        $root = dirname(__DIR__, 3);
        Command::run(['cp', '-R', "{$root}/agent", "{$root}/common", "{$root}/composer.json", "{$root}/composer.lock", $this->checkout]);
        $this->commit('the agent');
    }

    protected function commit(string $message): string
    {
        $this->git($this->checkout, 'add', '-A');
        $this->git($this->checkout, '-c', 'user.name=T', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', $message);

        return substr($this->git($this->checkout, 'rev-parse', 'HEAD'), 0, 10);
    }

    protected function publisher(): Publisher
    {
        return new Publisher($this->checkout, $this->files, $this->store, $this->clock);
    }
}
