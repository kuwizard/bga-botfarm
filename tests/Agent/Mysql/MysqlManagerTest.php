<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Mysql;

use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Events;
use Botfarm\Agent\Mysql\MysqlManager;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Tests\Agent\FakeProbe;
use Botfarm\Tests\Agent\FakeRuntime;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

final class MysqlManagerTest extends TestCase
{
    private const string MYSQLD = '/opt/homebrew/opt/mysql@8.4/bin/mysqld';
    private const string CLIENT = '/opt/homebrew/opt/mysql@8.4/bin/mysql';
    private const string ROOT = '/home/p/.botfarm/agent/mysql';
    private const string DATA = '/dev/shm/botfarm-mysql';

    private FakeSystem $system;
    private FakeProbe $probe;
    private FakeRuntime $runtime;
    private FrozenClock $clock;
    private Events $events;
    private Log $log;
    /** @var list<array{level: string, kind: string, text: string}> */
    private array $logged = [];
    private MysqlManager $mysql;

    // What the pretend mysqld does
    private bool $serverUp = false;
    private bool $passwordSet = false;
    private bool $initFails = false;
    private bool $passwordFails = false;
    private bool $comesUp = true;
    private bool $otherMysqldRuns = false;
    private bool $probeDown = false;

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-06T10:00:00Z');
        $this->runtime = new FakeRuntime($this->clock);
        $this->probe = new FakeProbe();
        $this->events = new Events();
        $this->log = new Log(null, $this->clock);
        $this->log->onRecord(function (array $r): void {
            $this->logged[] = ['level' => $r['level'], 'kind' => $r['kind'], 'text' => $r['text']];
        });
        $this->system = FakeSystem::linux();
        $this->system->dirs = ['/dev/shm'];
        $this->system->executables = [self::MYSQLD, self::CLIENT];
        $this->system->commands[self::MYSQLD . ' --version'] = self::MYSQLD . "  Ver 8.4.4 for Linux on x86_64 (MySQL Community Server - GPL)\n";
        $this->probe->live = fn() => !$this->probeDown && $this->serverUp && $this->passwordSet;
        $this->system->handler = $this->pretendMysqld(...);
        $this->mysql = $this->manager();
    }

    private function manager(int $bufferMb = MysqlManager::DEFAULT_BUFFER_POOL_MB): MysqlManager
    {
        return new MysqlManager($this->system, $this->probe, $this->runtime, $this->clock, $this->log, $this->events, new AgentHome('/home/p/.botfarm/agent'), $bufferMb);
    }

    /** @return array{0: ?string}|null */
    private function pretendMysqld(string $line): ?array
    {
        if (str_contains($line, '--initialize-insecure')) {
            if (!$this->initFails) {
                $this->system->dirs[] = self::DATA;
            }

            return [$this->initFails ? null : ''];
        }
        if (str_starts_with($line, 'pgrep')) {
            return [$this->otherMysqldRuns ? "123\n" : null];
        }
        if (str_contains($line, 'nohup')) {
            $this->serverUp = $this->comesUp;
            if ($this->comesUp) {
                $this->probeDown = false;
                $this->system->files[self::ROOT . '/mysqld.pid'] = "777\n";
                $this->system->alive[] = 777;
            }

            return [''];
        }
        if (str_contains($line, 'ALTER USER')) {
            $this->passwordSet = !$this->passwordFails;

            return [$this->passwordFails ? null : ''];
        }
        if (str_contains($line, 'SELECT 1')) {
            $withPassword = str_contains($line, '-proot');

            return [$this->serverUp && $withPassword === $this->passwordSet ? "1\n" : null];
        }

        return null;
    }

    /** @return list<array{level: string, kind: string, text: string}> */
    private function logs(): array
    {
        return $this->logged;
    }

    private function kinds(): string
    {
        return implode(',', array_column($this->logs(), 'kind'));
    }

    public function testStartsFromScratch(): void
    {
        self::assertFalse($this->mysql->isUp());
        $this->mysql->ensureUp();
        self::assertTrue($this->mysql->isUp());

        self::assertSame([self::ROOT], $this->system->created);
        $ran = implode("\n", $this->system->ran);
        // initialized, then started in the background with start-db.sh's flags, then the password
        self::assertStringContainsString(self::MYSQLD . ' --no-defaults --initialize-insecure --datadir=' . self::DATA, $ran);
        foreach (['--no-defaults', '--datadir=' . self::DATA, '--port=3307', '--bind-address=127.0.0.1', '--socket=' . self::ROOT . '/mysql.sock',
            '--pid-file=' . self::ROOT . '/mysqld.pid', '--mysqlx=OFF', '--skip-log-bin', '--innodb-flush-log-at-trx-commit=2',
            '--innodb-doublewrite=OFF', '--max-connections=500', '--innodb-buffer-pool-size=1024M'] as $flag) {
            self::assertStringContainsString($flag, $ran);
        }
        self::assertStringContainsString("ALTER USER 'root'@'localhost' IDENTIFIED BY 'root'", $ran);
        self::assertTrue($this->passwordSet);
        self::assertFalse($this->mysql->isExternal());
        self::assertSame(777, $this->mysql->ownPid());

        $events = $this->events->pending();
        self::assertCount(1, $events);
        self::assertSame('mysql_started', $events[0]->kind);
        self::assertSame('info', $events[0]->level->value);
        self::assertStringContainsString('MySQL 8.4.4 started on 127.0.0.1:3307', $events[0]->text);
        self::assertStringContainsString('buffer pool 1024 MB', $events[0]->text);
    }

    public function testTheBufferPoolSizeComesFromTheSetting(): void
    {
        $this->manager(2048)->ensureUp();

        self::assertStringContainsString('--innodb-buffer-pool-size=2048M', implode("\n", $this->system->ran));
    }

    public function testTheServerOutlivesTheAgent(): void
    {
        $this->mysql->ensureUp();

        $start = array_values(array_filter($this->system->ran, fn(string $l) => str_contains($l, 'nohup')));
        self::assertCount(1, $start);
        self::assertStringContainsString('</dev/null &', $start[0]);
        self::assertStringContainsString(self::ROOT . '/mysqld.log', $start[0]);
    }

    public function testAnExistingDataDirectoryIsNotInitializedAgain(): void
    {
        $this->system->dirs[] = self::DATA;
        $this->passwordSet = true;

        $this->mysql->ensureUp();

        self::assertStringNotContainsString('--initialize-insecure', implode("\n", $this->system->ran));
        self::assertStringNotContainsString('ALTER USER', implode("\n", $this->system->ran), 'the password is already root');
    }

    public function testAStaleSocketLockIsClearedWhenNoMysqldRunsOnTheDatadir(): void
    {
        $this->system->dirs[] = self::DATA;

        $this->mysql->ensureUp();

        self::assertContains(self::ROOT . '/mysql.sock.lock', $this->system->deleted);
        self::assertContains(self::ROOT . '/mysql.sock', $this->system->deleted);
    }

    public function testASocketLockIsLeftWhenAMysqldRunsOnTheDatadir(): void
    {
        $this->system->dirs[] = self::DATA;
        $this->otherMysqldRuns = true;

        $this->mysql->ensureUp();

        self::assertSame([], $this->system->deleted);
    }

    public function testAFailedInitializationLeavesNothingBehind(): void
    {
        $this->initFails = true;

        try {
            $this->mysql->ensureUp();
            self::fail('Expected a failure');
        } catch (\RuntimeException $e) {
            self::assertSame('mysqld --initialize-insecure failed; see ' . self::ROOT . '/init.log', $e->getMessage());
        }
        self::assertContains('rm -rf -- ' . self::DATA, $this->system->ran);
    }

    public function testAServerThatNeverAnswersIsGivenAMinute(): void
    {
        $this->comesUp = false;

        try {
            $this->mysql->ensureUp();
            self::fail('Expected a failure');
        } catch (\RuntimeException $e) {
            self::assertSame('mysqld did not come up in 60 s; see ' . self::ROOT . '/mysqld.log', $e->getMessage());
        }
        self::assertCount(MysqlManager::START_WAIT_S, $this->runtime->sleeps);
    }

    public function testARootPasswordThatCannotBeSet(): void
    {
        $this->passwordFails = true;

        $this->expectExceptionMessage("Could not set MySQL's root password");
        $this->mysql->ensureUp();
    }

    public function testAServerThatRunsButDoesNotAnswerOnThePort(): void
    {
        $this->probe->answers = [false, false];

        $this->expectExceptionMessage('does not answer as root/root');
        $this->mysql->ensureUp();
    }

    public function testADirectoryThatCannotBeCreated(): void
    {
        $this->system->ensureDirFails = true;

        $this->expectExceptionMessage('Cannot create ' . self::ROOT);
        $this->mysql->ensureUp();
    }

    public function testNoMysqldFound(): void
    {
        $this->system->executables = [];

        $this->expectExceptionMessage('No mysqld found');
        $this->mysql->ensureUp();
    }

    public function testAMysqlThatIsAlreadyUpIsUsedAndLeftAlone(): void
    {
        $this->probe->default = true;

        $this->mysql->ensureUp();

        self::assertTrue($this->mysql->isExternal());
        self::assertSame([], $this->system->ran);
        $events = $this->events->pending();
        self::assertCount(1, $events);
        self::assertSame('mysql_external', $events[0]->kind);
        self::assertStringContainsString('leaving it alone', $events[0]->text);

        $this->expectExceptionMessage('not started by the agent; not touching it');
        $this->mysql->restart();
    }

    public function testOurOwnServerStillUpAfterAnAgentRestartIsNotExternal(): void
    {
        $this->probe->default = true;
        $this->system->files[self::ROOT . '/mysqld.pid'] = "777\n";
        $this->system->alive = [777];

        $this->mysql->ensureUp();

        self::assertFalse($this->mysql->isExternal());
        self::assertSame([], $this->events->pending());
    }

    public function testTheHealthCheckRunsEveryTenSeconds(): void
    {
        $this->probe->default = true;
        $this->mysql->ensureUp();
        $this->probe->pings = 0;

        $this->mysql->tick();
        $this->mysql->tick();
        $this->clock->advance(9);
        $this->mysql->tick();
        self::assertSame(1, $this->probe->pings);

        $this->clock->advance(1);
        $this->mysql->tick();
        self::assertSame(2, $this->probe->pings);
    }

    public function testThreeFailuresInARowRestartIt(): void
    {
        $this->mysql->ensureUp();
        array_splice($this->logged, 0);
        $this->system->ran = [];
        $this->probeDown = true;

        foreach ([1, 2] as $_) {
            $this->mysql->tick();
            $this->clock->advance(10);
        }
        self::assertSame([], $this->logs(), 'two failures are not enough');

        $this->serverUp = false;
        $this->mysql->tick();

        // warned, stopped (the fake's pid never exits: killed), started again
        self::assertSame('mysql_restart,mysql_killed,mysql_stopped,mysql_started', $this->kinds());
        self::assertSame([[777, SIGTERM], [777, SIGKILL]], $this->system->killed);
        self::assertSame('warn', $this->logs()[0]['level']);
        self::assertStringContainsString('nohup', implode("\n", $this->system->ran));
    }

    public function testASuccessfulCheckResetsTheCount(): void
    {
        $this->mysql->ensureUp();
        array_splice($this->logged, 0);
        $this->probe->answers = [false, false, true, false, false];

        for ($i = 0; $i < 5; $i++) {
            $this->mysql->tick();
            $this->clock->advance(10);
        }

        self::assertSame([], $this->logs());
    }

    public function testARestartThatFailsIsRetriedAndReported(): void
    {
        $this->mysql->ensureUp();
        array_splice($this->logged, 0);
        $this->probeDown = true;
        $this->system->executables = []; // the restart can't find mysqld any more

        for ($i = 0; $i < 6; $i++) {
            $this->mysql->tick();
            $this->clock->advance(10);
        }

        $errors = array_values(array_filter($this->logs(), fn(array $r) => $r['kind'] === 'mysql_restart_failed'));
        self::assertCount(2, $errors, 'after 3 failures each time');
        self::assertSame('error', $errors[0]['level']);
    }

    public function testAnExternalMysqlThatDiesIsReplacedByOurOwn(): void
    {
        $this->probe->answers = [true];
        $this->mysql->ensureUp();
        self::assertTrue($this->mysql->isExternal());
        $this->probeDown = true;
        $this->probe->answers = [];

        for ($i = 0; $i < 3; $i++) {
            $this->mysql->tick();
            $this->clock->advance(10);
        }

        self::assertContains('mysql_external_down', array_column($this->logs(), 'kind'));
        self::assertFalse($this->mysql->isExternal());
        self::assertSame(777, $this->mysql->ownPid());
    }

    public function testTheExternalOutageIsSaidOncePerOutage(): void
    {
        $this->probe->answers = [true];
        $this->mysql->ensureUp();
        $this->probeDown = true;
        $this->probe->answers = [];
        $this->comesUp = false;

        // The takeover fails, and the next three failures try again: the warning is not repeated
        for ($i = 0; $i < 6; $i++) {
            $this->mysql->tick();
            $this->clock->advance(10);
        }

        self::assertCount(1, array_filter($this->logs(), fn(array $r) => $r['kind'] === 'mysql_external_down'));
    }

    public function testStopAsksNicelyAndWaits(): void
    {
        $this->mysql->ensureUp();
        $this->runtime->sleeps = [];
        $this->runtime->onSleep = function (): void {
            $this->system->alive = []; // gone after the first second
        };

        self::assertTrue($this->mysql->stop());

        self::assertSame([[777, SIGTERM]], $this->system->killed);
        self::assertSame([1.0], $this->runtime->sleeps);
    }

    public function testAServerThatWillNotStopIsKilledAndItsFilesCleared(): void
    {
        $this->mysql->ensureUp();
        $this->runtime->sleeps = [];

        $this->mysql->stop();

        self::assertSame([[777, SIGTERM], [777, SIGKILL]], $this->system->killed);
        self::assertCount(MysqlManager::STOP_WAIT_S, $this->runtime->sleeps);
        self::assertContains(self::ROOT . '/mysqld.pid', $this->system->deleted);
        self::assertContains(self::ROOT . '/mysql.sock.lock', $this->system->deleted);
        self::assertContains('mysql_killed', array_column($this->logs(), 'kind'));
    }

    public function testStopWithNothingOfOurs(): void
    {
        self::assertFalse($this->mysql->stop());
        self::assertSame([], $this->system->killed);
    }

    public function testRestartStopsThenStarts(): void
    {
        $this->mysql->ensureUp();
        $this->system->alive = [];
        $this->system->ran = [];

        $this->mysql->restart();

        self::assertStringContainsString('nohup', implode("\n", $this->system->ran));
    }

    public function testStatus(): void
    {
        $this->mysql->ensureUp();
        $this->probe->default = true;

        $status = $this->mysql->status();

        self::assertSame([
            'running' => true, 'managed' => true, 'pid' => 777, 'version' => '8.4.4', 'binary' => self::MYSQLD,
            'data' => self::DATA, 'socket' => self::ROOT . '/mysql.sock', 'buffer_pool_mb' => 1024,
        ], $status);
    }

    public function testStatusWithNoMysqlAtAll(): void
    {
        $this->system->executables = [];

        $status = $this->mysql->status();

        self::assertFalse($status['running']);
        self::assertNull($status['binary']);
        self::assertNull($status['version']);
        self::assertNull($this->mysql->version());
    }

    public function testAnotherProgramWithTheOldPidIsNeverSignalled(): void
    {
        // After a WSL restart the pid file is still there, and its pid is soon somebody else's
        $this->system->files[self::ROOT . '/mysqld.pid'] = "777\n";
        $this->system->alive = [777];
        $this->system->commands['ps -o args= -p 777'] = "/usr/lib/systemd/systemd --user\n";
        $this->probe->live = static fn(): bool => true; // a game's own start-db.sh answers

        $this->mysql->ensureUp();

        self::assertTrue($this->mysql->isExternal());
        self::assertFalse($this->mysql->stop());
        self::assertSame([], $this->system->killed);

        $this->system->commands['ps -o args= -p 777'] = self::MYSQLD . ' ' . implode(' ', $this->mysql->flags($this->mysql->paths())) . "\n";
        self::assertSame(777, $this->mysql->ownPid());
    }
}
