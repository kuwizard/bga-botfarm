<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\KitResult;
use Botfarm\Common\Protocol\KitStatus;
use Botfarm\Kit\FarmResults;
use Botfarm\Kit\KitException;
use PHPUnit\Framework\TestCase;

final class FarmResultsTest extends TestCase
{
    use KitEnv;

    private const FAILURE = [
        'kind' => 'exception',
        'class' => 'LogicException',
        'message' => 'Nothing to pick from',
        'frame' => 'modules/php/Actions/RevealPlayerObjectives.php:88',
        'check' => null,
        'move' => 107,
        'moves_tail' => ['a', 'b'],
        'args' => ['x' => 1],
        'trace' => ['t'],
        'text' => "boom\nmore",
    ];

    public function testItIsOffUntilTheAgentSetsAResultsFile(): void
    {
        self::assertFalse(FarmResults::enabled());
        $this->env('BOTFARM_RESULTS', $this->dir() . '/r.jsonl');
        self::assertTrue(FarmResults::enabled());
    }

    public function testAJobIsFoundByTheDataSetName(): void
    {
        $this->env('BOTFARM_JOBS', $this->jobsFile([
            '{"job": 81234, "name": "5p coop, seed 7", "data": [5, "coop", 7]}',
            '{"job": 81235, "name": "1p standard, seed 8", "data": [1, "standard", 8]}',
        ]));

        self::assertSame(81235, FarmResults::jobFor('1p standard, seed 8'));
        self::assertSame(81234, FarmResults::jobFor('5p coop, seed 7'));
        self::assertNull(FarmResults::jobFor('5p coop, seed 8'));
    }

    public function testThereIsNoJobWithoutABatch(): void
    {
        self::assertNull(FarmResults::jobFor('anything'));
    }

    public function testEachGameIsOneLineTheServersDtoReads(): void
    {
        $file = $this->dir() . '/r.jsonl';
        $this->env('BOTFARM_RESULTS', $file);

        FarmResults::record(1, 'pass', ['seed' => 7, 'result' => 'pass', 'note' => 'ünï/ç'], null, 143.24, 23411);
        FarmResults::record(2, 'fail', ['seed' => 8, 'result' => 'fail'], self::FAILURE, 99.0, 50);

        $text = (string) file_get_contents($file);
        self::assertStringContainsString('ünï/ç', $text, 'unescaped, as runs.jsonl is written today');
        $lines = explode("\n", rtrim($text));
        self::assertCount(2, $lines);
        $pass = KitResult::fromArray(Json::decodeObject($lines[0]));
        self::assertSame([1, KitStatus::Pass, 143.2, 23411], [$pass->job, $pass->status, $pass->peakMb, $pass->durationMs]);
        self::assertNull($pass->failure);
        $fail = KitResult::fromArray(Json::decodeObject($lines[1]));
        self::assertSame('Nothing to pick from', $fail->failure?->message);
    }

    public function testAnInvalidUtf8ByteDoesNotLoseTheResult(): void
    {
        $file = $this->dir() . '/r.jsonl';
        $this->env('BOTFARM_RESULTS', $file);

        FarmResults::record(1, 'pass', ['seed' => 7, 'result' => 'pass', 'note' => "bad \xB1 byte"], null, 1.0, 1);

        self::assertSame(1, substr_count((string) file_get_contents($file), "\n"));
    }

    public function testRecordingNeedsTheResultsFile(): void
    {
        $this->expectException(KitException::class);
        $this->expectExceptionMessage('BOTFARM_RESULTS is not set');
        FarmResults::record(1, 'pass', [], null, 1.0, 1);
    }

    public function testOnlyPassAndFailAreStatuses(): void
    {
        $this->env('BOTFARM_RESULTS', $this->dir() . '/r.jsonl');

        $this->expectException(KitException::class);
        $this->expectExceptionMessage('expected pass or fail');
        FarmResults::record(1, 'error', [], null, 1.0, 1);
    }

    public function testAFailNeedsItsFailure(): void
    {
        $this->env('BOTFARM_RESULTS', $this->dir() . '/r.jsonl');

        $this->expectException(KitException::class);
        $this->expectExceptionMessage('a fail needs its failure');
        FarmResults::record(1, 'fail', [], null, 1.0, 1);
    }

    public function testAPassHasNoFailure(): void
    {
        $this->env('BOTFARM_RESULTS', $this->dir() . '/r.jsonl');

        $this->expectException(KitException::class);
        $this->expectExceptionMessage('a pass has no failure');
        FarmResults::record(1, 'pass', [], self::FAILURE, 1.0, 1);
    }

    public function testAnUnwritableFileIsReported(): void
    {
        $this->env('BOTFARM_RESULTS', $this->dir() . '/missing-dir/r.jsonl');

        $this->expectException(KitException::class);
        $this->expectExceptionMessage('cannot write');
        @FarmResults::record(1, 'pass', [], null, 1.0, 1);
    }
}
