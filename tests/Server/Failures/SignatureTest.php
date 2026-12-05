<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Common\Protocol\Failure;
use Botfarm\Server\Failures\Signature;
use Botfarm\Tests\Common\Protocol\Fixtures;
use PHPUnit\Framework\TestCase;

/** §4.6's signature. */
final class SignatureTest extends TestCase
{
    /** @param array<string, mixed> $change */
    private static function failure(array $change = []): Failure
    {
        return Failure::fromArray(array_replace(Fixtures::failure(), $change));
    }

    public function testNormalize(): void
    {
        self::assertSame(
            "card #n of player n can't go to '…' in round n",
            Signature::normalize("Card #12 of player 2345678  can't go to 'discard' in\nround 3"),
        );
        self::assertSame('v2 abc3', Signature::normalize('v2 abc3'), 'digits inside words stay');
    }

    public function testTheFormula(): void
    {
        self::assertSame(
            sha1('exception|LogicException|nothing to pick from|modules/php/Actions/RevealPlayerObjectives.php|'),
            Signature::of(self::failure()),
        );
        self::assertSame(sha1('timeout||||B2'), Signature::of(self::failure([
            'kind' => 'timeout', 'class' => null, 'message' => '', 'frame' => null, 'check' => 'B2',
        ])));
    }

    public function testTheSameBugWithOtherIdsAndLinesGroupsTogether(): void
    {
        $a = self::failure(['message' => "Card 17 is not in 'hand'", 'frame' => 'modules/php/Game.php:88', 'move' => 3, 'text' => 'a']);
        $b = self::failure(['message' => "Card 4 is not in 'deck'", 'frame' => 'modules/php/Game.php:91', 'move' => 70, 'text' => 'b']);
        $other = self::failure(['message' => "Card 4 is not in 'deck'", 'frame' => 'modules/php/Other.php:91']);

        self::assertSame(Signature::of($a), Signature::of($b));
        self::assertNotSame(Signature::of($a), Signature::of($other));
    }
}
