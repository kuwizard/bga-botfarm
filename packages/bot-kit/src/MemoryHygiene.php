<?php

declare(strict_types=1);

namespace Botfarm\Kit;

/**
 * What keeps a long bot game's memory flat, and the peak it reports (PLAN.md D-BF-5, §1).
 */
final class MemoryHygiene
{
    /**
     * Cycles are collected every this many moves, not left to PHP. Each move leaves cyclic garbage,
     * and PHP raises its collection threshold whenever a run frees little: with a night's seed list
     * (25,000 tests, all held by PHPUnit) it climbed to 100,001 and one 721-move game peaked at
     * 250 MB instead of 72 MB. 16 such workers filled WSL's 8 GB and froze the laptop (2026-12-05).
     * (Ported verbatim from Nemesis's `RandomPlayTest::GC_EVERY`.)
     */
    public const GC_EVERY = 25;

    /** Call after every move with the number of moves played so far: collects cycles every {@see GC_EVERY}. */
    public static function afterMove(int $moves): bool
    {
        if ($moves <= 0 || $moves % self::GC_EVERY !== 0) {
            return false;
        }
        gc_collect_cycles();

        return true;
    }

    /** Call when a game starts: the peak is then this game's own, not the batch's so far. */
    public static function startGame(): void
    {
        memory_reset_peak_usage();
    }

    /** The peak memory since {@see startGame()}, in MB: what PHP holds from the system, which is what fills RAM. */
    public static function peakMb(): float
    {
        return round(memory_get_peak_usage(true) / 1048576, 1);
    }
}
