<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * Seed specs as the game repos write them: `7`, `3,9`, `1-20`, or a mix (`1-3,7`).
 *
 * {@see parse()} and {@see compact()} are ported exactly from Nemesis (`BotRuns::parseSeeds`,
 * `tools/bot.php`'s `compactSeeds`), quirks included, so a spec means the same game set on the
 * farm and in `composer bot`. {@see newSeeds()} is `BotRuns::newSeeds` with the played seeds passed
 * in: on the farm the server's DB is the record of what was played, not a `runs.jsonl` (PLAN.md §6.3).
 */
final class Seeds
{
    /**
     * Every seed of the spec, in the spec's order, duplicates kept. As in BotRuns: a reversed range
     * counts down (`5-3` is 5, 4, 3) and a non-number part reads as 0.
     *
     * @return list<int>
     */
    public static function parse(string $spec): array
    {
        $seeds = [];
        foreach (explode(',', $spec) as $part) {
            [$from, $to] = str_contains($part, '-') ? explode('-', $part, 2) : [$part, $part];
            array_push($seeds, ...range((int) $from, (int) $to));
        }

        return $seeds;
    }

    /**
     * The shortest spec for a set of seeds, sorted, duplicates dropped: `1-3,7`.
     *
     * @param list<int> $seeds
     */
    public static function compact(array $seeds): string
    {
        $seeds = array_values(array_unique($seeds));
        sort($seeds);
        $parts = [];
        $count = count($seeds);
        for ($i = 0; $i < $count; $i = $j) {
            $j = $i + 1;
            while ($j < $count && $seeds[$j] === $seeds[$j - 1] + 1) {
                $j++;
            }
            $parts[] = $j - 1 > $i ? "{$seeds[$i]}-{$seeds[$j - 1]}" : (string) $seeds[$i];
        }

        return implode(',', $parts);
    }

    /**
     * The `$count` lowest seeds, from 1, not among `$played`: played on any code and in any
     * variant, so a new variant or a new commit gets fresh seeds instead of replaying old ones.
     *
     * @param iterable<int> $played
     * @return list<int>
     */
    public static function newSeeds(int $count, iterable $played): array
    {
        $isPlayed = [];
        foreach ($played as $seed) {
            $isPlayed[$seed] = true;
        }
        $seeds = [];
        for ($seed = 1; count($seeds) < $count; $seed++) {
            if (!isset($isPlayed[$seed])) {
                $seeds[] = $seed;
            }
        }

        return $seeds;
    }
}
