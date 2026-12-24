<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Workers;

use Botfarm\Agent\Workers\Outbox;
use Botfarm\Agent\Workers\Pool;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\LeasedJob;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

/** A pool with real worker processes ({@see fake-worker.php}) and a clock the test moves. */
abstract class WorkerTestCase extends TestCase
{
    protected const string CODE = '0123456789';

    protected string $dir;
    protected FrozenClock $clock;
    protected FakeSystem $system;
    protected Outbox $outbox;
    protected Pool $pool;
    protected Log $log;
    /** @var list<string> kinds of the lines logged */
    protected array $logged = [];

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/botfarm-pool-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0700, true);
        $this->clock = new FrozenClock('2026-12-06T10:00:00Z');
        $this->system = new FakeSystem();
        $this->outbox = new Outbox();
        $this->log = new Log(null, $this->clock);
        $this->log->onRecord(function (array $r): void {
            $this->logged[] = $r['kind'];
        });
        $this->pool = $this->makePool();
        // FakeSystem doesn't make directories
        mkdir("{$this->dir}/batches");
        mkdir("{$this->dir}/logs");
    }

    protected function tearDown(): void
    {
        foreach ($this->pool->pids() as $pid) {
            posix_kill($pid, SIGKILL);
        }
        self::rm($this->dir);
    }

    protected function makePool(): Pool
    {
        return new Pool("{$this->dir}/batches", "{$this->dir}/logs", 'attic', $this->outbox, $this->system, $this->clock, $this->log, static fn(int $pid): int => 42);
    }

    protected static function rm(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (is_dir($path) ? (array) scandir($path) : [] as $name) {
            if ($name !== '.' && $name !== '..') {
                self::rm("{$path}/{$name}");
            }
        }
        @rmdir($path);
    }

    /** @return array<string, mixed> a manifest whose worker is the fake one */
    protected static function manifest(): array
    {
        return [
            'name' => 'nemesis',
            'bot' => ['worker' => ['php', __DIR__ . '/fake-worker.php'], 'schema_prefix' => 'bga_bot', 'env' => ['HARNESS_TRACE' => '0']],
        ];
    }

    /** @param array<string, mixed>|string|null $manifest */
    protected function workspace(array|string|null $manifest = null, string $name = 'workspace'): string
    {
        $dir = "{$this->dir}/{$name}";
        mkdir($dir);
        file_put_contents("{$dir}/botfarm.json", is_string($manifest) ? $manifest : Json::encode($manifest ?? self::manifest()));

        return $dir;
    }

    /** @param array<string, string> $env */
    protected static function job(int $id, string $how = 'pass', int $batchSize = 10, int $attempt = 1, int $timeout = 60, string $code = self::CODE, string $run = 'nemesis/20261206-100000', array $env = ['BOT_CANT_LOSE' => '0.5'], int $priority = 0, float $weight = 1.0): LeasedJob
    {
        return new LeasedJob($id, $run, 'nemesis', $code, "game {$id}", [$how, $id], $id, $env, $batchSize, $timeout, $attempt, $priority, $weight);
    }

    /** @param list<LeasedJob> $jobs */
    protected function hold(array $jobs): string
    {
        $dir = is_dir("{$this->dir}/workspace") ? "{$this->dir}/workspace" : $this->workspace();
        $this->pool->add($jobs);
        $this->pool->prepared('nemesis', self::CODE, $dir);

        return $dir;
    }

    /** One worker unless the test says otherwise: more would share a few games out, one to a batch. */
    protected function tick(int $target = 1): void
    {
        $this->pool->tick($target, true, static fn(): bool => false);
    }

    /** Ticks (in real time, the clock standing still) until the condition holds. */
    protected function until(\Closure $condition, int $target = 1): void
    {
        for ($i = 0; $i < 1000; $i++) {
            $this->tick($target);
            if ($condition()) {
                return;
            }
            usleep(10_000);
        }
        self::fail('The workers did not get there in 10 s');
    }

    /** Waits for a line of a worker's log: the moment it is where the test wants it. */
    protected function untilLogged(string $text, int $target = 1): void
    {
        $this->until(fn(): bool => str_contains(implode('', array_map(static fn(string $f): string => (string) file_get_contents($f), $this->files('logs/*.log'))), $text), $target);
    }

    /** @return list<string> */
    protected function files(string $pattern): array
    {
        $found = glob("{$this->dir}/{$pattern}");

        return $found === false ? [] : $found;
    }

    /** @return array<int, string> job → `pass`, `fail`, `cancelled`, or the error's kind */
    protected function results(): array
    {
        $results = [];
        foreach ($this->outbox->batch() as $r) {
            $results[$r->job] = $r->error->kind->value ?? $r->status->value;
        }
        ksort($results);

        return $results;
    }

    protected function resultOf(int $job): JobResult
    {
        foreach ($this->outbox->batch() as $r) {
            if ($r->job === $job) {
                return $r;
            }
        }
        self::fail("No result for job {$job}");
    }
}
