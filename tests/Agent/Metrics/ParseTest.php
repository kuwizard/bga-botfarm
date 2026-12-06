<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Metrics;

use Botfarm\Agent\Metrics\Parse;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ParseTest extends TestCase
{
    public function testMeminfo(): void
    {
        self::assertSame(
            ['total' => 7870, 'avail' => 5196, 'swapTotal' => 2048, 'swapUsed' => 512],
            Parse::meminfo(FakeSystem::fixture('linux/meminfo.txt')),
        );
    }

    public function testMeminfoWithoutAvailableIsRejected(): void
    {
        $old = (string) preg_replace('/^MemAvailable.*\n/m', '', FakeSystem::fixture('linux/meminfo.txt'));
        self::assertNull(Parse::meminfo($old));
        self::assertNull(Parse::meminfo(''));
    }

    public function testCpuStat(): void
    {
        // total = 2255+34+2290+22625563+6290+127+456; idle = 22625563+6290
        self::assertSame(['busy' => 5162, 'total' => 22637015], Parse::cpuStat(FakeSystem::fixture('linux/stat.txt')));
        self::assertNull(Parse::cpuStat('cpu0 1 2 3'));
        self::assertNull(Parse::cpuStat(''));
    }

    public function testLoadavg(): void
    {
        self::assertSame(1.52, Parse::loadavg(FakeSystem::fixture('linux/loadavg.txt')));
        self::assertNull(Parse::loadavg('garbage'));
        self::assertSame(2.54, Parse::sysctlLoadavg(FakeSystem::fixture('mac/loadavg.txt')));
        self::assertNull(Parse::sysctlLoadavg('2.54'));
    }

    public function testVmStat(): void
    {
        // (free 4623 + inactive 390177 + speculative 889 + purgeable 16605) pages of 16 KiB
        $expected = intdiv((4623 + 390177 + 889 + 16605) * 16384, 1048576);
        self::assertSame($expected, Parse::vmStatAvailMb(self::vmStat()));
        self::assertNull(Parse::vmStatAvailMb('Pages free: 4.'));
        self::assertNull(Parse::vmStatAvailMb("Mach Virtual Memory Statistics: (page size of 4096 bytes)\nPages free: 4.\n"));
    }

    private static function vmStat(): string
    {
        // The Mac of the fixture changes every second: the numbers above are pinned in a fixed text
        return <<<'TXT'
            Mach Virtual Memory Statistics: (page size of 16384 bytes)
            Pages free:                                     4623.
            Pages active:                                 391585.
            Pages inactive:                               390177.
            Pages speculative:                               889.
            Pages purgeable:                               16605.
            TXT;
    }

    public function testRealVmStatFixtureParses(): void
    {
        self::assertGreaterThan(0, Parse::vmStatAvailMb(FakeSystem::fixture('mac/vm_stat.txt')));
    }

    public function testSwapUsage(): void
    {
        self::assertSame(['total' => 3072, 'used' => 2038], Parse::swapUsage('total = 3072.00M  used = 2038.25M  free = 1033.75M  (encrypted)'));
        self::assertNull(Parse::swapUsage('vm.swapusage: nope'));
        self::assertNotNull(Parse::swapUsage(FakeSystem::fixture('mac/swapusage.txt')));
    }

    public function testIntegerAndRss(): void
    {
        self::assertSame(25769803776, Parse::integer("25769803776\n"));
        self::assertNull(Parse::integer('12 GB'));
        self::assertSame(183, Parse::statusRssMb(FakeSystem::fixture('linux/status.txt')));
        self::assertNull(Parse::statusRssMb('Name: php'));
        self::assertSame(3, Parse::psRssMb("   3184\n"));
        self::assertNull(Parse::psRssMb(''));
    }

    public function testPsCpu(): void
    {
        self::assertSame(15.0, Parse::psCpuPct("100.0\n  50.0\n\n", 10));
        self::assertSame(100.0, Parse::psCpuPct("900.0\n900.0\n", 4)); // capped
        self::assertNull(Parse::psCpuPct('', 4));
        self::assertNull(Parse::psCpuPct("1.0\n%CPU\n", 4));
        self::assertNotNull(Parse::psCpuPct(FakeSystem::fixture('mac/ps_cpu.txt'), 10));
    }

    #[DataProvider('dfCases')]
    public function testDf(string $text, ?int $expected): void
    {
        self::assertSame($expected, Parse::dfFreeMb($text));
    }

    /** @return iterable<string, array{string, ?int}> */
    public static function dfCases(): iterable
    {
        yield 'linux' => [FakeSystem::fixture('linux/df.txt'), intdiv(790135784, 1024)];
        yield 'mac' => [FakeSystem::fixture('mac/df.txt'), intdiv(88510976, 1024)];
        yield 'a name with spaces' => ["Filesystem 1024-blocks Used Available Capacity Mounted on\nC:\\ Windows 1000 500 2048000 20% /mnt/c\n", 2000];
        yield 'only the header' => ["Filesystem 1024-blocks Used Available Capacity Mounted on\n", null];
        yield 'garbage' => ["a\nb\n", null];
    }

    public function testWindowsHost(): void
    {
        $host = Parse::windowsHost("\xEF\xBB\xBF" . FakeSystem::fixture('linux/powershell.json'));
        self::assertSame(5120, $host?->memAvailMb);
        self::assertSame(16272, $host->memTotalMb);
        self::assertNull(Parse::windowsHost('not json'));
        self::assertNull(Parse::windowsHost('{"FreePhysicalMemory": "5"}'));
    }
}
