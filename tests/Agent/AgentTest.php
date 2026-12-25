<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Agent;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Events;
use Botfarm\Agent\Guard\Diagnostics;
use Botfarm\Agent\Guard\MemoryGuard;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Version;
use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Mysql\MysqlManager;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Workers\Outbox;
use Botfarm\Agent\Workers\Pool;
use Botfarm\Agent\Workers\Work;
use Botfarm\Common\Protocol\ProjectCode;
use Botfarm\Common\Protocol\LeasedJob;
use PHPUnit\Framework\TestCase;

final class AgentTest extends TestCase
{
    private FrozenClock $clock;
    private FakeHttp $http;
    private FakeSystem $system;
    private FakeRuntime $runtime;
    private Events $events;
    private string $dir;
    private StatusFile $status;
    private Agent $agent;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-agent-' . bin2hex(random_bytes(4));
        $this->clock = new FrozenClock('2026-12-06T10:00:00Z');
        $this->http = new FakeHttp();
        $this->system = FakeSystem::linux();
        $this->runtime = new FakeRuntime($this->clock);
        $this->events = new Events();
        $this->status = new StatusFile("{$this->dir}/status.json");
        $log = new Log("{$this->dir}/agent.log", $this->clock);
        $this->events->listenTo($log);
        $collector = new MetricsCollector($this->system, '/nonexistent', fn() => [], fn() => null);
        $api = new ServerApi($this->http, 'http://s:8787', 'tok', Version::CURRENT);
        $this->agent = new Agent($api, $collector, $this->events, $this->status, $this->runtime, $this->clock, $log);
    }

    protected function tearDown(): void
    {
        foreach ($this->agentPool?->pids() ?? [] as $pid) {
            @posix_kill($pid, SIGKILL);
        }
        self::rm($this->dir);
    }

    private static function rm(string $path): void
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

    /** @return array<string, mixed> */
    private function saved(): array
    {
        return $this->status->read() ?? self::fail('No status file');
    }

    /** Runs until `$seconds` of clock time have passed, then the stop signal */
    private function runFor(int $seconds): int
    {
        $this->runtime->stopAfter = $seconds * 4;

        return $this->agent->run();
    }

    /** @return list<array<string, mixed>> */
    private function beats(): array
    {
        return array_map(fn(array $c) => $c['body'], array_values(array_filter($this->http->calls, fn(array $c) => str_ends_with($c['url'], '/heartbeat'))));
    }

    public function testHeartbeatsEveryFiveSecondsThenSaysGoodbye(): void
    {
        self::assertSame(0, $this->runFor(11));

        $beats = $this->beats();
        // t=0, 5, 10, and the goodbye
        self::assertCount(4, $beats);
        self::assertSame(['idle', 'idle', 'idle', 'stopping'], array_column($beats, 'state'));
        self::assertSame(['reason' => 'shutdown'], $beats[3]['goodbye']);
        self::assertArrayNotHasKey('goodbye', $beats[0]);
        self::assertSame(3.0, $this->http->calls[3]['timeout']);
        self::assertSame(10.0, $this->http->calls[0]['timeout']);
        self::assertSame(['2026-12-06T10:00:00Z', '2026-12-06T10:00:05Z'], [$beats[0]['time'], $beats[1]['time']], 'its own clock, for doctor');
        self::assertSame([], $beats[0]['held']);
        self::assertSame(0, $beats[0]['metrics']['workers']);
        self::assertSame(0.25, $this->runtime->sleeps[0]);
    }

    public function testStatusFileAfterAHeartbeat(): void
    {
        $this->agent->tick();
        $status = $this->saved();

        self::assertSame(4242, $status['pid']);
        self::assertSame('idle', $status['state']);
        self::assertSame('2026-12-06T10:00:00Z', $status['last_ok_at']);
        self::assertNull($status['last_error']);
        self::assertSame(['*'], $status['settings']['projects']);
        self::assertSame(7870, $status['metrics']['mem_total_mb']);
    }

    public function testServerAwayBacksOffAndComesBack(): void
    {
        $down = new TransportError('Connection refused');
        $this->http->replies = [$down, $down, $down, $down];

        $this->runFor(40);

        // t=0 fails (retry in 1 s), t=1 (2 s), t=3 (4 s), t=7 (8 s), t=15 works; then every 5 s: 20, 25, 30, 35; goodbye at 40
        self::assertCount(10, $this->beats());

        // Away for 15 s: in the agent's own log, once, and no warning for the server
        self::assertSame([], array_merge(...array_column($this->beats(), 'events')));
        self::assertSame([], $this->events->pending());
        $log = (string) file_get_contents("{$this->dir}/agent.log");
        self::assertSame(1, substr_count($log, 'heartbeat_missed'));
        self::assertSame(1, substr_count($log, 'server_back'));
    }

    public function testAServerAwayForAMinuteIsOneWarning(): void
    {
        $this->http->default = new TransportError('Connection refused');
        $this->tickAt(0, 1, 3, 7, 15, 31);
        self::assertSame([], $this->events->pending());
        self::assertSame('unreachable', $this->saved()['last_error'], 'the status file says so at once');

        $this->tickAt(61, 91, 121);
        self::assertCount(1, $this->events->pending());
        self::assertSame('heartbeat_failed', $this->events->pending()[0]->kind);
        self::assertStringContainsString('failed for 61 s: unreachable: ', $this->events->pending()[0]->text);

        // The one that gets through carries it; the next outage counts from its own start
        $this->http->default = FakeHttp::json(200, FakeHttp::heartbeatReply());
        $this->tickAt(151);
        self::assertSame([], $this->events->pending());
        $this->http->default = new TransportError('Connection refused');
        $this->tickAt(156, 157, 159, 163, 171, 187);
        self::assertSame([], $this->events->pending());
        $this->tickAt(217);
        self::assertCount(1, $this->events->pending());
    }

    public function testAnAnswerInBetweenStartsTheMinuteAgain(): void
    {
        $down = new TransportError('down');
        $this->http->replies = [$down, $down, $down, $down, $down, new HttpReply(502, 'bad gateway'), $down];
        $this->tickAt(0, 1, 3, 7, 15, 31, 61);

        self::assertSame(['Heartbeat failed: bad_reply (502)'], array_map(
            static fn($e) => substr($e->text, 0, 33),
            $this->events->pending(),
        ));
    }

    /** One tick at each of these seconds after the start */
    private function tickAt(int ...$seconds): void
    {
        $start = new \DateTimeImmutable('2026-12-06T10:00:00Z')->getTimestamp();
        foreach ($seconds as $s) {
            $this->clock->advance($start + $s - $this->clock->now()->getTimestamp());
            $this->agent->tick();
        }
    }

    public function testEventsAreKeptUntilAHeartbeatIsAccepted(): void
    {
        $this->http->replies = [new HttpReply(502, 'bad gateway')];
        $this->agent->tick();
        self::assertCount(1, $this->events->pending());
        self::assertSame('heartbeat_failed', $this->events->pending()[0]->kind);

        $this->clock->advance(1);
        $this->agent->tick(); // accepted; it carried the event
        self::assertSame([], $this->events->pending());
        self::assertSame('heartbeat_failed', $this->beats()[1]['events'][0]['kind']);
    }

    public function testErrorRepliesAreLoggedOncePerKind(): void
    {
        $this->http->default = FakeHttp::json(401, ['error' => 'unauthorized', 'message' => 'Unknown token']);
        for ($i = 0; $i < 3; $i++) {
            $this->agent->tick();
            $this->clock->advance(30);
        }
        self::assertCount(1, $this->events->pending());
        self::assertStringContainsString('unauthorized (401)', $this->events->pending()[0]->text);
        self::assertSame('unauthorized (401)', $this->saved()['last_error']);

        // A different failure is a new line
        $this->http->default = new HttpReply(502, 'bad gateway');
        $this->agent->tick();
        self::assertCount(2, $this->events->pending());
    }

    public function testUnknownCommandsAreAckedAsFailedAndOnlyOnce(): void
    {
        $command = ['id' => 5, 'kind' => 'flush_spool', 'args' => []];
        $this->http->replies = [FakeHttp::json(200, FakeHttp::heartbeatReply([$command])), FakeHttp::json(200, [])];
        $this->agent->tick();

        $ack = $this->http->calls[1];
        self::assertStringEndsWith('/api/agent/ack', $ack['url']);
        self::assertSame([5], $ack['body']['command_ids']);
        self::assertStringStartsWith('failed: flush_spool is not supported', $ack['body']['outcome']['5']);

        // The server sends it again (§4.8): the same outcome, not a new decision
        $this->clock->advance(5);
        $this->http->replies = [FakeHttp::json(200, FakeHttp::heartbeatReply([$command, ['id' => 6, 'kind' => 'drain']])), FakeHttp::json(200, [])];
        $this->agent->tick();
        $again = $this->http->calls[3]['body'];
        self::assertSame([5, 6], $again['command_ids']);
        self::assertSame($ack['body']['outcome']['5'], $again['outcome']['5']);
    }

    public function testAFailedAckIsLoggedAndTheLoopGoesOn(): void
    {
        $this->http->replies = [
            FakeHttp::json(200, FakeHttp::heartbeatReply([['id' => 1, 'kind' => 'drain']])),
            new TransportError('down'),
        ];
        $this->agent->tick();

        $kinds = array_column($this->events->pending(), 'kind');
        self::assertContains('ack_failed', $kinds);
        self::assertSame('2026-12-06T10:00:00Z', $this->saved()['last_ok_at']);
    }

    public function testUnreadableMetricsAreReportedOncePerStart(): void
    {
        $this->system->files = []; // nothing readable
        $this->agent->tick();
        $this->clock->advance(5);
        $this->agent->tick();

        $sent = array_merge(...array_map(fn(array $b) => array_column($b['events'], 'kind'), $this->beats()));
        // memory, cpu, load1; the df output is faked
        self::assertSame(['metric_unreadable', 'metric_unreadable', 'metric_unreadable'], $sent);
        self::assertSame(['memory', 'cpu', 'load1'], $this->saved()['unreadable']);
    }

    public function testGoodbyeFailureIsNotFatal(): void
    {
        $this->runtime->stopAfter = 1;
        $this->http->replies = [FakeHttp::json(200, FakeHttp::heartbeatReply()), new TransportError('down')];

        self::assertSame(0, $this->agent->run());
        self::assertSame('stopping', $this->saved()['state']);
        self::assertSame('goodbye_failed', $this->events->pending()[0]->kind);
    }

    public function testASignalDuringTheLastTickSkipsTheSleep(): void
    {
        // The signal arrives while the heartbeat is in flight
        $this->http->replies = [function (): HttpReply {
            $stop = $this->runtime->stop;
            self::assertNotNull($stop);
            $stop();

            return FakeHttp::json(200, FakeHttp::heartbeatReply());
        }];
        $this->runtime->stopAfter = 100;

        $this->agent->run();

        self::assertSame([], $this->runtime->sleeps);
        self::assertSame('stopping', $this->beats()[1]['state']);
    }

    public function testTheGoodbyeCarriesWhatTheServerNeverSaw(): void
    {
        $this->http->replies = [new HttpReply(502, 'bad gateway')];
        $this->runtime->stopAfter = 1;
        $this->agent->run();

        $goodbye = $this->beats()[1];
        self::assertSame('heartbeat_failed', $goodbye['events'][0]['kind']);
        self::assertInstanceOf(HeartbeatRequest::class, HeartbeatRequest::fromArray($goodbye));
    }

    private MysqlManager $mysql;

    /** An agent with a MySQL manager; the fake computer has a Homebrew mysqld and /dev/shm. */
    private function agentWithMysql(FakeProbe $probe, bool $binary = true): Agent
    {
        $this->system->dirs = ['/dev/shm'];
        $this->system->executables = $binary ? ['/opt/homebrew/opt/mysql@8.4/bin/mysqld', '/opt/homebrew/opt/mysql@8.4/bin/mysql'] : [];
        $log = new Log("{$this->dir}/agent.log", $this->clock);
        $this->events->listenTo($log);
        $this->mysql = new MysqlManager($this->system, $probe, $this->runtime, $this->clock, $log, $this->events, new AgentHome($this->dir));
        $collector = new MetricsCollector($this->system, '/nonexistent', fn() => [], fn() => null);
        $api = new ServerApi($this->http, 'http://s:8787', 'tok', Version::CURRENT);

        return new Agent($api, $collector, $this->events, $this->status, $this->runtime, $this->clock, $log, $this->mysql);
    }

    public function testAMysqlThatCannotBeStartedIsAnEventNotTheEndOfTheAgent(): void
    {
        $this->runtime->stopAfter = 1;

        self::assertSame(0, $this->agentWithMysql(new FakeProbe(), binary: false)->run());

        $first = $this->beats()[0]['events'][0];
        self::assertSame(['error', 'mysql_unavailable'], [$first['level'], $first['kind']]);
        self::assertStringContainsString('No mysqld found', $first['text']);
        self::assertSame('stopping', $this->saved()['state'], 'the heartbeats and the goodbye went on');
    }

    public function testAnExternalMysqlIsUsedAndTheLoopChecksIt(): void
    {
        $probe = new FakeProbe(default: true);
        $this->runtime->stopAfter = 44; // 11 s

        $this->agentWithMysql($probe)->run();

        // once at the start, then the checks at t=0 and t=10
        self::assertSame(3, $probe->pings);
        self::assertSame('mysql_external', $this->beats()[0]['events'][0]['kind']);
    }

    public function testRestartMysqlCommandOnAMysqlThatIsNotOurs(): void
    {
        $agent = $this->agentWithMysql(new FakeProbe(default: true));
        $this->mysql->ensureUp();
        $this->http->replies = [FakeHttp::json(200, FakeHttp::heartbeatReply([['id' => 8, 'kind' => 'restart_mysql', 'args' => []]])), FakeHttp::json(200, [])];

        $agent->tick();

        self::assertStringStartsWith('failed: The MySQL on 3307 was not started by the agent', $this->http->calls[1]['body']['outcome']['8']);
    }

    public function testRestartMysqlCommand(): void
    {
        $agent = $this->agentWithMysql(new FakeProbe(default: true));
        // Our own server: a pid file whose process lives, until it is asked to stop
        $this->system->files["{$this->dir}/mysql/mysqld.pid"] = "777\n";
        $this->system->alive = [777];
        $this->system->dirs[] = '/dev/shm/botfarm-mysql';
        $this->mysql->ensureUp();
        $this->runtime->onSleep = function (): void {
            $this->system->alive = [];
        };
        $this->system->handler = fn(string $line): array => preg_match('/^(pgrep|ps) /', $line) === 1 ? [null] : [''];
        $this->http->replies = [FakeHttp::json(200, FakeHttp::heartbeatReply([['id' => 9, 'kind' => 'restart_mysql', 'args' => []]])), FakeHttp::json(200, [])];

        $agent->tick();

        self::assertSame('done', $this->http->calls[1]['body']['outcome']['9']);
        self::assertSame([[777, SIGTERM]], $this->system->killed);
        self::assertStringContainsString('nohup', implode("\n", $this->system->ran));
    }

    public function testRestartMysqlWithoutAManagerIsUnsupported(): void
    {
        $this->http->replies = [FakeHttp::json(200, FakeHttp::heartbeatReply([['id' => 3, 'kind' => 'restart_mysql', 'args' => []]])), FakeHttp::json(200, [])];

        $this->agent->tick();

        self::assertStringStartsWith('failed: restart_mysql is not supported', $this->http->calls[1]['body']['outcome']['3']);
    }

    private Workspaces $workspaces;
    private ?Pool $agentPool = null;

    /** An agent with the workspaces of E3, on a real directory under the test's own. */
    private function agentWithWorkspaces(?MemoryGuard $guard = null, ?Diagnostics $diagnostics = null): Agent
    {
        $log = new Log("{$this->dir}/agent.log", $this->clock);
        $this->events->listenTo($log);
        $collector = new MetricsCollector($this->system, '/nonexistent', fn() => [], fn() => null);
        $api = new ServerApi($this->http, 'http://s:8787', 'tok', Version::CURRENT);
        $this->workspaces = new Workspaces("{$this->dir}/workspaces", $this->system, $api, $log);

        $outbox = new Outbox();
        $pool = new Pool("{$this->dir}/batches", "{$this->dir}/worker-logs", 'attic', $outbox, $this->system, $this->clock, $log, fn() => null);
        $this->agentPool = $pool;
        $work = new Work($pool, $outbox, $this->workspaces, $api, HostInfo::gather($this->system, '8.4.4'), $this->clock, $log, $guard);

        return new Agent($api, $collector, $this->events, $this->status, $this->runtime, $this->clock, $log, null, $this->workspaces, $work, $guard, $diagnostics);
    }

    private function readyWorkspace(string $project, string $code): void
    {
        $dir = "{$this->dir}/workspaces/{$project}/{$code}";
        mkdir("{$dir}/vendor", 0700, true);
        file_put_contents("{$dir}/.ready", str_repeat('a', 40));
    }

    public function testTheHeartbeatListsTheReadyWorkspaces(): void
    {
        $agent = $this->agentWithWorkspaces();
        $this->readyWorkspace('nemesis', 'a1b2c3d4e5');

        $agent->tick();

        self::assertSame([['project' => 'nemesis', 'code' => 'a1b2c3d4e5']], $this->beats()[0]['projects_ready']);
    }

    public function testOldWorkspacesAreClearedAtTheStart(): void
    {
        $agent = $this->agentWithWorkspaces();
        foreach (['a000000001', 'a000000002', 'a000000003', 'a000000004'] as $n => $code) {
            $this->readyWorkspace('nemesis', $code);
            touch("{$this->dir}/workspaces/nemesis/{$code}/.ready", 1000 + $n);
        }
        $this->runtime->stopAfter = 1;

        $agent->run();

        self::assertDirectoryDoesNotExist("{$this->dir}/workspaces/nemesis/a000000001");
        self::assertCount(3, $this->workspaces->ready());
    }

    public function testAShortDiskIsAnEventAndStopsLeasing(): void
    {
        $agent = $this->agentWithWorkspaces();
        self::assertTrue($agent->leasingAllowed());
        $this->system->commands['df -Pk /'] = "Filesystem 1024-blocks Used Available Capacity Mounted on\n/dev/sdc 100000000 98500000 1500000 99% /\n";

        $agent->tick();

        self::assertFalse($agent->leasingAllowed());
        // The warning is raised while the heartbeat is built, so it rides the next one
        self::assertSame('disk_low', $this->events->pending()[0]->kind);
    }

    public function testPurgeWorkspaceCommand(): void
    {
        $agent = $this->agentWithWorkspaces();
        $this->readyWorkspace('nemesis', 'a000000001');
        $this->readyWorkspace('robinson', 'b000000001');
        $this->http->replies = [
            FakeHttp::json(200, FakeHttp::heartbeatReply([['id' => 4, 'kind' => 'purge_workspace', 'args' => ['project' => 'nemesis']]])),
            FakeHttp::json(200, []),
        ];

        $agent->tick();

        self::assertSame('done', $this->http->calls[1]['body']['outcome']['4']);
        self::assertEquals([new ProjectCode('robinson', 'b000000001')], $this->workspaces->ready());
    }

    public function testPurgeWorkspaceWithoutAProjectEmptiesAll(): void
    {
        $agent = $this->agentWithWorkspaces();
        $this->readyWorkspace('nemesis', 'a000000001');
        $this->http->replies = [
            FakeHttp::json(200, FakeHttp::heartbeatReply([['id' => 5, 'kind' => 'purge_workspace', 'args' => []]])),
            FakeHttp::json(200, []),
        ];

        $agent->tick();

        self::assertSame('done', $this->http->calls[1]['body']['outcome']['5']);
        self::assertSame([], $this->workspaces->ready());
    }

    public function testPurgeWorkspaceWithoutWorkspacesIsUnsupported(): void
    {
        $this->http->replies = [FakeHttp::json(200, FakeHttp::heartbeatReply([['id' => 6, 'kind' => 'purge_workspace', 'args' => []]])), FakeHttp::json(200, [])];

        $this->agent->tick();

        self::assertStringStartsWith('failed: purge_workspace is not supported', $this->http->calls[1]['body']['outcome']['6']);
    }

    public function testCancelDrainAndUndrainAreThePoolsCommands(): void
    {
        $agent = $this->agentWithWorkspaces();
        $this->http->replies = [
            FakeHttp::json(200, FakeHttp::heartbeatReply([
                ['id' => 1, 'kind' => 'cancel_jobs', 'args' => ['jobs' => [5, 6]]],
                ['id' => 2, 'kind' => 'drain', 'args' => []],
                ['id' => 3, 'kind' => 'undrain', 'args' => []],
                ['id' => 4, 'kind' => 'cancel_jobs', 'args' => []],
            ])),
            FakeHttp::json(200, []),
        ];

        $agent->tick();

        $ack = array_values(array_filter($this->http->calls, static fn(array $c) => str_ends_with($c['url'], '/ack')))[0]['body'];
        self::assertSame(['done', 'done', 'done', 'failed: cancel_jobs needs a list of jobs'], array_values($ack['outcome']));
    }

    public function testAPurgeDuringAPreparationIsRefused(): void
    {
        $agent = $this->agentWithWorkspaces();
        $src = ['url' => '/api/agent/bundle/nemesis/a1b2c3d4e5/src.tar.gz', 'sha256' => str_repeat('a', 64), 'bytes' => 5];
        $this->http->replies = [
            FakeHttp::json(200, FakeHttp::heartbeatReply()),
            FakeHttp::json(200, [
                'jobs' => [(new LeasedJob(1, 'nemesis/20261206-100000', 'nemesis', 'a1b2c3d4e5', 'g', [1], 1, [], 10, 60, 1))->toArray()],
                'bundles' => ['nemesis/a1b2c3d4e5' => ['src' => $src, 'vendor' => $src]],
            ]),
            FakeHttp::json(200, FakeHttp::heartbeatReply([['id' => 9, 'kind' => 'purge_workspace', 'args' => []]])),
            FakeHttp::json(200, []),
        ];
        $this->http->files = [static function (): HttpReply {
            \Fiber::suspend();
            \Fiber::suspend();
            \Fiber::suspend();

            return new HttpReply(404, '{"error": "not_found", "message": "pruned"}');
        }];

        $agent->tick(); // the heartbeat, then the lease, whose download is under way
        $this->clock->advance(5);
        $agent->tick(); // the next heartbeat brings the purge

        self::assertSame('preparing', $this->beats()[1]['state']);
        self::assertSame([1], $this->beats()[1]['held']);
        $ack = array_values(array_filter($this->http->calls, static fn(array $c) => str_ends_with($c['url'], '/ack')))[0]['body'];
        self::assertStringStartsWith('failed: a workspace is being prepared', $ack['outcome']['9']);
    }

    public function testTheMemoryGuardSamplesEveryTwoSeconds(): void
    {
        $host = new HostInfo('attic', 'linux', 'x86_64', true, 8, 8, 10000, PHP_VERSION, [], '8.4.4');
        $guard = new MemoryGuard($host, $this->clock, new Log(null, $this->clock));
        $agent = $this->agentWithWorkspaces($guard);
        $agent->tick();
        self::assertTrue($agent->leasingAllowed());

        $this->system->files['/proc/meminfo'] = "MemTotal: 10000000 kB\nMemAvailable: 500000 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n";
        $this->clock->advance(1);
        $agent->tick();
        self::assertTrue($agent->leasingAllowed(), 'one second: no new sample yet');
        $this->clock->advance(1);
        $agent->tick();
        self::assertFalse($agent->leasingAllowed());
    }

    public function testCriticalMemoryKillsARealWorkerThroughTheAgentLoop(): void
    {
        $guardLog = new Log(null, $this->clock);
        $this->events->listenTo($guardLog);
        $host = new HostInfo('attic', 'linux', 'x86_64', true, 8, 8, 10000, PHP_VERSION, [], '8.4.4');
        $guard = new MemoryGuard($host, $this->clock, $guardLog);
        $agent = $this->agentWithWorkspaces($guard);
        $pool = $this->agentPool;
        $workspace = "{$this->dir}/worker";
        mkdir($workspace, 0700, true);
        mkdir("{$this->dir}/batches");
        mkdir("{$this->dir}/worker-logs");
        file_put_contents("{$workspace}/botfarm.json", Json::encode([
            'name' => 'nemesis',
            'bot' => ['worker' => ['php', __DIR__ . '/Workers/fake-worker.php'], 'schema_prefix' => 'bga_test', 'env' => []],
        ]));
        $pool->add([new LeasedJob(1, 'nemesis/20261206-100000', 'nemesis', 'a1b2c3d4e5', 'game 1', ['hang', 1], 1, [], 10, 60, 1)]);
        $pool->prepared('nemesis', 'a1b2c3d4e5', $workspace);
        $this->http->replies = [new TransportError('down'), new TransportError('down')];

        $agent->tick();
        self::assertCount(1, $pool->pids());
        $this->system->files['/proc/meminfo'] = "MemTotal: 10000000 kB\nMemAvailable: 500000 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n";
        $this->clock->advance(2);
        $agent->tick();

        $kinds = array_column($this->events->pending(), 'kind');
        self::assertContains('memory_kill', $kinds);
        $pool->shutdown($this->runtime);
    }

    public function testCollectDiagnosticsIsAckedAndItsEventArrivesWhenCapturesFinish(): void
    {
        $log = new Log(null, $this->clock);
        $diagnostics = new Diagnostics($this->system, $this->clock, $log, $this->events);
        $agent = $this->agentWithWorkspaces(diagnostics: $diagnostics);
        $this->http->replies = [
            FakeHttp::json(200, FakeHttp::heartbeatReply([
                ['id' => 10, 'kind' => 'collect_diagnostics', 'args' => []],
                ['id' => 11, 'kind' => 'collect_diagnostics', 'args' => []],
            ])),
            FakeHttp::json(200, []),
        ];

        $agent->tick();

        self::assertSame('done', $this->http->calls[1]['body']['outcome']['10']);
        self::assertSame('failed: diagnostics are already being collected', $this->http->calls[1]['body']['outcome']['11']);
        self::assertCount(3, $this->system->captures);
        foreach ($this->system->captures as $capture) {
            $capture->done = true;
        }
        $agent->tick();
        self::assertContains('diagnostics', array_column($this->events->pending(), 'kind'));
    }

    public function testPreviousBootOomIsCheckedAtAgentStart(): void
    {
        $log = new Log(null, $this->clock);
        $this->events->listenTo($log);
        $diagnostics = new Diagnostics($this->system, $this->clock, $log, $this->events);
        $agent = $this->agentWithWorkspaces(diagnostics: $diagnostics);
        $this->system->commands['journalctl -b -1 -k --no-pager'] = "kernel: page allocation failure\n";
        $this->runtime->stopAfter = 1;

        self::assertSame(0, $agent->run());
        self::assertSame('previous_boot_oom', $this->beats()[0]['events'][0]['kind']);
    }

    public function testTheLoopTicksFasterWhileATaskIsUnderWayAndTheGoodbyeSendsResultsFirst(): void
    {
        $agent = $this->agentWithWorkspaces();
        $this->http->replies = [
            static function (): HttpReply {
                \Fiber::suspend();

                return FakeHttp::json(200, FakeHttp::heartbeatReply());
            },
            FakeHttp::json(200, [
                'jobs' => [(new LeasedJob(1, 'nemesis/20261206-100000', 'nemesis', 'a1b2c3d4e5', 'g', [1], 1, [], 10, 60, 1))->toArray()],
                'bundles' => new \stdClass(),
            ]),
            FakeHttp::json(200, ['accepted' => [1], 'duplicate' => [], 'rejected' => []]),
        ];
        $this->runtime->stopAfter = 1;

        $agent->run();

        self::assertSame([Agent::BUSY_TICK_S], $this->runtime->sleeps);
    }
}
