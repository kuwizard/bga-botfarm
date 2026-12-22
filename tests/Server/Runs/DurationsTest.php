<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Runs;

use Botfarm\Server\Runs\Durations;
use PHPUnit\Framework\TestCase;

final class DurationsTest extends TestCase
{
    public function testNoGames(): void
    {
        self::assertNull(Durations::histogram([]));
    }

    public function testABarHasItsLowerEdgeAndNotItsUpperOne(): void
    {
        self::assertSame(
            ['width_s' => 1, 'bars' => [1, 2, 0, 1], 'open' => false, 'median_ms' => 1000, 'max_ms' => 3000],
            Durations::histogram([3000, 999, 1000, 1999]),
        );
    }

    public function testTheWidthKeepsTheBarsFew(): void
    {
        foreach ([[23, 1, 24], [24, 2, 13], [1800, 120, 16]] as [$longestS, $width, $bars]) {
            $histogram = Durations::histogram([$longestS * 1000]);
            self::assertNotNull($histogram);
            self::assertSame([$width, $bars], [$histogram['width_s'], count($histogram['bars'])], "{$longestS} s");
        }
    }

    public function testAFewVeryLongGamesGoInTheLastBar(): void
    {
        $games = [...array_fill(0, 199, 5000), 1_800_000];

        self::assertSame(
            ['width_s' => 1, 'bars' => [0, 0, 0, 0, 0, 200], 'open' => true, 'median_ms' => 5000, 'max_ms' => 1_800_000],
            Durations::histogram($games),
        );
    }

    public function testEvenDaysFitInTheBars(): void
    {
        $days = Durations::histogram([200 * 3_600_000]);

        self::assertNotNull($days);
        self::assertSame([3600, Durations::MAX_BARS, true], [$days['width_s'], count($days['bars']), $days['open']]);
    }
}
