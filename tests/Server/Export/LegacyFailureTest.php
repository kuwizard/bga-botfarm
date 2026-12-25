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
        foreach (['E8.4.3', 'E4.7b', '6', 'CP'] as $id) {
            yield "a Validate failure of Robinson's rule {$id}" => [
                'Scenario 4, 4p, seed 11529, move 215: Validate after actContinue',
                "+Array &0 [\n+    0 => '{$id}: the camp is on a face-down tile: the game goes on',\n+]",
                ['kind' => 'validate', 'check' => $id, 'move' => 215],
            ];
        }
        yield "a failure of Trickerion's checks, whose rule ids have up to two letters" => [
            '2 players standard, seed 7, move 90: Validate/Rules after actPrepareTrick',
            "+Array &0 [\n+    0 => 'PR2: player 2001 prepared trick 12',\n+]",
            ['kind' => 'validate', 'message' => 'Validate/Rules after actPrepareTrick', 'check' => 'PR2', 'move' => 90],
        ];
        yield 'a quoted word before a colon is no rule id' => [
            'Scenario 4, 4p, seed 1, move 2: Validate after actContinue',
            "+    0 => 'Rope: missing',\n",
            ['kind' => 'validate', 'check' => null],
        ];
        yield 'a Validate failure with no rule id' => [
            '1 players first, seed 100, move 3: Validate after actConfirmTurn',
            'nothing to see',
            ['kind' => 'validate', 'check' => null, 'move' => 3],
        ];
        yield 'an exception with its file on the Mac' => [
            "5 players coop, seed 8, move 0: mysqli_sql_exception: Unknown database 'bga_harness_nemesis_7' in /Users/kuwizard/BGA/bga-nemesisretaliation/tools/harness/Db.php:45",
            'text',
            ['kind' => 'exception', 'class' => 'mysqli_sql_exception', 'message' => "Unknown database 'bga_harness_nemesis_7'", 'frame' => null, 'move' => 0],
        ];
        yield 'an exception thrown by the harness has the first frame inside the game' => [
            '3 players first, seed 8, move 4: mysqli_sql_exception: Deadlock found in /Users/p/BGA/bga-nemesisretaliation/tools/harness/Db.php:45',
            "3 players first\nStack trace:\n#0 /Users/p/BGA/bga-nemesisretaliation/tools/harness/Table.php(9): query()\n#1 [internal function]: x()\n"
            . "#2 /Users/p/BGA/bga-nemesisretaliation/modules/php/Helpers/QueryBuilder.php(77): y()\n#3 /Users/p/BGA/bga-nemesisretaliation/modules/php/Game.php(3): z()\n",
            ['kind' => 'exception', 'frame' => 'modules/php/Helpers/QueryBuilder.php:77'],
        ];
        yield 'an exception with its file on the laptop' => [
            '2 players standard, seed 3, move 68: LogicException: Nothing to pick from in /home/pavel/bga-nemesisretaliation/modules/php/RandomPlayer.php:473',
            'text',
            ['class' => 'LogicException', 'message' => 'Nothing to pick from', 'frame' => 'modules/php/RandomPlayer.php:473'],
        ];
        yield 'an exception whose file is outside the game has no frame' => [
            '2 players standard, seed 3, move 68: LogicException: Nothing to pick from in /opt/x/Y.php:9',
            'text',
            ['frame' => null],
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
        yield 'a game that never ends, with its bound' => [
            'New Era, 1p against Mutants, seed 10000, move 2500: the game never ends: 2500 moves played',
            '',
            ['kind' => 'stuck', 'class' => null, 'message' => 'the game never ends: 2500 moves played', 'move' => 2500],
        ];
        yield 'a game that never ends' => [
            '3 players coop, seed 1, move 5000: the game never ends',
            'text',
            ['kind' => 'stuck', 'class' => null, 'message' => 'the game never ends', 'move' => 5000],
        ];
        yield 'a bot stuck on a dead end' => [
            '3 players coop, seed 1, move 50: stuck on Impossible',
            'text',
            ['kind' => 'stuck'],
        ];
        yield 'a Payloads failure' => [
            "5 players coop, seed 3, move 69: Payloads of a spectator's page, state 20",
            'text',
            ['kind' => 'payload', 'class' => null, 'message' => "Payloads of a spectator's page, state 20"],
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
        $failure = LegacyFailure::parse($line, $text);

        $actual = $failure->toArray();
        foreach ($expected as $field => $value) {
            self::assertSame($value, $actual[$field], $field);
        }
        self::assertSame($text, $failure->text);
        self::assertSame([[], null, []], [$failure->movesTail, $failure->args, $failure->trace]);
    }

    public function testTheSameBugWithAnotherCardGetsTheSameSignature(): void
    {
        $a = LegacyFailure::parse("2 players standard, seed 3, move 68: LogicException: No card 'Axe' for player 2001 in /a/bga-nemesisretaliation/m/A.php:10", 't');
        $b = LegacyFailure::parse("5 players coop, seed 9, move 12: LogicException: No card 'Rope' for player 2004 in /b/bga-nemesisretaliation/m/A.php:99", 't');

        self::assertSame(Signature::of($a), Signature::of($b));
    }
}
