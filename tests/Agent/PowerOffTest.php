<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Agent;
use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Events;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Agent\System\PowerSwitch;
use Botfarm\Agent\Workers\Outbox;
use Botfarm\Agent\Workers\Pool;
use Botfarm\Agent\Workers\Work;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Time;
use Botfarm\Common\Version;
use PHPUnit\Framework\TestCase;

/** The `power_off` command (H6) through the agent's loop, with the root script's answers faked. */
final class PowerOffTest extends TestCase
{
    private const string UNTIL = '2026-12-06T18:00:00Z';
    private const string RUN = 'sudo -n ' . PowerSwitch::SCRIPT;

    private FrozenClock $clock;
    private FakeHttp $http;
    private FakeSystem $system;
    private FakeRuntime $runtime;
    private Events $events;
    private Outbox $outbox;
    private bool $takesResults = true;
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-power-' . bin2hex(random_bytes(4));
        $this->clock = new FrozenClock('2026-12-06T10:00:00Z');
        $this->http = new FakeHttp();
        $this->system = FakeSystem::linux();
        $this->system->executables = [PowerSwitch::SCRIPT];
        $at = Time::parse(self::UNTIL)->getTimestamp();
        $this->system->commands += [self::RUN . ' check' => "ok\n", self::RUN . " set {$at}" => "ok\n", self::RUN . " off {$at}" => "ok\n", self::RUN . " sleep {$at}" => "ok\n"];
        $this->runtime = new FakeRuntime($this->clock);
        $this->events = new Events();
        $this->outbox = new Outbox();
    }

    protected function tearDown(): void
    {
        foreach (['agent.log', 'status.json'] as $file) {
            @unlink("{$this->dir}/{$file}");
        }
        foreach (['batches', 'worker-logs', 'workspaces', ''] as $dir) {
            @rmdir("{$this->dir}/{$dir}");
        }
    }

    private function agent(bool $withSwitch = true): Agent
    {
        $log = new Log("{$this->dir}/agent.log", $this->clock);
        $this->events->listenTo($log);
        $collector = new MetricsCollector($this->system, '/nonexistent', fn() => [], fn() => null);
        $api = new ServerApi($this->http, 'http://s:8787', 'tok', Version::CURRENT);
        $workspaces = new Workspaces("{$this->dir}/workspaces", $this->system, $api, $log);
        $pool = new Pool("{$this->dir}/batches", "{$this->dir}/worker-logs", 'attic', $this->outbox, $this->system, $this->clock, $log, fn() => null);
        $work = new Work($pool, $this->outbox, $workspaces, $api, HostInfo::gather($this->system), $this->clock, $log);

        return new Agent($api, $collector, $this->events, new StatusFile("{$this->dir}/status.json"), $this->runtime, $this->clock, $log,
            workspaces: $workspaces, work: $work, power: $withSwitch ? new PowerSwitch($this->system) : null);
    }

    /** An agent with a result that the server doesn't take yet, so it isn't done. */
    private function agentWithAResult(): Agent
    {
        $this->takesResults = false;
        $agent = $this->agent();
        $this->outbox->add(JobResult::fromArray(['job' => 5, 'attempt' => 1, 'status' => 'cancelled', 'finished_at' => '2026-12-06T09:59:00Z']));

        return $agent;
    }

    /**
     * Answers each path by itself: the first heartbeat with the commands, a lease with nothing.
     *
     * @param list<array<string, mixed>> $commands
     * @param ?\Closure(array<string, mixed>): ?HttpReply $goodbye the answer to a goodbye
     */
    private function serve(array $commands, ?\Closure $goodbye = null): void
    {
        $this->http->replies = array_fill(0, 2000, function (string $url, array $body) use (&$commands, $goodbye): HttpReply {
            if (str_ends_with($url, '/heartbeat')) {
                $now = $commands;
                $commands = [];

                return (isset($body['goodbye']) && $goodbye !== null ? $goodbye($body) : null) ?? FakeHttp::json(200, FakeHttp::heartbeatReply($now));
            }

            if (str_ends_with($url, '/results') && !$this->takesResults) {
                return FakeHttp::json(500, ['error' => 'internal', 'message' => 'later']);
            }

            return FakeHttp::json(200, match (true) {
                str_ends_with($url, '/lease') => ['jobs' => [], 'bundles' => (object) []],
                str_ends_with($url, '/results') => ['accepted' => array_column((array) $body['results'], 'job'), 'duplicate' => [], 'rejected' => []],
                default => [],
            });
        });
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function command(array $args = [], int $id = 1): array
    {
        return ['id' => $id, 'kind' => 'power_off', 'args' => $args + ['until' => self::UNTIL, 'mode' => 'off']];
    }

    /** @return list<array<string, mixed>> */
    private function bodies(string $path): array
    {
        return array_column(array_values(array_filter($this->http->calls, static fn(array $c): bool => str_ends_with($c['url'], $path))), 'body');
    }

    /** @return list<string> what was asked of the script */
    private function asked(): array
    {
        return array_values(array_map(
            static fn(string $line): string => explode(' ', substr($line, strlen(self::RUN) + 1))[0],
            array_filter($this->system->ran, static fn(string $line): bool => str_starts_with($line, self::RUN)),
        ));
    }

    /** @return list<string> */
    private function warnings(): array
    {
        return array_values(array_map(static fn($e): string => $e->text, array_filter($this->events->pending(), static fn($e): bool => $e->kind === 'power_off_failed')));
    }

    public function testOffSetsTheClockSaysUntilWhenAndSendsNothingMore(): void
    {
        $this->serve([self::command()]);
        $agent = $this->agent();
        // systemd's stop signal comes 3 s after the switch
        $this->runtime->onSleep = function (): void {
            if (in_array('off', $this->asked(), true) && $this->runtime->stopAfter === null) {
                $this->runtime->stopAfter = count($this->runtime->sleeps) + 3;
            }
        };

        self::assertSame(0, $agent->run());

        self::assertSame(['1' => 'done'], $this->bodies('/ack')[0]['outcome']);
        self::assertSame(['check', 'check', 'set', 'off'], $this->asked(), 'the first is the computer describing itself');
        $beats = $this->bodies('/heartbeat');
        self::assertSame(['reason' => 'power_off', 'until' => self::UNTIL], $beats[count($beats) - 1]['goodbye']);
        self::assertCount(1, array_column($beats, 'goodbye'), 'one goodbye');
        self::assertSame([], $this->bodies('/lease'), 'nothing new was asked for');
    }

    public function testItWaitsForTheResultsToBeSent(): void
    {
        $this->serve([self::command()]);
        $agent = $this->agentWithAResult();
        $agent->tick();
        self::assertNotContains('set', $this->asked());

        $this->takesResults = true;
        $this->clock->advance(5);
        $this->runtime->stopAfter = 200; // if it never goes
        $this->runtime->onSleep = function (): void {
            if (in_array('off', $this->asked(), true)) {
                $this->runtime->stopAfter = 1;
            }
        };
        $agent->run();

        self::assertContains('off', $this->asked());
        $beats = $this->bodies('/heartbeat');
        self::assertSame([], $beats[count($beats) - 1]['held']);
        self::assertSame('power_off', $beats[count($beats) - 1]['goodbye']['reason']);
    }

    public function testAfterASleepTheSameAgentGoesOn(): void
    {
        $this->serve([self::command(['mode' => 'sleep'])]);
        $this->system->handler = function (string $line): ?array {
            if (str_starts_with($line, self::RUN . ' sleep')) {
                $this->clock->advance(8 * 3600);
            }

            return null;
        };
        $this->runtime->stopAfter = 40;

        self::assertSame(0, $this->agent()->run());

        $beats = $this->bodies('/heartbeat');
        self::assertSame(['power_off', 'shutdown'], array_column(array_column($beats, 'goodbye'), 'reason'), 'the second is the test ending');
        self::assertNotSame([], $this->bodies('/lease'), 'it takes games again');
        self::assertSame([], $this->warnings());
    }

    public function testAComputerThatDoesNotSwitchOffGoesOnAndSaysSo(): void
    {
        $this->serve([self::command()]);
        $this->runtime->stopAfter = Agent::OFF_WAIT_S + 60;

        $this->agent()->run();

        $beats = $this->bodies('/heartbeat');
        $texts = array_column(array_merge(...array_column($beats, 'events')), 'text');
        self::assertContains('Not switched off, and playing on: It was told to switch off, and did not', $texts);
        self::assertSame('shutdown', $beats[count($beats) - 1]['goodbye']['reason']);
    }

    /** @return iterable<string, array{string, ?string, string}> */
    public static function scriptFailures(): iterable
    {
        yield 'the clock' => ['set', "the clock did not keep the time it was given\n", 'the clock did not keep the time it was given'];
        yield 'going' => ['off', "rtcwake: no\n", 'rtcwake: no'];
        yield 'silence' => ['set', "\n", PowerSwitch::SCRIPT . ' said nothing'];
        yield 'sudo' => ['set', null, 'sudo does not allow ' . PowerSwitch::SCRIPT . ': run the installer once more'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('scriptFailures')]
    public function testItStaysOnWhenTheScriptFails(string $action, ?string $answer, string $why): void
    {
        $this->serve([self::command()]);
        $this->system->handler = static fn(string $line): ?array => str_starts_with($line, self::RUN . " {$action}") ? [$answer] : null;
        $agent = $this->agent();
        for ($i = 0; $i < 3; $i++) {
            $agent->tick();
        }
        $texts = [...$this->warnings(), ...array_column(array_merge(...array_column($this->bodies('/heartbeat'), 'events')), 'text')];
        self::assertContains("Not switched off, and playing on: {$why}", $texts);
        self::assertSame($action === 'off', in_array('power_off', array_column(array_column($this->bodies('/heartbeat'), 'goodbye'), 'reason'), true), 'no goodbye before the clock is set');
    }

    public function testItStaysOnWhenTheServerDoesNotTakeTheGoodbye(): void
    {
        $this->serve([self::command()], static fn(): never => throw new TransportError('down'));
        $agent = $this->agent();
        $agent->tick();
        $agent->tick();

        self::assertNotContains('off', $this->asked());
        self::assertStringContainsString('The server did not take the goodbye: unreachable', $this->warnings()[0]);
    }

    public function testItStaysOnWhenTheGamesTookTooLong(): void
    {
        $this->serve([self::command()]);
        $agent = $this->agentWithAResult();
        $agent->tick();
        $this->takesResults = true;
        $this->clock->advance(8 * 3600 - Agent::MIN_OFF_S + 1);
        $agent->tick();
        $agent->tick();

        self::assertNotContains('set', $this->asked());
        self::assertStringContainsString('The games it held took until now', $this->warnings()[0]);
    }

    public function testUndrainCancelsIt(): void
    {
        $this->serve([self::command(), ['id' => 2, 'kind' => 'undrain', 'args' => []]]);
        $agent = $this->agent();
        $agent->tick();
        $agent->tick();

        self::assertSame(['1' => 'done', '2' => 'done'], $this->bodies('/ack')[0]['outcome']);
        self::assertNotContains('set', $this->asked());
        self::assertNotSame([], $this->bodies('/lease'));
    }

    /** @return iterable<string, array{array<string, mixed>, ?string, string}> */
    public static function refusals(): iterable
    {
        yield 'no mode' => [['mode' => 'nap'], 'ok', 'failed: power_off needs a time, and mode off or sleep'];
        yield 'no time' => [['until' => 'tonight'], 'ok', 'failed: power_off needs a time, and mode off or sleep'];
        yield 'delivered again after it was off' => [['until' => '2026-12-06T09:00:00Z'], 'ok', 'failed: it was to be back at 2026-12-06T09:00:00Z, which is too soon'];
        yield 'a clock that was reset' => [[], 'its built-in clock is wrong', 'failed: its built-in clock is wrong'];
    }

    /** @param array<string, mixed> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function testARefusalIsTheCommandsAnswer(array $args, string $check, string $outcome): void
    {
        $this->serve([self::command($args)]);
        $this->system->commands[self::RUN . ' check'] = $check;
        $agent = $this->agent();
        $agent->tick();
        $agent->tick();

        self::assertSame(['1' => $outcome], $this->bodies('/ack')[0]['outcome']);
        self::assertNotContains('set', $this->asked());
    }

    public function testAComputerTheInstallerDidNotAllow(): void
    {
        $this->system->executables = [];
        $this->serve([self::command()]);
        $this->agent()->tick();
        self::assertSame(['1' => 'failed: the installer did not allow it on this computer'], $this->bodies('/ack')[0]['outcome']);
        self::assertNull(HostInfo::gather($this->system)->power);

        $this->http->calls = [];
        $this->serve([self::command()]);
        $this->agent(withSwitch: false)->tick();
        self::assertStringStartsWith('failed: power_off is not supported by agent', $this->bodies('/ack')[0]['outcome']['1']);
    }

    public function testPeopleLoggedInAreCounted(): void
    {
        $switch = new PowerSwitch($this->system);
        self::assertNull($switch->logins(), 'loginctl fails: not known');
        // From lenovo and dell, 2026-12-25, and a login screen
        $this->system->commands['loginctl list-sessions --no-legend'] = "1 1000 kuwizard - 1458 manager - no -\n4 1000 kuwizard - 1883 user    - no -\nc2 1000 kuwizard - 1969 user    - no -\nc1 120 gdm seat0 900 greeter tty1 no -\n";
        self::assertSame(2, $switch->logins());
        $this->system->commands['loginctl list-sessions --no-legend'] = "1 1000 kuwizard - 1458 manager - no -\n";
        self::assertSame(0, $switch->logins());
        $this->serve([]);
        $this->agent()->tick();
        self::assertSame(0, $this->bodies('/heartbeat')[0]['logins']);

        $this->system->executables = [];
        self::assertNull($switch->logins(), 'a computer that never goes off need not ask');
    }

    public function testTheComputerSaysWhetherItCan(): void
    {
        self::assertSame('ready', HostInfo::gather($this->system)->toClientInfo()->toArray()['power']);
        $this->system->commands[self::RUN . ' check'] = "its clock is wrong\n";
        self::assertSame('its clock is wrong', HostInfo::gather($this->system)->toClientInfo()->power);
    }
}
