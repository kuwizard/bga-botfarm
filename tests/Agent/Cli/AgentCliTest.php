<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Cli;

use Botfarm\Agent\Cli\AgentCli;
use Botfarm\Agent\Config\AgentConfig;
use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Json;
use Botfarm\Tests\Agent\FakeHttp;
use Botfarm\Tests\Agent\FakeRuntime;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

final class AgentCliTest extends TestCase
{
    private string $dir;
    private FakeSystem $system;
    private FakeHttp $http;
    private FrozenClock $clock;
    private FakeRuntime $runtime;
    /** @var resource */
    private $out;
    /** @var resource */
    private $err;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-clitest-' . bin2hex(random_bytes(4));
        $this->system = FakeSystem::linux();
        $this->system->env['BOTFARM_AGENT_HOME'] = $this->dir;
        $this->http = new FakeHttp();
        $this->clock = new FrozenClock('2026-12-06T10:00:00Z');
        $this->runtime = new FakeRuntime($this->clock);
        $this->out = self::stream();
        $this->err = self::stream();
    }

    protected function tearDown(): void
    {
        foreach (array_merge((array) glob("{$this->dir}/logs/*"), (array) glob("{$this->dir}/*")) as $file) {
            @unlink((string) $file);
        }
        @rmdir("{$this->dir}/logs");
        @rmdir($this->dir);
    }

    /** @return resource */
    private static function stream()
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        return $stream;
    }

    /** @param list<string> $args */
    private function cli(array $args): int
    {
        return (new AgentCli($this->system, $this->http, $this->runtime, $this->clock, $this->out, $this->err))->run($args);
    }

    private function out(): string
    {
        rewind($this->out);

        return (string) stream_get_contents($this->out);
    }

    private function err(): string
    {
        rewind($this->err);

        return (string) stream_get_contents($this->err);
    }

    private function home(): AgentHome
    {
        return new AgentHome($this->dir);
    }

    private function enrollAs(string $name = 'attic'): void
    {
        (new AgentConfig('http://s:8787', 4, 'tok', $name))->save($this->home());
    }

    /** @return list<string> */
    private function enrollArgs(string ...$extra): array
    {
        return array_values(['enroll', '--server', 'http://s:8787/', '--token', 'enr-1', '--name', 'attic', ...$extra]);
    }

    public function testEnrollSendsTheHostAndStoresTheToken(): void
    {
        $this->http->replies[] = FakeHttp::json(200, ['client_id' => 4, 'token' => 'tok']);

        self::assertSame(0, $this->cli($this->enrollArgs('--location', 'attic, Riga')));

        $call = $this->http->calls[0];
        self::assertSame('http://s:8787/api/agent/enroll', $call['url']);
        self::assertSame('enr-1', $call['body']['enroll_token']);
        self::assertSame(['attic', 'attic, Riga', 'attic', 'linux', true, 2, 4, 7870], [
            $call['body']['name'], $call['body']['location'], $call['body']['hostname'], $call['body']['os'], $call['body']['wsl'],
            $call['body']['cpus'], $call['body']['threads'], $call['body']['mem_total_mb'],
        ]);
        self::assertNull($call['body']['mysql_version']);
        self::assertEquals(new AgentConfig('http://s:8787', 4, 'tok', 'attic'), AgentConfig::load($this->home()));
        self::assertStringContainsString('Enrolled as client 4 (attic)', $this->out());
    }

    public function testEnrollWithEqualsSigns(): void
    {
        $this->http->replies[] = FakeHttp::json(200, ['client_id' => 4, 'token' => 'tok']);

        self::assertSame(0, $this->cli(['enroll', '--server=http://s:8787', '--token=enr-1', '--name=attic']));
        self::assertNull($this->http->calls[0]['body']['location']);
    }

    public function testEnrollRefusesToEnrollTwice(): void
    {
        $this->enrollAs();

        self::assertSame(1, $this->cli($this->enrollArgs()));
        self::assertStringContainsString('Already enrolled', $this->err());
        self::assertSame([], $this->http->calls);

        $this->http->replies[] = FakeHttp::json(200, ['client_id' => 9, 'token' => 'new']);
        self::assertSame(0, $this->cli($this->enrollArgs('--force')));
        self::assertSame(9, AgentConfig::load($this->home())?->clientId);
    }

    public function testEnrollNeedsItsOptions(): void
    {
        self::assertSame(2, $this->cli(['enroll', '--server', 'http://s:8787', '--name', 'attic']));
        self::assertStringContainsString('enroll needs --token', $this->err());
    }

    public function testEnrollRejectsABadServerOrName(): void
    {
        self::assertSame(2, $this->cli(['enroll', '--server', 'mac', '--token', 't', '--name', 'attic']));
        self::assertStringContainsString('Server must look like', $this->err());

        self::assertSame(2, $this->cli(['enroll', '--server', 'http://s:8787', '--token', 't', '--name', 'Attic Laptop']));
        self::assertStringContainsString('enroll.name', $this->err());
        self::assertSame([], $this->http->calls);
    }

    public function testEnrollWhenTheServerIsAway(): void
    {
        $this->http->replies[] = new TransportError('Connection refused');

        self::assertSame(1, $this->cli($this->enrollArgs()));
        self::assertStringContainsString('Cannot reach http://s:8787: Connection refused', $this->err());
        self::assertNull(AgentConfig::load($this->home()));
    }

    public function testEnrollRefusedByTheServer(): void
    {
        $this->http->replies[] = FakeHttp::json(401, ['error' => 'unauthorized', 'message' => 'Token already used']);

        self::assertSame(1, $this->cli($this->enrollArgs()));
        self::assertStringContainsString('The server refused: unauthorized: Token already used', $this->err());
    }

    public function testRunNeedsEnrollment(): void
    {
        self::assertSame(1, $this->cli(['run']));
        self::assertStringContainsString('Not enrolled', $this->err());
    }

    public function testRunHeartbeatsUntilStopped(): void
    {
        $this->enrollAs();
        $this->runtime->stopAfter = 24; // 6 s: beats at 0 and 5, then the goodbye
        $this->system->alive = [];

        self::assertSame(0, $this->cli(['run']));

        $states = array_column(array_map(fn(array $c) => $c['body'], $this->http->calls), 'state');
        self::assertSame(['idle', 'idle', 'stopping'], $states);
        self::assertSame('Bearer tok', $this->http->calls[0]['headers']['Authorization']);
        self::assertStringContainsString('agent_start', $this->err()); // the foreground shows the log
        self::assertFileExists($this->home()->logFile());
        self::assertSame('stopping', ($this->saved())['state']);
    }

    public function testRunRefusesASecondAgent(): void
    {
        $this->enrollAs();
        (new StatusFile($this->home()->statusFile()))->write($this->statusData(pid: 999, state: 'idle'));
        $this->system->alive = [999];

        self::assertSame(1, $this->cli(['run']));
        self::assertStringContainsString('An agent already runs (pid 999)', $this->err());
    }

    public function testRunTakesOverFromAStoppedOrDeadAgent(): void
    {
        $this->enrollAs();
        $this->runtime->stopAfter = 1;

        (new StatusFile($this->home()->statusFile()))->write($this->statusData(pid: 999, state: 'stopping'));
        $this->system->alive = [999]; // a pid reused by something else after the goodbye
        self::assertSame(0, $this->cli(['run']));

        (new StatusFile($this->home()->statusFile()))->write($this->statusData(pid: 999, state: 'idle'));
        $this->system->alive = []; // crashed
        $this->runtime->sleeps = [];
        self::assertSame(0, $this->cli(['run']));
    }

    public function testRunOnWslSamplesTheHost(): void
    {
        $this->enrollAs();
        $this->runtime->stopAfter = 1;

        $this->cli(['run']);

        self::assertContains('powershell.exe -NoProfile -Command (Get-CimInstance Win32_OperatingSystem) | Select FreePhysicalMemory,TotalVisibleMemorySize | ConvertTo-Json', $this->system->ran);
    }

    public function testRunOnTheMacDoesNotAndSeesMysql(): void
    {
        $this->system = FakeSystem::mac();
        $this->system->env['BOTFARM_AGENT_HOME'] = $this->dir;
        $this->system->files[$this->home()->mysqlPidFile()] = "5150\n";
        $this->system->alive = [5150];
        $this->system->commands['ps -o rss= -p 5150'] = "1048576\n";
        $this->enrollAs();
        $this->runtime->stopAfter = 1;

        $this->cli(['run']);

        self::assertSame(1024, $this->http->calls[0]['body']['metrics']['mysql_rss_mb']);
        self::assertArrayNotHasKey('host', $this->http->calls[0]['body']['metrics']);
    }

    public function testRunIgnoresADeadMysqlPid(): void
    {
        $this->enrollAs();
        $this->system->files[$this->home()->mysqlPidFile()] = "5150\n";
        $this->system->alive = [];
        $this->runtime->stopAfter = 1;

        $this->cli(['run']);

        self::assertNull($this->http->calls[0]['body']['metrics']['mysql_rss_mb']);
    }

    public function testStatusNotEnrolled(): void
    {
        self::assertSame(1, $this->cli(['status']));
        self::assertStringContainsString('Not enrolled', $this->err());
    }

    public function testStatusOfARunningAgent(): void
    {
        $this->enrollAs();
        (new StatusFile($this->home()->statusFile()))->write($this->statusData(pid: 999, state: 'idle', okAt: '2026-12-06T09:59:55Z'));
        $this->system->alive = [999];

        self::assertSame(0, $this->cli(['status']));
        $out = $this->out();
        self::assertStringContainsString('attic (id 4)', $out);
        self::assertStringContainsString('running (pid 999), state idle, version 0.1.0', $out);
        self::assertStringContainsString('5 s ago', $out);
        self::assertStringContainsString('5000 of 8000 MB available', $out);
        self::assertStringContainsString('last error  none', $out);
    }

    public function testStatusJson(): void
    {
        $this->enrollAs();
        (new StatusFile($this->home()->statusFile()))->write($this->statusData(pid: 999, state: 'idle', okAt: '2026-12-06T09:59:55Z', error: 'unreachable'));
        $this->system->alive = [999];

        self::assertSame(0, $this->cli(['status', '--json']));
        $json = Json::decodeObject($this->out());
        self::assertSame([true, 999, 'idle', 5, 'unreachable', 'attic'], [$json['running'], $json['pid'], $json['state'], $json['last_ok_age_s'], $json['last_error'], $json['name']]);
    }

    public function testStatusOfAnAgentThatIsNotRunning(): void
    {
        $this->enrollAs();
        self::assertSame(1, $this->cli(['status']));
        self::assertStringContainsString('not running', $this->out());
        self::assertStringContainsString('server seen never', $this->out());
        self::assertStringContainsString('memory      unknown', $this->out());

        (new StatusFile($this->home()->statusFile()))->write($this->statusData(pid: 999, state: 'idle', okAt: '2026-12-06T09:59:55Z'));
        $this->system->alive = []; // the file is from a crashed run
        self::assertSame(1, $this->cli(['status', '--json']));
        $json = Json::decodeObject(array_slice(explode("\n", trim($this->out())), -1)[0]);
        self::assertFalse($json['running']);
        self::assertNull($json['state']);
    }

    public function testUsage(): void
    {
        self::assertSame(2, $this->cli([]));
        self::assertStringContainsString('Usage: botfarm-agent', $this->err());
        self::assertSame(0, $this->cli(['--help']));
        self::assertStringContainsString('enroll --server', $this->out());
    }

    /** @param list<string> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('badCommandLines')]
    public function testBadCommandLines(array $args, string $message): void
    {
        self::assertSame(2, $this->cli($args));
        self::assertStringContainsString($message, $this->err());
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function badCommandLines(): iterable
    {
        yield 'unknown command' => [['restart'], 'Unknown command: restart'];
        yield 'unknown option' => [['status', '--verbose'], 'Unexpected argument: --verbose'];
        yield 'a stray word' => [['run', 'now'], 'Unexpected argument: now'];
        yield 'a flag with a value' => [['status', '--json=1'], '--json takes no value'];
        yield 'an option without a value' => [['enroll', '--server'], '--server needs a value'];
    }

    /** @return array<string, mixed> */
    private function saved(): array
    {
        return (new StatusFile($this->home()->statusFile()))->read() ?? self::fail('No status file');
    }

    /** @return array{pid: int, version: string, started_at: string, state: string, last_heartbeat_at: ?string, last_ok_at: ?string, last_error: ?string, settings: ?array<string, mixed>, metrics: ?array<string, mixed>, unreadable: list<string>} */
    private function statusData(int $pid, string $state, ?string $okAt = null, ?string $error = null): array
    {
        return [
            'pid' => $pid, 'version' => '0.1.0', 'started_at' => '2026-12-06T09:00:00Z', 'state' => $state,
            'last_heartbeat_at' => $okAt, 'last_ok_at' => $okAt, 'last_error' => $error, 'settings' => null,
            'metrics' => $okAt === null ? null : ['mem_avail_mb' => 5000, 'mem_total_mb' => 8000], 'unreadable' => [],
        ];
    }
}
