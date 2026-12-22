<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common;

use Botfarm\Common\FrozenClock;
use Botfarm\Common\SystemClock;
use Botfarm\Common\Time;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TimeTest extends TestCase
{
    public function testFormatConvertsToUtc(): void
    {
        $time = new \DateTimeImmutable('2026-12-05 13:01:10.123456', new \DateTimeZone('Europe/Berlin'));
        self::assertSame('2026-12-05T12:01:10Z', Time::format($time));
    }

    public function testParseRoundTrip(): void
    {
        $time = Time::parse('2026-12-05T12:01:10Z');
        self::assertSame('UTC', $time->getTimezone()->getName());
        self::assertSame('2026-12-05T12:01:10Z', Time::format($time));
    }

    /** @return iterable<string, array{string}> */
    public static function badTimes(): iterable
    {
        yield 'no Z' => ['2026-12-05T12:01:10'];
        yield 'offset' => ['2026-12-05T12:01:10+00:00'];
        yield 'fraction' => ['2026-12-05T12:01:10.5Z'];
        yield 'space' => ['2026-12-05 12:01:10Z'];
        yield 'overflowing day' => ['2026-02-30T00:00:00Z'];
        yield 'empty' => [''];
    }

    #[DataProvider('badTimes')]
    public function testParseRefuses(string $time): void
    {
        self::assertFalse(Time::isValid($time));
        $this->expectException(\InvalidArgumentException::class);
        Time::parse($time);
    }

    public function testDuration(): void
    {
        self::assertSame(['0 s', '59 s', '1 min', '59 min', '1 h 0 min', '26 h 5 min'], array_map(Time::duration(...), [0, 59, 60, 3599, 3600, 93900]));
    }

    public function testFrozenClockStandsStillUntilMoved(): void
    {
        $clock = new FrozenClock('2026-12-05T12:00:00Z');
        self::assertSame('2026-12-05T12:00:00Z', Time::format($clock->now()));
        $clock->advance(125);
        self::assertSame('2026-12-05T12:02:05Z', Time::format($clock->now()));
        $clock->advance(-5);
        self::assertSame('2026-12-05T12:02:00Z', Time::format($clock->now()));
        $clock->set('2027-01-01T00:00:00Z');
        self::assertSame('2027-01-01T00:00:00Z', Time::format($clock->now()));
    }

    public function testSystemClockIsUtcNow(): void
    {
        $before = time();
        $now = (new SystemClock())->now();
        self::assertSame('UTC', $now->getTimezone()->getName());
        self::assertGreaterThanOrEqual($before, $now->getTimestamp());
        self::assertLessThanOrEqual(time(), $now->getTimestamp());
    }
}
