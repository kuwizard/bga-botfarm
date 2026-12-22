<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

/** The histogram of how long a run's games took, in bars of a round width. */
final class Durations
{
    /** Few enough to tell apart on a phone. */
    public const int MAX_BARS = 24;

    private const array WIDTHS_S = [1, 2, 5, 10, 15, 30, 60, 120, 300, 600, 1800, 3600];

    /** Of 100 games, how many the bars must show one by one; the last bar takes the longer ones. */
    private const float SHOWN = 0.99;

    /**
     * @param list<int> $durationsMs
     * @return ?array{width_s: int, bars: list<int>, open: bool, median_ms: int, max_ms: int} bar i counts the games that took from
     *         i × width_s to under (i + 1) × width_s; with `open`, the last one also has every longer game. Null without games
     */
    public static function histogram(array $durationsMs): ?array
    {
        if ($durationsMs === []) {
            return null;
        }
        sort($durationsMs);
        $count = count($durationsMs);
        $max = $durationsMs[$count - 1];
        // A few games of half an hour would leave all the others in one bar
        $shown = $durationsMs[(int) ceil($count * self::SHOWN) - 1];
        $width = self::WIDTHS_S[array_key_last(self::WIDTHS_S)];
        foreach (self::WIDTHS_S as $candidate) {
            if (intdiv($shown, $candidate * 1000) < self::MAX_BARS) {
                $width = $candidate;
                break;
            }
        }
        $last = min(intdiv($shown, $width * 1000), self::MAX_BARS - 1);
        $bars = array_fill(0, $last + 1, 0);
        foreach ($durationsMs as $ms) {
            $bars[min(intdiv($ms, $width * 1000), $last)]++;
        }

        return [
            'width_s' => $width, 'bars' => array_values($bars), 'open' => intdiv($max, $width * 1000) > $last,
            'median_ms' => $durationsMs[intdiv($count - 1, 2)], 'max_ms' => $max,
        ];
    }
}
