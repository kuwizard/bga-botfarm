<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Workers;

use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Guard\MemoryGuard;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Agent\System\LocalSystem;
use Botfarm\Agent\Tasks;
use Botfarm\Agent\Workers\Work;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\Json;
use Botfarm\Common\Protocol\AgentState;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\JobError;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\LeasedJob;
use Botfarm\Common\Protocol\Metrics;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Tests\Agent\FakeHttp;
use Botfarm\Tests\Agent\FakeRuntime;

/** Lease → bundle → workers → results, with a real tarball and real workers; only the server is fake. */
final class WorkTest extends WorkerTestCase
{
    private const string KEY = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private FakeHttp $http;
    private Tasks $tasks;
    private Workspaces $workspaces;
    private Work $work;
    private string $src;
    private string $vendor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->http = new FakeHttp();
        $this->tasks = new Tasks();
        $api = new ServerApi($this->http, 'http://s:8787', 'tok', '0.1.0');
        $this->workspaces = new Workspaces("{$this->dir}/workspaces", new LocalSystem(), $api, $this->log);
        $host = new HostInfo('h', 'linux', 'x86_64', false, 1, 2, 8000, PHP_VERSION, [], '8.4.4');
        $this->work = new Work($this->pool, $this->outbox, $this->workspaces, $api, $host, $this->clock, $this->log);
        $this->src = $this->tarball(['botfarm.json' => Json::encode(self::manifest())]);
        $this->vendor = $this->tarball(['autoload.php' => '<?php']);
    }

    /** @param array<string, string> $files */
    private function tarball(array $files): string
    {
        $tree = "{$this->dir}/tree-" . bin2hex(random_bytes(4));
        mkdir($tree);
        foreach ($files as $name => $text) {
            file_put_contents("{$tree}/{$name}", $text);
        }
        exec('tar -czf ' . escapeshellarg("{$tree}.tar.gz") . ' -C ' . escapeshellarg($tree) . ' .');

        return (string) file_get_contents("{$tree}.tar.gz");
    }

    /** @param list<LeasedJob> $jobs */
    private function leaseReply(array $jobs, bool $bundle = true): HttpReply
    {
        $file = static fn(string $url, string $bytes): array => ['url' => $url, 'sha256' => hash('sha256', $bytes), 'bytes' => strlen($bytes)];

        return FakeHttp::json(200, [
            'jobs' => array_map(static fn(LeasedJob $j) => $j->toArray(), $jobs),
            'bundles' => $bundle ? ['nemesis/' . self::CODE => [
                'src' => $file('/api/agent/bundle/nemesis/' . self::CODE . '/src.tar.gz', $this->src),
                'vendor' => $file('/api/agent/bundle/vendor/' . self::KEY . '.tar.gz', $this->vendor),
            ]] : new \stdClass(),
        ]);
    }

    private static function taken(): HttpReply
    {
        return FakeHttp::json(200, ['accepted' => [], 'duplicate' => [], 'rejected' => []]);
    }

    private static function settings(?int $max = 1, bool $paused = false, ?int $batch = null): ClientSettings
    {
        return new ClientSettings($max, ['*'], $paused, 12, 30, $batch);
    }

    private function step(?ClientSettings $settings = null, bool $mayLease = true, bool $mysqlUp = true): void
    {
        $this->tasks->resume();
        $this->work->tick($settings ?? self::settings(), $mayLease, $mysqlUp, $this->tasks, static fn(): bool => false);
    }

    /** @return list<array<string, mixed>> the bodies sent to an endpoint */
    private function sentTo(string $path): array
    {
        return array_values(array_map(static fn(array $c) => $c['body'], array_filter($this->http->calls, static fn(array $c) => str_ends_with($c['url'], $path))));
    }

    private function crashResult(int $job): JobResult
    {
        return new JobResult($job, 1, ResultStatus::Error, '2026-12-06T10:00:00Z', error: new JobError(ErrorKind::Crash, 'x'));
    }

    public function testAJobIsLeasedPreparedPlayedAndReported(): void
    {
        $this->http->default = self::taken();
        $this->http->replies = [$this->leaseReply([self::job(1), self::job(2, 'fail')])];
        $this->http->files = [$this->src, $this->vendor];

        $this->step();
        while ($this->tasks->any()) {
            usleep(1000);
            $this->tasks->resume();
        }
        $this->step();
        self::assertSame(AgentState::Working, $this->work->state());
        self::assertSame([1, 2], $this->work->held());
        self::assertSame(60, $this->sentTo('/lease')[0]['want'], 'one worker prefetched for the 30-minute offline buffer');
        for ($i = 0; $i < 1000 && count(array_merge([], ...array_column($this->sentTo('/results'), 'results'))) < 2; $i++) {
            usleep(10_000);
            $this->step(mayLease: false);
        }

        $results = array_merge([], ...array_column($this->sentTo('/results'), 'results'));
        self::assertSame([['pass', 1], ['fail', 2]], array_map(static fn(array $r) => [$r['status'], $r['job']], $results));
        self::assertSame(0, $this->work->spooled());
        self::assertSame([], $this->work->held());
        self::assertSame(AgentState::Idle, $this->work->state());
        self::assertCount(1, $this->work->ready());
        self::assertSame([], $this->work->running());
    }

    public function testNoLeaseWhenPausedDrainingOrNotAllowed(): void
    {
        $this->work->tick(null, true, true, $this->tasks, static fn(): bool => false);
        $this->step(self::settings(paused: true));
        $this->step(self::settings(max: 0));
        $this->step(mayLease: false);
        $this->step(mysqlUp: false);
        $this->work->drain(true);
        $this->step();

        self::assertSame([], $this->http->calls);
    }

    public function testTheGuardStopsLeasingAndLowersTheTarget(): void
    {
        $host = new HostInfo('h', 'linux', 'x86_64', false, 1, 2, 10000, PHP_VERSION, [], '8.4.4');
        $guard = new MemoryGuard($host, $this->clock, $this->log);
        $this->work = new Work($this->pool, $this->outbox, $this->workspaces, new ServerApi($this->http, 'http://s:8787', 'tok', '0.1.0'), $host, $this->clock, $this->log, $guard);
        $settings = self::settings(max: null);
        $low = new Metrics(0.0, 1.0, 10000, 1100, 0, 0, 10000, 0, null, 0);
        $guard->sample($low, $settings);

        $this->step($settings);
        self::assertSame([], $this->http->calls, 'pressure stops leasing immediately');

        $this->clock->advance(30);
        $guard->sample($low, $settings);
        $this->http->default = FakeHttp::json(200, ['jobs' => [], 'bundles' => new \stdClass()]);
        $guard->sample(new Metrics(0.0, 1.0, 10000, 5000, 0, 0, 10000, 0, null, 0), $settings); // lease again; no recovery yet
        $this->step($settings);

        self::assertSame(180, $this->sentTo('/lease')[0]['want'], '3 automatic workers prefetched for the offline buffer');
    }

    public function testWantFollowsTheIdleWorkersAndTheBatchSize(): void
    {
        $this->http->default = FakeHttp::json(200, ['jobs' => [], 'bundles' => new \stdClass()]);

        $this->step(self::settings(max: null, batch: 3));
        self::assertSame(240, $this->sentTo('/lease')[0]['want'], '4 workers × 2 games/min × 30-minute buffer');

        $this->step();
        self::assertCount(1, $this->sentTo('/lease'), 'nothing to be had: asked again in 5 s');
        $this->clock->advance(Work::LEASE_IDLE_S);
        $this->step();
        self::assertCount(2, $this->sentTo('/lease'));
    }

    public function testALeaseThatFailsBacksOff(): void
    {
        $down = new TransportError('refused');
        $this->http->replies = [$down, $down];

        $this->step();
        $this->step();
        $this->clock->advance(1);
        $this->step();
        $this->clock->advance(1);
        $this->step();

        self::assertCount(2, $this->sentTo('/lease'));
        self::assertContains('lease_failed', $this->logged);
    }

    public function testACodeThatCannotBePreparedGivesSetupErrors(): void
    {
        $this->http->default = self::taken();
        $this->http->replies = [$this->leaseReply([self::job(1)], bundle: false)];

        $this->step();
        $this->step();
        $this->step();

        [$post] = $this->sentTo('/results');
        self::assertSame('setup', $post['results'][0]['error']['kind']);
        self::assertStringContainsString('no bundle', $post['results'][0]['error']['text']);
        self::assertCount(1, $this->sentTo('/lease'), 'and no lease for 30 s');
        $this->clock->advance(Work::LEASE_AFTER_SETUP_FAILURE_S);
        $this->http->replies = [FakeHttp::json(200, ['jobs' => [], 'bundles' => new \stdClass()])];
        $this->step();
        self::assertCount(2, $this->sentTo('/lease'));
    }

    public function testWhileABundleArrivesTheJobsAreHeldAndTheStateIsPreparing(): void
    {
        $this->http->replies = [$this->leaseReply([self::job(1)])];
        $this->http->files = [function (string $file): HttpReply {
            \Fiber::suspend();
            file_put_contents($file, $this->src);

            return new HttpReply(200, '');
        }, $this->vendor];

        $this->step();

        self::assertSame(AgentState::Preparing, $this->work->state());
        self::assertSame([1], $this->work->held());
        self::assertSame([], $this->pool->pids());
        self::assertNull($this->work->purge(null), 'no purge under a workspace being made');
        $this->step();
        self::assertCount(1, $this->sentTo('/lease'), 'one lease at a time');
        while ($this->tasks->any()) {
            $this->tasks->resume();
        }
        self::assertSame(0, $this->work->purge(null), 'the held code is spared');
    }

    public function testDrainingFinishesWhatIsHeld(): void
    {
        $this->hold([self::job(1, 'hang')]);
        $this->tick();
        $this->work->drain(true);

        self::assertSame(AgentState::Draining, $this->work->state());
        self::assertCount(1, $this->work->running());
        $this->work->cancel([1]);
        $this->until(fn() => $this->pool->held() === []);
        self::assertSame(AgentState::Idle, $this->work->state());
        $this->work->drain(false);
    }

    public function testResultsAreSentAgainUntilTheServerTakesThem(): void
    {
        $this->outbox->add($this->crashResult(1));
        $this->http->replies = [new TransportError('down'), FakeHttp::json(200, ['accepted' => [], 'duplicate' => [], 'rejected' => [['job' => 1, 'reason' => 'unknown job']]])];

        $this->step(mayLease: false);
        $this->step(mayLease: false);
        self::assertCount(1, $this->sentTo('/results'), 'backed off');
        self::assertSame([1], $this->work->held(), 'its lease must go on');
        $this->clock->advance(1);
        $this->step(mayLease: false);

        self::assertCount(2, $this->sentTo('/results'));
        self::assertSame(0, $this->work->spooled());
        self::assertSame(['results_failed', 'result_rejected'], $this->logged);
    }

    public function testAResultTheServerCannotReadDoesNotHoldUpTheOthers(): void
    {
        foreach ([1, 2, 3] as $job) {
            $this->outbox->add($this->crashResult($job));
        }
        $bad = FakeHttp::json(400, ['error' => 'bad_request', 'message' => 'results.results[1]: no']);
        $this->http->replies = [$bad, self::taken(), $bad, self::taken()];

        for ($i = 0; $i < 5; $i++) {
            $this->step(mayLease: false);
        }

        self::assertSame([[1, 2, 3], [1], [2], [3]], array_map(static fn(array $b) => array_column($b['results'], 'job'), $this->sentTo('/results')));
        self::assertSame(0, $this->work->spooled());
        self::assertSame(['result_dropped'], $this->logged);
    }

    public function testShutdownSendsWhatIsFinishedOnce(): void
    {
        $runtime = new FakeRuntime($this->clock);
        $this->work->shutdown($runtime, 3.0);
        self::assertSame([], $this->sentTo('/results'));

        $this->outbox->add($this->crashResult(1));
        $this->http->replies = [self::taken()];
        $this->work->shutdown($runtime, 3.0);

        self::assertSame(3.0, $this->http->calls[0]['timeout']);
        self::assertSame(0, $this->work->spooled());
    }

    public function testStartClearsStrayFiles(): void
    {
        file_put_contents("{$this->dir}/batches/x.jobs.jsonl", 'old');

        $this->work->start();

        self::assertFileDoesNotExist("{$this->dir}/batches/x.jobs.jsonl");
    }

    public function testAMemoryPauseShowsAndHoldsOnlyWhatIsNotSentYet(): void
    {
        $host = new HostInfo('h', 'linux', 'x86_64', false, 1, 2, 8000, PHP_VERSION, [], '8.4.4');
        $guard = new MemoryGuard($host, $this->clock, $this->log);
        $api = new ServerApi($this->http, 'http://s:8787', 'tok', '0.1.0');
        $work = new Work($this->pool, $this->outbox, $this->workspaces, $api, $host, $this->clock, $this->log, $guard);
        $this->hold([self::job(1)]);
        for ($i = 0; $i < MemoryGuard::MAX_KILLS_IN_WINDOW; $i++) {
            $guard->memoryKilled(100 + $i, []);
        }
        $work->pauseForMemory();

        self::assertSame(AgentState::MemoryPaused, $work->state());
        self::assertSame([1], $work->held());
        self::assertSame([1 => 'memory'], $this->results());
        $this->outbox->drop(1);
        self::assertSame([], $work->held());
        $work->tick(self::settings(), true, true, $this->tasks, static fn(): bool => false);
        self::assertSame([], $this->http->calls, 'a paused agent leases nothing');
    }

    public function testARestartResumesHeldJobsWhoseCodeIsStillHere(): void
    {
        $this->pool->add([self::job(1), self::job(2, code: 'bbbbbbbbbb')]);
        $dir = $this->workspaces->path('nemesis', self::CODE);
        mkdir("{$dir}/vendor", 0700, true);
        file_put_contents("{$dir}/botfarm.json", Json::encode(self::manifest()));
        file_put_contents("{$dir}/.ready", self::KEY);

        $this->pool = $this->makePool();
        $host = new HostInfo('h', 'linux', 'x86_64', false, 1, 2, 8000, PHP_VERSION, [], '8.4.4');
        $work = new Work($this->pool, $this->outbox, $this->workspaces, new ServerApi($this->http, 'http://s:8787', 'tok', '0.1.0'), $host, $this->clock, $this->log);
        $work->start();

        self::assertSame([1], $work->held(), 'the lease of the other one runs out, and it is played elsewhere');
        self::assertSame(['workspace_missing_on_resume'], $this->logged);
        $this->until(fn(): bool => $this->results() === [1 => 'pass']);
    }

    public function testADamagedSpoolIsSaid(): void
    {
        file_put_contents("{$this->dir}/held.json", 'x');
        $this->work->start();
        self::assertSame(['spool_corrupt'], $this->logged);
    }
}
