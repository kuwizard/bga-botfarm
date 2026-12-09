<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Guard;

use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Guard\MemoryGuard;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\Metrics;
use PHPUnit\Framework\TestCase;

/** §7.2 E5's state machine, against scripted memory and swap sequences. */
final class MemoryGuardTest extends TestCase
{
    private FrozenClock $clock;
    private MemoryGuard $guard;
    /** @var list<array{kind: string, text: string}> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-06T10:00:00Z');
        $host = new HostInfo('attic', 'linux', 'x86_64', true, 8, 8, 7900, '8.4.0', [], '8.4.4');
        $log = new Log(null, $this->clock);
        $log->onRecord(function (array $r): void {
            $this->logged[] = ['kind' => $r['kind'], 'text' => $r['text']];
        });
        $this->guard = new MemoryGuard($host, $this->clock, $log);
    }

    private static function settings(?int $max = null, int $floor = 12, int $budget = 300): ClientSettings
    {
        return new ClientSettings($max, ['*'], false, $floor, 60, null, $budget);
    }

    private static function metrics(int $total, int $avail, int $swap = 0): Metrics
    {
        return new Metrics(10.0, 1.0, $total, $avail, 1000, $swap, 10000, 0, null, 0);
    }

    private function sample(int $total, int $avail, int $swap = 0, ?ClientSettings $settings = null): void
    {
        $this->guard->sample(self::metrics($total, $avail, $swap), $settings ?? self::settings());
    }

    public function testAutomaticSizingUsesThreadsMemoryMysqlAndTheProjectBudget(): void
    {
        // The plan's laptop: 7.9 GB, 1 GB MySQL, 1 GB reserve, 300 MB workers → 19, capped at 16.
        self::assertSame(16, MemoryGuard::autoTarget(8, 7900, 300));
        self::assertSame(9, MemoryGuard::autoTarget(8, 7900, 600));
        self::assertSame(0, MemoryGuard::autoTarget(8, 1024, 300));
        self::assertSame(3, $this->guard->target(self::settings(max: 3)));

        $this->expectException(\InvalidArgumentException::class);
        MemoryGuard::autoTarget(8, 7900, 0);
    }

    public function testPressureStopsLeasingThenLowersOneWorkerEveryThirtySeconds(): void
    {
        $this->sample(10000, 1100); // 11%, below the 12% floor but above the 6% kill floor
        self::assertFalse($this->guard->allowsLeasing());
        self::assertTrue($this->guard->mayStart(), 'held work may finish under pressure');
        self::assertFalse($this->guard->killRequested());
        self::assertSame(16, $this->guard->target(self::settings()));

        $this->clock->advance(29);
        $this->sample(10000, 1100);
        self::assertSame(16, $this->guard->target(self::settings()));
        $this->clock->advance(1);
        $this->sample(10000, 1100);
        self::assertSame(15, $this->guard->target(self::settings()));

        $this->clock->advance(30);
        $this->sample(10000, 1100);
        self::assertSame(14, $this->guard->target(self::settings()));
        self::assertSame(['memory_pressure', 'memory_pressure', 'memory_pressure'], array_column($this->logged, 'kind'));
        self::assertStringContainsString('11.0% is below the 12% floor', $this->logged[0]['text']);
    }

    public function testRecoveryNeedsTwoWholeMinutesAboveFloorPlusEight(): void
    {
        $this->sample(10000, 1000);
        $this->clock->advance(30);
        $this->sample(10000, 1000);
        self::assertSame(15, $this->guard->target(self::settings()));

        $this->clock->advance(1);
        $this->sample(10000, 2100); // exactly floor + 8 is not recovery
        self::assertSame(15, $this->guard->target(self::settings()));
        $this->sample(10000, 2101);
        $this->clock->advance(119);
        $this->sample(10000, 3000);
        self::assertSame(15, $this->guard->target(self::settings()));
        $this->clock->advance(1);
        $this->sample(10000, 3000);
        self::assertSame(16, $this->guard->target(self::settings()), 'raised once, and capped at the configured target');
        self::assertContains('memory_pressure_over', array_column($this->logged, 'kind'));
        self::assertContains('memory_recovered', array_column($this->logged, 'kind'));
    }

    public function testSwapGrowthOver256MbInFiveMinutesIsPressure(): void
    {
        $this->sample(10000, 5000, 0);
        $this->clock->advance(100);
        $this->sample(10000, 5000, 100);
        self::assertTrue($this->guard->allowsLeasing());
        $this->clock->advance(100);
        $this->sample(10000, 5000, 256);
        self::assertTrue($this->guard->allowsLeasing(), 'exactly 256 MB is not over the threshold');
        $this->clock->advance(100);
        $this->sample(10000, 5000, 300);
        self::assertFalse($this->guard->allowsLeasing());
        self::assertStringContainsString('swap grew by 300 MB in 5 min', $this->logged[0]['text']);

        $this->clock->advance(101);
        $this->sample(10000, 5000, 401); // the 0 and 100 MB samples have left the window
        self::assertTrue($this->guard->allowsLeasing());
    }

    public function testCriticalMemoryRequestsKillsAndThreeInTenMinutesPauseTheAgent(): void
    {
        $this->sample(10000, 600); // exactly 6%: no kill
        self::assertFalse($this->guard->killRequested());
        $this->sample(10000, 599);
        self::assertTrue($this->guard->killRequested());
        $this->guard->memoryKilled(101, [1, 2]);
        self::assertTrue($this->guard->mayStart());

        $this->clock->advance(10);
        $this->sample(10000, 500);
        $this->guard->memoryKilled(102, [3]);
        $this->clock->advance(10);
        $this->sample(10000, 500);
        $this->guard->memoryKilled(103, []);
        self::assertTrue($this->guard->paused());
        self::assertFalse($this->guard->mayStart());
        self::assertFalse($this->guard->killRequested());
        self::assertSame(['memory_kill', 'memory_kill', 'memory_kill', 'memory_paused'], array_column(array_slice($this->logged, -4), 'kind'));
        self::assertStringContainsString('pid 101', $this->logged[1]['text']);
        self::assertStringContainsString('jobs [1, 2]', $this->logged[1]['text']);
    }

    public function testOldKillsFallOutOfTheTenMinuteWindow(): void
    {
        $this->guard->memoryKilled(1, []);
        $this->clock->advance(601);
        $this->guard->memoryKilled(2, []);
        $this->clock->advance(1);
        $this->guard->memoryKilled(3, []);

        self::assertFalse($this->guard->paused());
        self::assertStringContainsString('Memory available unknown', $this->logged[0]['text']);
    }

    public function testUnknownMemoryCannotCausePressureOrAKill(): void
    {
        $this->sample(0, 0, 9999);

        self::assertTrue($this->guard->allowsLeasing());
        self::assertFalse($this->guard->killRequested());
        self::assertSame([], $this->logged);
    }

    public function testAnExplicitTargetAlsoShrinksAndANewLowerTargetWinsImmediately(): void
    {
        $this->sample(10000, 5000, 0, self::settings(max: 4));
        self::assertSame(4, $this->guard->target(self::settings(max: 4)));
        self::assertSame(2, $this->guard->target(self::settings(max: 2)), 'a lower server setting is immediate');
        self::sample(10000, 1000, 0, self::settings(max: 4));
        $this->clock->advance(30);
        $this->sample(10000, 1000, 0, self::settings(max: 4));
        self::assertSame(3, $this->guard->target(self::settings(max: 4)));
    }
}
