<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit;

use Botfarm\Kit\FarmResults;
use Botfarm\Kit\KitException;
use Botfarm\Tests\Kit\Fixtures\FakeBotGame;
use PHPUnit\Framework\TestCase;

final class FarmCasesTest extends TestCase
{
    use KitEnv;

    public function testWithoutAFarmItYieldsTheGamesOwnGenerator(): void
    {
        $this->env('BOT_SEEDS', '3,4');

        self::assertSame(
            ['1p standard, seed 3', '5p standard, seed 3', '1p standard, seed 4', '5p standard, seed 4'],
            array_keys(iterator_to_array(FakeBotGame::games())),
        );
    }

    public function testAnEmptyJobsVariableIsNotAFarm(): void
    {
        $this->env('BOTFARM_JOBS', '');

        self::assertSame(['1p standard, seed 1', '5p standard, seed 1'], array_keys(iterator_to_array(FakeBotGame::games())));
    }

    public function testOnTheFarmItYieldsExactlyTheBatch(): void
    {
        $this->env('BOT_SEEDS', '1-1000');
        $this->env('BOTFARM_JOBS', $this->jobsFile([
            '{"job": 81234, "name": "5p coop, seed 7", "data": [5, "coop", 7]}',
            '',
            '{"job": 81235, "name": "1p standard, seed 8", "data": [1, "standard", 8]}',
        ]));

        self::assertSame(
            ['5p coop, seed 7' => [5, 'coop', 7], '1p standard, seed 8' => [1, 'standard', 8]],
            iterator_to_array(FakeBotGame::games()),
        );
    }

    public function testAMissingJobsFileStopsTheWorker(): void
    {
        $this->env('BOTFARM_JOBS', $this->dir() . '/nope.jsonl');

        $this->expectException(KitException::class);
        $this->expectExceptionMessage('no such file');
        iterator_to_array(FakeBotGame::games());
    }

    /** @return iterable<string, array{string, string}> */
    public static function badLines(): iterable
    {
        yield 'not json' => ['{"job": 1,', 'line 1: not JSON'];
        yield 'not an object' => ['5', 'line 1: expected'];
        yield 'job 0' => ['{"job": 0, "name": "a", "data": []}', 'line 1: expected'];
        yield 'job as text' => ['{"job": "1", "name": "a", "data": []}', 'line 1: expected'];
        yield 'empty name' => ['{"job": 1, "name": "", "data": []}', 'line 1: expected'];
        yield 'data an object' => ['{"job": 1, "name": "a", "data": {"x": 1}}', 'line 1: expected'];
        yield 'no data' => ['{"job": 1, "name": "a"}', 'line 1: expected'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badLines')]
    public function testABadLineNamesItsPlace(string $line, string $message): void
    {
        $this->env('BOTFARM_JOBS', $this->jobsFile([$line]));

        $this->expectException(KitException::class);
        $this->expectExceptionMessage($message);
        iterator_to_array(FakeBotGame::games());
    }

    public function testTwoGamesWithOneNameAreRefused(): void
    {
        $line = '{"job": 1, "name": "a", "data": [1]}';
        $this->env('BOTFARM_JOBS', $this->jobsFile([$line, str_replace('1,', '2,', $line)]));

        $this->expectException(KitException::class);
        $this->expectExceptionMessage('line 2: the game "a" is listed twice');
        iterator_to_array(FakeBotGame::games());
    }

    public function testTheBatchIsReadOnce(): void
    {
        $file = $this->jobsFile(['{"job": 5, "name": "a", "data": [1]}']);
        $this->env('BOTFARM_JOBS', $file);
        $first = FarmResults::jobs($file);
        unlink($file);

        self::assertSame($first, FarmResults::jobs($file));
    }
}
