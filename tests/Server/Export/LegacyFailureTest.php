<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Export;

use Botfarm\Server\Failures\Signature;
use Botfarm\Server\Import\LegacyFailure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The first lines are real ones from Nemesis's `runs.jsonl`. */
final class LegacyFailureTest extends TestCase
{
    /** @return iterable<string, array{string, string, array<string, mixed>}> */
    public static function lines(): iterable
    {
        yield 'a Validate failure with its rule id in the text' => [
            '1 players first, seed 100, move 112: Validate after actTakeAtomicAction',
            "Failed asserting that two arrays are identical.\n+    0 => 'C2: Intruder models {\"intruder-queen\":1}, expected {}',\n",
            ['kind' => 'validate', 'class' => null, 'message' => 'Validate after actTakeAtomicAction', 'frame' => null, 'check' => 'C2', 'move' => 112],
        ];
        yield 'a Validate failure with no rule id' => [
            '1 players first, seed 100, move 3: Validate after actConfirmTurn',
            'nothing to see',
            ['kind' => 'validate', 'check' => null, 'move' => 3],
        ];
        yield 'an exception with its file on the Mac' => [
            "5 players coop, seed 8, move 0: mysqli_sql_exception: Unknown database 'bga_harness_nemesis_7' in /Users/kuwizard/BGA/bga-nemesisretaliation/tools/harness/Db.php:45",
            'text',
            ['kind' => 'exception', 'class' => 'mysqli_sql_exception', 'message' => "Unknown database 'bga_harness_nemesis_7'", 'frame' => 'tools/harness/Db.php:45', 'move' => 0],
        ];
        yield 'an exception with its file on the laptop' => [
            '2 players standard, seed 3, move 68: LogicException: Nothing to pick from in /home/pavel/bga-nemesisretaliation/modules/php/RandomPlayer.php:473',
            'text',
            ['class' => 'LogicException', 'message' => 'Nothing to pick from', 'frame' => 'modules/php/RandomPlayer.php:473'],
        ];
        yield 'an exception whose file is in no known repo is kept as it is' => [
            '2 players standard, seed 3, move 68: LogicException: Nothing to pick from in /opt/x/Y.php:9',
            'text',
            ['frame' => '/opt/x/Y.php:9'],
        ];
        yield 'an exception with a namespaced class and "in" in the message' => [
            '5 players coop, seed 16, move 303: Bga\\Games\\Nemesis\\BgaUserException: Hits in the Intruders. Unassigned in /a/bga-nemesisretaliation/modules/php/Actions/ResolveBurst.php:119',
            'text',
            ['class' => 'Bga\\Games\\Nemesis\\BgaUserException', 'message' => 'Hits in the Intruders. Unassigned', 'frame' => 'modules/php/Actions/ResolveBurst.php:119'],
        ];
        yield 'an exception with no file' => [
            '2 players standard, seed 3, move 4: Error: Undefined constant "X"',
            'text',
            ['class' => 'Error', 'message' => 'Undefined constant "X"', 'frame' => null],
        ];
        yield 'a game that never ends' => [
            '3 players coop, seed 1, move 5000: the game never ends',
            'text',
            ['kind' => 'stuck', 'class' => null, 'message' => 'the game never ends', 'move' => 5000],
        ];
        yield 'a harness check' => [
            '2 players standard, seed 1, move 40: 2002 [60] actTakeAtomicAction {"actionName":"actPass"}: no notification and no state change',
            'text',
            ['kind' => 'assertion', 'class' => null, 'message' => '2002 [60] actTakeAtomicAction {"actionName":"actPass"}: no notification and no state change', 'move' => 40],
        ];
        yield 'a line with no move' => [
            'something broke',
            'text',
            ['kind' => 'assertion', 'message' => 'something broke', 'move' => null],
        ];
    }

    /** @param array<string, mixed> $expected */
    #[DataProvider('lines')]
    public function testItReadsWhatTheFilesKept(string $line, string $text, array $expected): void
    {
        $failure = LegacyFailure::parse($line, $text, 'bga-nemesisretaliation');

        $actual = $failure->toArray();
        foreach ($expected as $field => $value) {
            self::assertSame($value, $actual[$field], $field);
        }
        self::assertSame($text, $failure->text);
        self::assertSame([[], null, []], [$failure->movesTail, $failure->args, $failure->trace]);
    }

    public function testTheSameBugWithAnotherCardGetsTheSameSignature(): void
    {
        $a = LegacyFailure::parse("2 players standard, seed 3, move 68: LogicException: No card 'Axe' for player 2001 in /a/bga-nemesisretaliation/m/A.php:10", 't', 'bga-nemesisretaliation');
        $b = LegacyFailure::parse("5 players coop, seed 9, move 12: LogicException: No card 'Rope' for player 2004 in /b/bga-nemesisretaliation/m/A.php:99", 't', 'bga-nemesisretaliation');

        self::assertSame(Signature::of($a), Signature::of($b));
    }
}
