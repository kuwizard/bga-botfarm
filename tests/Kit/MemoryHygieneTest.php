<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit;

use Botfarm\Kit\MemoryHygiene;
use PHPUnit\Framework\TestCase;

final class MemoryHygieneTest extends TestCase
{
    /** A cycle only gc frees; the weak reference shows whether it was. */
    /** @return \WeakReference<\stdClass> */
    private static function cycle(): \WeakReference
    {
        $a = new \stdClass();
        $b = new \stdClass();
        $a->other = $b;
        $b->other = $a;

        return \WeakReference::create($a);
    }

    public function testCyclesAreCollectedEveryTwentyFiveMoves(): void
    {
        gc_collect_cycles();
        gc_disable();
        try {
            $ref = self::cycle();
            self::assertFalse(MemoryHygiene::afterMove(24));
            self::assertNotNull($ref->get());

            self::assertTrue(MemoryHygiene::afterMove(25));
            self::assertNull($ref->get());

            $ref = self::cycle();
            self::assertFalse(MemoryHygiene::afterMove(26));
            self::assertTrue(MemoryHygiene::afterMove(50));
            self::assertNull($ref->get());
        } finally {
            gc_enable();
        }
    }

    public function testNoMovesYetCollectsNothing(): void
    {
        self::assertFalse(MemoryHygiene::afterMove(0));
    }

    public function testThePeakStartsOverWithEachGame(): void
    {
        MemoryHygiene::startGame();
        $big = str_repeat('x', 40 * 1048576);
        $high = MemoryHygiene::peakMb();
        self::assertGreaterThanOrEqual(40.0, $high);

        unset($big);
        MemoryHygiene::startGame();
        self::assertLessThan($high, MemoryHygiene::peakMb());
    }
}
