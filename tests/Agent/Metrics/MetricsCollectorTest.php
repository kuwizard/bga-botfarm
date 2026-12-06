<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Metrics;

use Botfarm\Agent\Metrics\HostSampler;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Common\FrozenClock;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

final class MetricsCollectorTest extends TestCase
{
    /** @param list<int> $workers */
    private function collector(FakeSystem $system, array $workers = [], ?int $mysql = null, ?HostSampler $host = null): MetricsCollector
    {
        return new MetricsCollector($system, '/nonexistent/botfarm/workspaces', fn() => $workers, fn() => $mysql, $host);
    }

    public function testLinux(): void
    {
        $system = FakeSystem::linux();
        $system->files['/proc/4172/status'] = FakeSystem::fixture('linux/status.txt');
        $system->files['/proc/4173/status'] = "VmRSS:\t   1048576 kB\n";
        $system->files['/proc/900/status'] = "VmRSS:\t   1638400 kB\n";
        $collector = $this->collector($system, [4172, 4173, 4174], 900);
        $m = $collector->collect();

        self::assertNull($m->cpuPct);
        self::assertSame(1.52, $m->load1);
        self::assertSame([7870, 5196, 2048, 512], [$m->memTotalMb, $m->memAvailMb, $m->swapTotalMb, $m->swapUsedMb]);
        self::assertSame(intdiv(790135784, 1024), $m->diskFreeMb);
        self::assertSame(183 + 1024, $m->phpRssMb); // the worker whose /proc entry is gone adds nothing
        self::assertSame(1600, $m->mysqlRssMb);
        self::assertSame(3, $m->workers);
        self::assertNull($m->host);
        self::assertSame([], $collector->unreadable());
        self::assertContains('df -Pk /', $system->ran);
    }

    public function testCpuNeedsTwoSamples(): void
    {
        $system = FakeSystem::linux();
        $collector = $this->collector($system);
        self::assertNull($collector->collect()->cpuPct);

        // 1000 jiffies later, 250 of them busy
        $system->files['/proc/stat'] = "cpu  2455 34 2340 22626313 6290 127 456 0 0 0\n";
        self::assertSame(25.0, $collector->collect()->cpuPct);

        // The same text again: no time passed, so no percentage
        self::assertNull($collector->collect()->cpuPct);
    }

    public function testMac(): void
    {
        $system = FakeSystem::mac();
        $system->commands['ps -o rss= -p 77'] = "  204800\n";
        $system->commands['ps -o rss= -p 88'] = "  1048576\n";
        $m = $this->collector($system, [77], 88)->collect();

        self::assertNotNull($m->cpuPct);
        self::assertSame(2.54, $m->load1);
        self::assertSame(24576, $m->memTotalMb);
        self::assertGreaterThan(0, $m->memAvailMb);
        self::assertSame([3072, 2038], [$m->swapTotalMb, $m->swapUsedMb]);
        self::assertSame(86436, $m->diskFreeMb);
        self::assertSame([200, 1024, 1], [$m->phpRssMb, $m->mysqlRssMb, $m->workers]);
    }

    public function testWhatCannotBeReadIsZeroAndNamed(): void
    {
        $system = new FakeSystem();
        $collector = $this->collector($system, [], 5);
        $m = $collector->collect();

        self::assertSame([0, 0, 0, 0, 0], [$m->memTotalMb, $m->memAvailMb, $m->swapTotalMb, $m->diskFreeMb, $m->phpRssMb]);
        self::assertNull($m->cpuPct);
        self::assertNull($m->mysqlRssMb); // MySQL runs, but its RSS can't be read: unknown, not 0
        self::assertSame(['memory', 'cpu', 'load1', 'disk'], $collector->unreadable());
        // Named again on the next sample, not accumulated
        $collector->collect();
        self::assertCount(4, $collector->unreadable());

        $mac = FakeSystem::mac();
        $mac->commands = [];
        $c = $this->collector($mac);
        $c->collect();
        self::assertSame(['memory', 'cpu', 'load1', 'disk'], $c->unreadable());
    }

    public function testHostMetricsFromTheSampler(): void
    {
        $system = FakeSystem::linux();
        $clock = new FrozenClock();
        $system->commands = ['df -Pk /' => FakeSystem::fixture('linux/df.txt')]
            + [implode(' ', ['powershell.exe', '-NoProfile', '-Command', '(Get-CimInstance Win32_OperatingSystem) | Select FreePhysicalMemory,TotalVisibleMemorySize | ConvertTo-Json'])
                => FakeSystem::fixture('linux/powershell.json')];
        $sampler = new HostSampler($system, $clock);
        $collector = $this->collector($system, host: $sampler);

        $before = $collector->collect()->host;
        self::assertNull($before); // started, not finished
        $system->captures[0]->done = true;
        $host = $collector->collect()->host;
        self::assertNotNull($host);
        self::assertSame(5120, $host->memAvailMb);
        $again = $collector->collect()->host;
        self::assertSame(5120, $again->memAvailMb ?? null);
    }
}
