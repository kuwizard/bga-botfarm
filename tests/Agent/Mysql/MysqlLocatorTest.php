<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Mysql;

use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Mysql\MysqlBinary;
use Botfarm\Agent\Mysql\MysqliProbe;
use Botfarm\Agent\Mysql\MysqlLocator;
use Botfarm\Agent\Mysql\MysqlPaths;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class MysqlLocatorTest extends TestCase
{
    private FakeSystem $system;
    private MysqlPaths $paths;

    protected function setUp(): void
    {
        $this->system = FakeSystem::linux();
        $this->paths = MysqlPaths::choose(new AgentHome('/home/p/.botfarm/agent'), $this->system);
    }

    private function find(): MysqlBinary
    {
        return (new MysqlLocator($this->system))->find($this->paths);
    }

    public function testTheInstallersMysqlComesFirst(): void
    {
        $this->system->executables = ['/opt/homebrew/opt/mysql@8.4/bin/mysqld', '/home/p/.botfarm/mysql/bin/mysqld', '/home/p/.botfarm/mysql/bin/mysql'];

        $binary = $this->find();

        self::assertSame('/home/p/.botfarm/mysql/bin/mysqld', $binary->mysqld);
        self::assertSame('/home/p/.botfarm/mysql/bin/mysql', $binary->client);
    }

    /** @return iterable<string, array{string}> */
    public static function places(): iterable
    {
        yield 'Homebrew, Apple silicon' => ['/opt/homebrew/opt/mysql@8.4/bin/mysqld'];
        yield 'Homebrew, Intel' => ['/usr/local/opt/mysql@8.4/bin/mysqld'];
        yield "Robinson's Percona" => ['/home/p/.rc-test-mysql/percona/bin/mysqld'];
        yield "Nemesis's tarball" => ['/home/p/mysql-8.4/bin/mysqld'];
    }

    #[DataProvider('places')]
    public function testEveryPlaceTheGamesScriptsLookedIn(string $path): void
    {
        $this->system->executables = [$path];

        self::assertSame($path, $this->find()->mysqld);
    }

    public function testBotfarmMysqldWinsAndMustWork(): void
    {
        $this->system->executables = ['/opt/homebrew/opt/mysql@8.4/bin/mysqld', '/x/mysqld'];
        $this->system->env['BOTFARM_MYSQLD'] = '/x/mysqld';
        self::assertSame('/x/mysqld', $this->find()->mysqld);

        $this->system->env['BOTFARM_MYSQLD'] = '/typo/mysqld';
        $this->expectExceptionMessage('BOTFARM_MYSQLD names /typo/mysqld, which is not an executable file');
        $this->find();
    }

    public function testThePathIsTheLastResort(): void
    {
        $this->system->commands['sh -c command -v mysqld'] = "/usr/sbin/mysqld\n";

        $binary = $this->find();

        self::assertSame('/usr/sbin/mysqld', $binary->mysqld);
        self::assertSame('mysql', $binary->client, 'no mysql beside it: the one on the PATH');
    }

    public function testNoneAtAll(): void
    {
        $this->expectExceptionMessage('No mysqld found');
        $this->find();
    }

    public function testLibrariesUnpackedBesideTheServerGoToTheLibraryPath(): void
    {
        $this->system->executables = ['/home/p/.rc-test-mysql/percona/bin/mysqld'];
        $this->system->dirs = ['/home/p/.rc-test-mysql/lib'];

        $binary = $this->find();

        self::assertSame(['/home/p/.rc-test-mysql/lib'], $binary->libDirs);
        self::assertSame(['env', 'LD_LIBRARY_PATH=/home/p/.rc-test-mysql/lib', 'mysqld', '--version'], $binary->wrap(['mysqld', '--version']));
        self::assertSame(['mysqld'], (new MysqlBinary('/m', '/c'))->wrap(['mysqld']));
    }

    public function testVersions(): void
    {
        self::assertSame('8.4.4', MysqlBinary::parseVersion('/opt/homebrew/opt/mysql@8.4/bin/mysqld  Ver 8.4.4 for macos14 on arm64 (Homebrew)'));
        self::assertSame('8.4.4-4', MysqlBinary::parseVersion('mysqld  Ver 8.4.4-4 for Linux on x86_64 (Percona Server (GPL))'));
        self::assertNull(MysqlBinary::parseVersion('garbage'));
    }

    public function testDataDirectory(): void
    {
        $home = new AgentHome('/home/p/.botfarm/agent');

        // Linux with /dev/shm: in RAM
        $this->system->dirs = ['/dev/shm'];
        $paths = MysqlPaths::choose($home, $this->system);
        self::assertSame('/dev/shm/botfarm-mysql', $paths->data);
        self::assertSame('/home/p/.botfarm/agent/mysql/mysql.sock', $paths->socket());
        self::assertSame('/home/p/.botfarm/agent/mysql/mysqld.pid', $paths->pidFile());
        self::assertSame('/home/p/.botfarm/agent/mysql/mysqld.log', $paths->log());
        self::assertSame('/home/p/.botfarm/agent/mysql/init.log', $paths->initLog());
        self::assertSame($home->mysqlPidFile(), $paths->pidFile(), 'the metrics read the same pid file');

        // Linux without it, and the Mac: under the agent's home
        $this->system->dirs = [];
        self::assertSame('/home/p/.botfarm/agent/mysql/data', MysqlPaths::choose($home, $this->system)->data);
        $mac = FakeSystem::mac();
        $mac->dirs = ['/dev/shm'];
        self::assertSame('/home/p/.botfarm/agent/mysql/data', MysqlPaths::choose($home, $mac)->data);

        // The override wins everywhere
        $this->system->env['BOTFARM_MYSQL_DATA'] = '/mnt/fast/mysql/';
        self::assertSame('/mnt/fast/mysql', MysqlPaths::choose($home, $this->system)->data);
    }

    public function testTheProbeSaysNoToAClosedPort(): void
    {
        self::assertFalse((new MysqliProbe('127.0.0.1', 1, 1))->ping());
    }

    public function testALibraryPathThatIsSetAlreadyIsKept(): void
    {
        $this->system->executables = ['/home/p/mysql-8.4/bin/mysqld'];
        $this->system->dirs = ['/home/p/.rc-test-mysql/lib'];
        $this->system->env['LD_LIBRARY_PATH'] = '/opt/a:/opt/b';

        self::assertSame('LD_LIBRARY_PATH=/home/p/.rc-test-mysql/lib:/opt/a:/opt/b', $this->find()->wrap(['mysqld'])[1]);
        $this->system->dirs = [];
        self::assertSame(['mysqld'], $this->find()->wrap(['mysqld']), 'inherited as it is');
    }
}
