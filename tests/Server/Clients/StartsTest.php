<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Clients;

use Botfarm\Common\Time;
use Botfarm\Server\Clients\Starts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StartsTest extends TestCase
{
    /** @return iterable<string, array{string, string, string, string, ?string}> spec, zone, now, next, last */
    public static function times(): iterable
    {
        yield 'today' => ['08:00, 22:00', 'UTC', '2026-12-05T12:00:00Z', '2026-12-05T22:00:00Z', '2026-12-05T08:00:00Z'];
        yield 'tomorrow, in any order' => ['22:00,8:00', 'UTC', '2026-12-05T22:00:00Z', '2026-12-06T08:00:00Z', '2026-12-05T22:00:00Z'];
        yield 'yesterday was the last' => ['22:00', 'UTC', '2026-12-05T12:00:00Z', '2026-12-05T22:00:00Z', '2026-12-04T22:00:00Z'];
        yield 'another zone, where it is the next day already' => ['08:00', 'Asia/Tokyo', '2026-12-05T20:00:00Z', '2026-12-05T23:00:00Z', '2026-12-04T23:00:00Z'];
        yield 'the clocks change in the night' => ['08:00', 'Europe/London', '2027-03-27T20:00:00Z', '2027-03-28T07:00:00Z', '2027-03-27T08:00:00Z'];
        yield 'every few hours' => ['every 6 h', 'Europe/London', '2026-12-05T12:34:56Z', '2026-12-05T18:34:56Z', null];
    }

    #[DataProvider('times')]
    public function testNextAndLast(string $spec, string $zone, string $now, string $next, ?string $last): void
    {
        $starts = Starts::parse($spec, $zone);
        $was = $starts->last(Time::parse($now));
        self::assertSame([$next, $last], [Time::format($starts->next(Time::parse($now))), $was === null ? null : Time::format($was)]);
    }

    public function testNonsense(): void
    {
        $refused = 0;
        foreach (['', '24:00', '8', '08:00,', '08:60', 'every 0 h', 'every 169 h', 'every h', "08:00\n"] as $bad) {
            try {
                Starts::parse($bad, 'UTC');
            } catch (\Botfarm\Common\Protocol\ProtocolException) {
                $refused++;
            }
        }
        self::assertSame(8, $refused, 'all but the last, which is only untidy');
    }
}
