<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit\Fixtures;

use Botfarm\Kit\Env;
use Botfarm\Kit\FarmCases;

/** A game's bot test class, reduced to its data provider: what D3 does to Nemesis's `RandomPlayTest`. */
final class FakeBotGame
{
    use FarmCases;

    /** @return iterable<string, array<array-key, mixed>> */
    public static function games(): iterable
    {
        return self::farmCases(static fn(): iterable => self::fromSeeds());
    }

    /** @return iterable<string, array{int, string, int}> */
    private static function fromSeeds(): iterable
    {
        foreach (explode(',', Env::get('BOT_SEEDS') ?? '1') as $seed) {
            foreach ([1, 5] as $count) {
                yield "{$count}p standard, seed {$seed}" => [$count, 'standard', (int) $seed];
            }
        }
    }

    /** @return iterable<string, array{string}> */
    public static function noSeed(): iterable
    {
        yield 'one' => ['x'];
    }

    public function notStatic(): void
    {
    }
}
