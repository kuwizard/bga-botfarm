<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Update;

use Botfarm\Agent\Agent;
use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Events;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Agent\System\LocalSystem;
use Botfarm\Agent\System\PowerSwitch;
use Botfarm\Agent\Tasks;
use Botfarm\Agent\Update\Updater;
use Botfarm\Agent\Workers\Work;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\Json;
use Botfarm\Common\Protocol\AgentTarget;
use Botfarm\Common\Protocol\LeasedJob;
use Botfarm\Common\Time;
use Botfarm\Tests\Agent\FakeHttp;
use Botfarm\Tests\Agent\FakeRuntime;
use Botfarm\Tests\Agent\FakeSystem;
use Botfarm\Tests\Agent\Workers\WorkerTestCase;

/** The update with fake releases (their `self-test` is a few lines of PHP), real files, tar and workers. */
final class UpdaterTest extends WorkerTestCase
{
    private const string OLD = 'aaaaaaaaaa';
    private const string NEW = 'bbbbbbbbbb+01234567';

    private FakeHttp $http;
    private Updater $updater;
    private Tasks $tasks;
    private AgentHome $home;
    private FakeRuntime $runtime;
    /** @var list<string> */
    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();
        putenv(Updater::LAUNCHER_ENV . '=1');
        $this->log->onRecord(function (array $r): void {
            $this->texts[] = "{$r['kind']}: {$r['text']}";
        });
        $this->http = new FakeHttp();
        $this->tasks = new Tasks();
        $this->home = new AgentHome($this->dir);
        mkdir($this->home->release(self::OLD), 0700, true);
        symlink('releases/' . self::OLD, $this->home->current());
        $this->updater = $this->makeUpdater();
    }

    protected function tearDown(): void
    {
        putenv(Updater::LAUNCHER_ENV);
        parent::tearDown();
    }

    private function api(): ServerApi
    {
        return new ServerApi($this->http, 'http://s:8787', 'tok', self::OLD);
    }

    private function makeUpdater(): Updater
    {
        return new Updater($this->home, new LocalSystem(), $this->api(), $this->clock, $this->log, self::OLD);
    }

    /** Queues a release for download. */
    private function serve(string $version, ?string $script = null): AgentTarget
    {
        $tree = "{$this->dir}/tree";
        mkdir("{$tree}/bin", 0700, true);
        file_put_contents("{$tree}/bin/botfarm-agent", $script ?? "<?php echo \"self-test ok: agent {$version}\\n\";");
        exec('tar -czf ' . escapeshellarg("{$tree}.tgz") . ' -C ' . escapeshellarg($tree) . ' .');
        $bytes = (string) file_get_contents("{$tree}.tgz");
        self::rm($tree);
        unlink("{$tree}.tgz");
        $this->http->files[] = $bytes;

        return new AgentTarget($version, hash('sha256', $bytes));
    }

    /** Ticks until the fetch under way has ended. */
    private function settle(): void
    {
        $this->updater->tick($this->tasks);
        for ($i = 0; $i < 1000 && $this->tasks->any(); $i++) {
            usleep(5_000);
            $this->tasks->resume();
        }
        self::assertFalse($this->tasks->any());
    }

    public function testTheTargetIsFetchedTestedAndSwitchedTo(): void
    {
        mkdir($this->home->release('cccccccccc')); // from two updates ago
        $this->updater->follow($this->serve(self::NEW), true);
        self::assertFalse($this->updater->ready());
        $this->settle();

        self::assertTrue($this->updater->ready());
        self::assertFalse($this->updater->now());
        self::assertSame('http://s:8787/api/agent/release/bbbbbbbbbb%2B01234567.tar.gz', $this->http->downloads[0]['url']);
        self::assertSame('releases/' . self::OLD, readlink($this->home->current()), 'nothing is switched before activate()');
        $this->settle();
        self::assertCount(1, $this->http->downloads, 'fetched once');

        self::assertTrue($this->updater->activate());
        self::assertSame(['releases/' . self::NEW, 'releases/' . self::OLD], [readlink($this->home->current()), readlink($this->home->previous())]);
        self::assertFileExists($this->home->current() . '/bin/botfarm-agent');
        self::assertSame([self::OLD, self::NEW], array_values(array_diff((array) scandir($this->home->releases()), ['.', '..'])));
    }

    public function testNothingWanted(): void
    {
        foreach ([[null, true], [new AgentTarget(self::OLD, ''), true], [new AgentTarget(self::NEW, ''), false]] as [$target, $auto]) {
            $this->updater->follow($target, $auto);
            $this->settle();
        }
        self::assertSame([], $this->http->downloads);
    }

    public function testATargetTakenBackIsNotSwitchedTo(): void
    {
        $this->updater->follow($this->serve(self::NEW), true);
        $this->settle();
        $this->updater->follow(null, true);
        self::assertFalse($this->updater->ready());
    }

    /** @return iterable<string, array{string, string}> */
    public static function badReleases(): iterable
    {
        yield 'self-test fails' => ['<?php echo "Class not found"; exit(1);', "its self-test failed: Class not found"];
        yield 'does not parse' => ['<?php this is not PHP', 'its self-test failed: '];
        yield 'another version' => ['<?php echo "self-test ok: agent 0.1.0\n";', 'it reports another version'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badReleases')]
    public function testABadReleaseIsNeverSwitchedTo(string $script, string $why): void
    {
        $this->updater->follow($this->serve(self::NEW, $script), true);
        $this->settle();

        self::assertFalse($this->updater->ready());
        self::assertStringContainsString($why, implode("\n", $this->texts));
        self::assertDirectoryDoesNotExist("{$this->home->releases()}/.new");
    }

    public function testAFailureIsRetriedLaterAndSaidOnce(): void
    {
        $target = $this->serve(self::NEW);
        $good = $this->http->files[0];
        $this->http->files = [new TransportError('refused'), new TransportError('refused'), 'not the release', $good];
        $this->updater->follow($target, true);
        $this->settle();
        $this->settle(); // too early
        self::assertCount(1, $this->http->downloads);
        $this->clock->advance(Updater::RETRY_S);
        $this->settle();
        self::assertSame(['update_failed'], $this->logged);

        $this->clock->advance(Updater::RETRY_S);
        $this->settle();
        self::assertStringContainsString('does not match its sha256', $this->texts[1]);

        $this->clock->advance(Updater::RETRY_S);
        $this->settle();
        self::assertTrue($this->updater->ready());
    }

    public function testANewerTargetIsTriedAtOnceAfterAFailure(): void
    {
        $this->updater->follow($this->serve(self::NEW, '<?php exit(1);'), true);
        $this->settle();
        $this->updater->follow($this->serve('dddddddddd'), true);
        $this->settle();
        self::assertTrue($this->updater->ready());
    }

    public function testNotATarballAndNotAVersion(): void
    {
        $this->http->files = ['garbage'];
        $this->updater->follow(new AgentTarget(self::NEW, hash('sha256', 'garbage')), true);
        $this->settle();
        self::assertStringContainsString('cannot extract it', $this->texts[0]);

        $this->updater->follow(new AgentTarget('../../x', str_repeat('0', 64)), true);
        $this->settle();
        self::assertStringContainsString('not an agent version', $this->texts[1]);
        self::assertCount(1, $this->http->downloads);
    }

    public function testNoRoomForTheRelease(): void
    {
        self::rm($this->home->releases());
        file_put_contents($this->home->releases(), '');
        $this->updater->follow($this->serve(self::NEW), true);
        $this->settle();
        self::assertStringContainsString('cannot create', $this->texts[0]);
    }

    public function testASwitchThatFailsKeepsTheOldRelease(): void
    {
        $this->updater->follow($this->serve(self::NEW), true);
        $this->settle();
        self::rm("{$this->home->releases()}/.new");

        self::assertFalse($this->updater->activate());
        self::assertSame('releases/' . self::OLD, readlink($this->home->current()));
        self::assertStringContainsString('Cannot switch', $this->texts[1]);
        self::assertFalse($this->updater->ready());
    }

    public function testActivateNeedsARelease(): void
    {
        $this->expectException(\LogicException::class);
        $this->updater->activate();
    }

    public function testACheckoutRunByHandDoesNotUpdate(): void
    {
        putenv(Updater::LAUNCHER_ENV);
        $this->updater->follow(new AgentTarget(self::NEW, ''), true);
        $this->settle();
        $this->settle();
        self::assertSame(['update_skipped'], $this->logged);
        self::assertStringContainsString('not started by the launcher', (string) $this->updater->request(new AgentTarget(self::NEW, ''), false));
    }

    public function testACommandWinsOverTheTargetAndIsOneTry(): void
    {
        self::assertStringContainsString('is not an agent version', (string) $this->updater->request(new AgentTarget('latest', ''), false));
        self::assertNull($this->updater->request(new AgentTarget(self::OLD, ''), true), 'already there');
        self::assertFalse($this->updater->now());

        $this->updater->follow(new AgentTarget('dddddddddd', ''), false);
        self::assertNull($this->updater->request($this->serve(self::NEW), true));
        $this->settle();
        self::assertTrue($this->updater->ready());
        self::assertTrue($this->updater->now());

        self::assertNull($this->updater->request(new AgentTarget('eeeeeeeeee', ''), true));
        $this->settle(); // 404
        self::assertFalse($this->updater->ready());
        self::assertFalse($this->updater->now());
        $this->clock->advance(Updater::RETRY_S);
        $this->settle();
        self::assertCount(2, $this->http->downloads);
    }

    public function testARollbackIsReportedOnceAndNotFollowedAgainByItself(): void
    {
        file_put_contents($this->home->rollbackFile(), self::NEW . "\n");
        $this->updater->start();
        self::assertSame(['rollback'], $this->logged);
        self::assertStringContainsString(self::NEW, $this->texts[0]);

        $this->updater = $this->makeUpdater();
        $this->updater->start(); // the next start
        self::assertSame(['rollback'], $this->logged);
        $target = $this->serve(self::NEW);
        $this->updater->follow($target, true);
        $this->settle();
        self::assertSame([], $this->http->downloads);

        self::assertNull($this->updater->request($target, false));
        $this->settle();
        self::assertTrue($this->updater->activate());
        self::assertFileDoesNotExist($this->home->rolledBackFile());
    }

    // --- in the agent's loop ---

    /** @param list<string> $games what each game does; one worker plays them one by one */
    private function agent(array $games = []): Agent
    {
        $system = FakeSystem::linux();
        $system->executables = [PowerSwitch::SCRIPT];
        $system->commands['sudo -n ' . PowerSwitch::SCRIPT . ' check'] = "ok\n";
        $code = "{$this->dir}/workspaces/nemesis/" . self::CODE;
        mkdir("{$code}/vendor", 0700, true);
        file_put_contents("{$code}/.ready", str_repeat('a', 40));
        file_put_contents("{$code}/botfarm.json", Json::encode(self::manifest()));
        $workspaces = new Workspaces("{$this->dir}/workspaces", $system, $this->api(), $this->log);
        $work = new Work($this->pool, $this->outbox, $workspaces, $this->api(), HostInfo::gather($system, '8.4.4'), $this->clock, $this->log);
        // As a restarted agent finds them: held, with their code on disk
        $this->pool->add(array_map(static fn(int $i): LeasedJob => self::job($i + 1, $games[$i], 1), array_keys($games)));
        $this->runtime = new FakeRuntime($this->clock);
        $this->runtime->onSleep = static fn() => usleep(5_000); // the workers and the self-test are real
        $this->runtime->stopAfter = 1500;

        return new Agent(
            $this->api(), new MetricsCollector($system, '/nonexistent', fn() => [], fn() => null), new Events(), new StatusFile($this->home->statusFile()),
            $this->runtime, $this->clock, $this->log, null, $workspaces, $work, updater: $this->updater, power: new PowerSwitch($system),
        );
    }

    /**
     * The server: one worker, this target, and these commands on every heartbeat until they are acked.
     *
     * @param list<array<string, mixed>> $commands
     * @param (\Closure(int): ?HttpReply)|null $onAck gets the ack's number; null lets it through
     */
    private function answer(?AgentTarget $target, array $commands = [], ?\Closure $onAck = null): void
    {
        $acks = 0;
        $reply = function (string $url) use (&$reply, &$acks, &$commands, $target, $onAck): HttpReply {
            array_unshift($this->http->replies, $reply);
            if (str_ends_with($url, '/heartbeat')) {
                $body = FakeHttp::heartbeatReply($commands);
                $body['settings']['max_workers'] = 1;
                $body['agent_target'] = $target?->toArray();

                return FakeHttp::json(200, $body);
            }
            if (str_ends_with($url, '/ack')) {
                $refused = $onAck === null ? null : $onAck(++$acks);
                if ($refused !== null) {
                    return $refused;
                }
                $commands = [];
            }

            return FakeHttp::json(200, match (true) {
                str_ends_with($url, '/lease') => ['jobs' => [], 'bundles' => []],
                str_ends_with($url, '/results') => ['accepted' => [], 'duplicate' => [], 'rejected' => []],
                default => [],
            });
        };
        $this->http->replies = [$reply];
    }

    /** @return list<array<string, mixed>> */
    private function bodies(string $path): array
    {
        return array_values(array_map(static fn(array $c): array => $c['body'], array_filter($this->http->calls, static fn(array $c): bool => str_ends_with($c['url'], $path))));
    }

    /** @return array<string, mixed> */
    private function goodbye(): array
    {
        $beats = $this->bodies('/heartbeat');

        return $beats[count($beats) - 1];
    }

    public function testTheAgentFinishesTheRunningBatchKeepsTheRestAndExits75(): void
    {
        $agent = $this->agent(['slow', 'pass']);
        $this->answer($this->serve(self::NEW));

        self::assertSame(Agent::EXIT_RESTART, $agent->run());

        $posted = array_merge(...array_column($this->bodies('/results'), 'results'));
        self::assertSame([1 => 'pass'], array_column($posted, 'status', 'job'));
        self::assertSame([['reason' => 'restart'], 'stopping', [2]], [$this->goodbye()['goodbye'], $this->goodbye()['state'], $this->goodbye()['held']]);
        self::assertSame('releases/' . self::NEW, readlink($this->home->current()));
    }

    public function testModeNowCutsTheRunningGamesOffWithoutBlame(): void
    {
        $agent = $this->agent(['hang', 'pass']);
        $target = $this->serve(self::NEW);
        $this->answer(null, [['id' => 7, 'kind' => 'update_agent', 'args' => [...$target->toArray(), 'mode' => 'now']]]);

        self::assertSame(Agent::EXIT_RESTART, $agent->run());

        self::assertSame('done', $this->bodies('/ack')[0]['outcome'][7]);
        $results = $this->bodies('/results')[0]['results'];
        self::assertSame([1, 'memory'], [$results[0]['job'], $results[0]['error']['kind']]);
        self::assertSame([2], $this->pool->held(), 'what had not started waits for the new version');
    }

    public function testWhileItWaitsItSaysUpdatingAndStartsNothing(): void
    {
        $agent = $this->agent(['hang', 'pass']);
        $this->pool->prepared('nemesis', self::CODE, "{$this->dir}/workspaces/nemesis/" . self::CODE);
        $this->answer($this->serve(self::NEW));
        for ($i = 0; $i < 400 && !$this->updater->ready(); $i++) {
            $agent->tick();
            usleep(5_000);
        }
        $this->clock->advance(5);
        $agent->tick();

        self::assertSame('updating', $this->goodbye()['state']);
        self::assertSame([1, [2, 1]], [count($this->pool->pids()), $this->pool->held()]);
        self::assertSame('releases/' . self::OLD, readlink($this->home->current()));
    }

    /** @var list<array<string, mixed>> */
    private const array RESTART = [['id' => 7, 'kind' => 'restart_agent', 'args' => []]];

    public function testRestartAgentWaitsForItsAckAndKeepsTheJobs(): void
    {
        $agent = $this->agent(['hang']);
        $this->answer(null, self::RESTART, static fn(int $ack): ?HttpReply => $ack === 1 ? new HttpReply(502, 'lost') : null);

        self::assertSame(Agent::EXIT_RESTART, $agent->run());

        self::assertCount(2, $this->bodies('/ack'));
        self::assertCount(3, $this->bodies('/heartbeat'), 'the unacked one did not restart it');
        self::assertSame([['reason' => 'restart'], [1]], [$this->goodbye()['goodbye'], $this->goodbye()['held']]);
        self::assertSame([1], $this->pool->held(), 'for the next start');
    }

    public function testAStopSignalWinsOverARestart(): void
    {
        $agent = $this->agent();
        $this->answer(null, self::RESTART, function (): ?HttpReply {
            self::assertNotNull($this->runtime->stop);
            ($this->runtime->stop)();

            return null;
        });

        self::assertSame(0, $agent->run());
        self::assertSame(['reason' => 'shutdown'], $this->goodbye()['goodbye']);
    }

    public function testGoingOffAndRestartingDoNotMix(): void
    {
        $off = ['id' => 1, 'kind' => 'power_off', 'args' => ['until' => Time::format($this->clock->now()->modify('+8 hours')), 'mode' => 'off']];
        $agent = $this->agent(['hang']); // so the switch waits
        $this->answer(null, [$off, ...self::RESTART]);
        $agent->tick();
        self::assertSame(['1' => 'done', '7' => 'failed: it is about to go off; End drain cancels that'], $this->bodies('/ack')[0]['outcome']);

        $this->http->calls = [];
        self::assertNull($this->updater->request($this->serve(self::NEW), false));
        $this->settle();
        $this->answer(null, [['id' => 8] + $off]);
        $this->clock->advance(5);
        $agent->tick();
        self::assertSame(['8' => 'failed: an update is under way; try again in a minute'], $this->bodies('/ack')[0]['outcome']);
    }

    public function testCommandsThatCannotBeDone(): void
    {
        $agent = $this->agent();
        putenv(Updater::LAUNCHER_ENV);
        $args = ['version' => self::NEW, 'sha256' => str_repeat('0', 64)];
        $this->answer(null, [
            ['id' => 1, 'kind' => 'restart_agent', 'args' => []],
            ['id' => 2, 'kind' => 'update_agent', 'args' => $args],
            ['id' => 3, 'kind' => 'update_agent', 'args' => ['mode' => 'later'] + $args],
            ['id' => 4, 'kind' => 'update_agent', 'args' => ['version' => self::NEW]],
        ]);
        $agent->tick();

        $outcome = $this->bodies('/ack')[0]['outcome'];
        self::assertStringContainsString('not started by the launcher', $outcome[1]);
        self::assertStringContainsString('not started by the launcher', $outcome[2]);
        self::assertStringContainsString('needs a version', $outcome[3]);
        self::assertStringContainsString('needs a version', $outcome[4]);
    }

    public function testACommandSurvivesTheFailureOfTheTargetBeingFetched(): void
    {
        $this->updater->follow($this->serve('dddddddddd', '<?php exit(1);'), true);
        $this->updater->tick($this->tasks);
        self::assertTrue($this->tasks->running(Updater::TASK));
        self::assertNull($this->updater->request($this->serve(self::NEW), true));
        $this->settle(); // the target fails its self-test
        self::assertSame(['update_failed'], $this->logged);

        $this->settle();
        self::assertTrue($this->updater->ready());
        self::assertTrue($this->updater->now());
    }
}
