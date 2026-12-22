<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Config;

use Botfarm\Agent\Config\AgentConfig;
use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

final class ConfigTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-cfg-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        foreach ((array) glob("{$this->dir}/*") as $file) {
            @unlink((string) $file);
        }
        @rmdir($this->dir);
    }

    public function testHomeFromTheEnvironment(): void
    {
        $home = AgentHome::fromEnv(fn(string $n) => ['HOME' => '/home/p/', 'BOTFARM_AGENT_HOME' => null][$n] ?? null);
        self::assertSame('/home/p/.botfarm/agent', $home->dir);
        self::assertSame('/home/p/.botfarm/agent/agent.json', $home->configFile());
        self::assertSame('/home/p/.botfarm/agent/status.json', $home->statusFile());
        self::assertSame('/home/p/.botfarm/agent/logs/agent.log', $home->logFile());
        self::assertSame('/home/p/.botfarm/agent/workspaces', $home->workspaces());
        self::assertSame('/home/p/.botfarm/agent/mysql/mysqld.pid', $home->mysqlPidFile());

        $moved = AgentHome::fromEnv(fn(string $n) => ['BOTFARM_AGENT_HOME' => '/srv/agent/', 'HOME' => '/home/p'][$n] ?? null);
        self::assertSame('/srv/agent', $moved->dir);
    }

    public function testNoHomeAtAll(): void
    {
        $this->expectExceptionMessage('Neither BOTFARM_AGENT_HOME nor HOME');
        AgentHome::fromEnv(fn() => '');
    }

    public function testConfigRoundTripAndMode(): void
    {
        $home = new AgentHome("{$this->dir}/agent");
        self::assertNull(AgentConfig::load($home));

        (new AgentConfig('http://mac:8787', 3, 'secret', 'attic'))->save($home);

        $loaded = AgentConfig::load($home);
        self::assertEquals(new AgentConfig('http://mac:8787', 3, 'secret', 'attic'), $loaded);
        self::assertSame('0600', substr(sprintf('%o', fileperms($home->configFile())), -4));
        self::assertFileDoesNotExist($home->configFile() . '.tmp');

        unlink($home->configFile());
        rmdir($home->dir);
    }

    public function testDamagedConfig(): void
    {
        $home = new AgentHome($this->dir);
        mkdir($this->dir);
        file_put_contents($home->configFile(), '{"server": "x"}');

        $this->expectExceptionMessage('is damaged');
        AgentConfig::load($home);
    }

    public function testNormalizeServer(): void
    {
        self::assertSame('http://mac.tail.ts.net:8787', AgentConfig::normalizeServer(" http://mac.tail.ts.net:8787/\n"));
        foreach (['mac:8787', 'ftp://mac', 'http://mac/api', ''] as $bad) {
            try {
                AgentConfig::normalizeServer($bad);
                self::fail("Accepted '{$bad}'");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('Server must look like', $e->getMessage());
            }
        }
    }

    public function testStatusFile(): void
    {
        $file = new StatusFile("{$this->dir}/sub/status.json");
        self::assertNull($file->read());

        $status = ['pid' => 1, 'version' => '0.1.0', 'started_at' => 'x', 'state' => 'idle', 'last_heartbeat_at' => null, 'last_ok_at' => null, 'last_error' => null, 'settings' => null, 'metrics' => null, 'unreadable' => []];
        $file->write($status);
        self::assertSame($status, $file->read());

        file_put_contents("{$this->dir}/sub/status.json", '{broken');
        self::assertNull($file->read());

        unlink("{$this->dir}/sub/status.json");
        rmdir("{$this->dir}/sub");
    }

    public function testHostInfoOnTheLaptop(): void
    {
        $system = FakeSystem::linux();
        $info = HostInfo::gather($system);

        self::assertSame(['attic', 'linux', 'x86_64', true], [$info->hostname, $info->os, $info->arch, $info->wsl]);
        self::assertSame([2, 4, 7870], [$info->cpus, $info->threads, $info->memTotalMb]);
        self::assertSame(PHP_VERSION, $info->phpVersion);
        self::assertContains('curl', $info->phpExtensions);
        self::assertNull($info->mysqlVersion);
    }

    public function testHostInfoWithoutCoreIdsOrWsl(): void
    {
        $system = FakeSystem::linux();
        $system->files['/proc/cpuinfo'] = "processor : 0\nprocessor : 1\n\nprocessor : 2\n";
        $system->files['/proc/version'] = 'Linux version 6.1.0-debian';

        $info = HostInfo::gather($system);
        self::assertSame([3, 3, false], [$info->cpus, $info->threads, $info->wsl]);

        $system->files = [];
        self::assertSame([1, 1, 0], [HostInfo::gather($system)->cpus, HostInfo::gather($system)->threads, HostInfo::gather($system)->memTotalMb]);
    }

    public function testWslIsRecognisedByTheEnvironmentToo(): void
    {
        $system = FakeSystem::linux();
        $system->files['/proc/version'] = 'Linux';
        self::assertFalse(HostInfo::isWsl($system));
        $system->env['WSL_DISTRO_NAME'] = 'Ubuntu';
        self::assertTrue(HostInfo::isWsl($system));
    }

    public function testHostInfoOnTheMac(): void
    {
        $info = HostInfo::gather(FakeSystem::mac());

        self::assertSame(['mac', 'darwin', 'arm64', false], [$info->hostname, $info->os, $info->arch, $info->wsl]);
        self::assertNull($info->user);
        $mac = FakeSystem::mac();
        self::assertArrayNotHasKey('user', $info->toClientInfo()->toArray());
        $mac->env['LOGNAME'] = 'logname';
        self::assertSame('logname', HostInfo::gather($mac)->user);
        $mac->env['USER'] = 'pavel';
        self::assertSame('pavel', HostInfo::gather($mac)->toClientInfo()->user);
        self::assertSame([10, 10, 24576], [$info->cpus, $info->threads, $info->memTotalMb]);

        $broken = FakeSystem::mac();
        $broken->commands = [];
        self::assertSame([1, 1, 0], [HostInfo::gather($broken)->cpus, HostInfo::gather($broken)->threads, HostInfo::gather($broken)->memTotalMb]);
    }
}
