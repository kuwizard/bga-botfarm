<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Agent;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Events;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Version;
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
        foreach ((array) glob("{$this->dir}/*") as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->dir);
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

        // Said once, not four times; every try after it carried it, and the one that got through drained it
        $beats = $this->beats();
        self::assertSame([0, 1, 1, 1, 1, 0], array_map(fn(array $b) => count($b['events']), array_slice($beats, 0, 6)));
        self::assertSame('heartbeat_failed', $beats[4]['events'][0]['kind']);
        self::assertSame([], $this->events->pending());
    }

    public function testEventsAreKeptUntilAHeartbeatIsAccepted(): void
    {
        $this->http->replies = [new TransportError('down')];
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
        $this->http->replies = [new TransportError('down')];
        $this->runtime->stopAfter = 1;
        $this->agent->run();

        $goodbye = $this->beats()[1];
        self::assertSame('heartbeat_failed', $goodbye['events'][0]['kind']);
        self::assertInstanceOf(HeartbeatRequest::class, HeartbeatRequest::fromArray($goodbye));
    }
}
