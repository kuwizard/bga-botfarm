<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Metrics;

use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

/** The parsers on text captured from a real, non-WSL Linux machine (fixtures/linux-native). */
final class NativeLinuxTest extends TestCase
{
    private function system(): FakeSystem
    {
        $s = new FakeSystem();
        $s->files = [
            '/proc/meminfo' => FakeSystem::fixture('linux-native/meminfo.txt'),
            '/proc/stat' => FakeSystem::fixture('linux-native/stat.txt'),
            '/proc/loadavg' => FakeSystem::fixture('linux-native/loadavg.txt'),
            '/proc/cpuinfo' => FakeSystem::fixture('linux-native/cpuinfo.txt'),
            '/proc/version' => FakeSystem::fixture('linux-native/version.txt'),
            '/proc/77/status' => FakeSystem::fixture('linux-native/status.txt'),
        ];
        $s->commands = ['df -Pk /' => FakeSystem::fixture('linux-native/df.txt')];

        return $s;
    }

    public function testMetrics(): void
    {
        $m = (new MetricsCollector($this->system(), '/nonexistent/x', fn() => [77], fn() => null))->collect();

        self::assertSame([7120, 3975, 4095, 0], [$m->memTotalMb, $m->memAvailMb, $m->swapTotalMb, $m->swapUsedMb]);
        self::assertSame(4.91, $m->load1);
        self::assertSame(95413, $m->diskFreeMb);
        self::assertSame(7, $m->phpRssMb);
    }

    public function testNotWslAndCpus(): void
    {
        $info = HostInfo::gather($this->system());

        self::assertFalse($info->wsl);
        self::assertSame([1, 2, 7120], [$info->cpus, $info->threads, $info->memTotalMb]);
    }

    public function testCpuSample(): void
    {
        $system = $this->system();
        $collector = new MetricsCollector($system, '/nonexistent/x', fn() => [], fn() => null);
        $collector->collect();
        // 1000 jiffies later: 600 busy, 400 idle
        $system->files['/proc/stat'] = "cpu  60623099 1088 2015188 1371038 140751 0 617404 0 0 0\n";

        self::assertSame(60.0, $collector->collect()->cpuPct);
    }
}
