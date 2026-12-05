<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common;

use Botfarm\Common\Seeds;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SeedsTest extends TestCase
{
    /** @return iterable<string, array{string, list<int>}> */
    public static function specs(): iterable
    {
        yield 'one seed' => ['7', [7]];
        yield 'a list' => ['3,9', [3, 9]];
        yield 'a range' => ['1-5', [1, 2, 3, 4, 5]];
        yield 'a mix' => ['1-3,7', [1, 2, 3, 7]];
        yield 'a range of size 1' => ['4-4', [4]];
        yield 'order and duplicates kept' => ['9,3,3', [9, 3, 3]];
        // Quirks of BotRuns::parseSeeds, kept so a spec means the same everywhere
        yield 'a reversed range counts down' => ['5-3', [5, 4, 3]];
        yield 'an empty spec is seed 0' => ['', [0]];
    }

    /** @param list<int> $seeds */
    #[DataProvider('specs')]
    public function testParse(string $spec, array $seeds): void
    {
        self::assertSame($seeds, Seeds::parse($spec));
    }

    /** @return iterable<string, array{list<int>, string}> */
    public static function compactions(): iterable
    {
        yield 'one seed' => [[7], '7'];
        yield 'a run and a single' => [[1, 2, 3, 7], '1-3,7'];
        yield 'unsorted with duplicates' => [[7, 2, 1, 3, 2], '1-3,7'];
        yield 'two singles' => [[3, 9], '3,9'];
        yield 'a run of two' => [[4, 5], '4-5'];
        yield 'none' => [[], ''];
        yield '5000 seeds' => [range(1, 5000), '1-5000'];
    }

    /** @param list<int> $seeds */
    #[DataProvider('compactions')]
    public function testCompact(array $seeds, string $spec): void
    {
        self::assertSame($spec, Seeds::compact($seeds));
    }

    public function testCompactThenParseGivesTheSortedSet(): void
    {
        $seeds = [12, 1, 5, 2, 3, 40, 41, 12];
        self::assertSame([1, 2, 3, 5, 12, 40, 41], Seeds::parse(Seeds::compact($seeds)));
    }

    public function testNewSeedsSkipPlayedOnes(): void
    {
        self::assertSame([3, 6, 7], Seeds::newSeeds(3, [1, 2, 4, 5, 5]));
    }

    public function testNewSeedsWithNothingPlayed(): void
    {
        self::assertSame([1, 2, 3], Seeds::newSeeds(3, []));
        self::assertSame([], Seeds::newSeeds(0, [1]));
    }

    public function testNewSeedsTakeAGenerator(): void
    {
        $played = (function () {
            yield from range(1, 5000);
        })();
        self::assertSame('5001-10000', Seeds::compact(Seeds::newSeeds(5000, $played)));
    }
}
