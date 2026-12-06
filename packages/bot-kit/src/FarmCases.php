<?php

declare(strict_types=1);

namespace Botfarm\Kit;

/**
 * For a game's bot test class (PLAN.md §7.1 D1). Its data provider becomes
 * `return self::farmCases(fn() => self::gamesFromSeeds());`.
 *
 * On the farm, `BOTFARM_JOBS` names a file with the batch to play and the provider yields exactly
 * those games, so PHPUnit never holds more than a batch (D-BF-5; the giant data provider of 25,000
 * games is what froze the laptop, §1). Without it the game's own generator runs, and `composer bot`
 * behaves as it always did.
 */
trait FarmCases
{
    /**
     * @param callable(): iterable<string, array<array-key, mixed>> $fallback the game's own provider
     * @return iterable<string, array<array-key, mixed>>
     */
    protected static function farmCases(callable $fallback): iterable
    {
        $file = Env::get('BOTFARM_JOBS');
        if ($file === null) {
            return $fallback();
        }

        return self::farmJobCases($file);
    }

    /** @return \Generator<string, list<mixed>> */
    private static function farmJobCases(string $file): \Generator
    {
        foreach (FarmResults::jobs($file) as $job) {
            yield $job['name'] => $job['data'];
        }
    }
}
