<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit;

use Botfarm\Kit\FailureReport;
use Botfarm\Kit\KitException;
use Botfarm\Tests\Kit\Fixtures\Game\Throwers;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class FailureReportTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/Fixtures/game/modules/php/throwers.php';
    }

    private static function caught(callable $f): \Throwable
    {
        try {
            $f();
        } catch (\Throwable $e) {
            return $e;
        }
        self::fail('nothing thrown');
    }

    public function testAnExceptionBecomesTheDocumentedShape(): void
    {
        $e = self::caught(fn() => Throwers::throwHere("Nothing to pick from\nsecond line"));

        $report = FailureReport::fromThrowable($e);

        self::assertSame([
            'kind' => 'exception',
            'class' => \LogicException::class,
            'message' => 'Nothing to pick from',
            'frame' => 'modules/php/throwers.php:15',
            'check' => null,
            'move' => null,
            'moves_tail' => [],
            'args' => [],
            'trace' => [],
            'text' => (string) $e,
        ], $report);
    }

    public function testTheFrameIsTheThrowSiteWhenThatIsTheGame(): void
    {
        $e = self::caught(fn() => Throwers::throwHere('x'));

        self::assertSame('modules/php/throwers.php:15', FailureReport::fromThrowable($e)['frame']);
    }

    public function testFramesOutsideTheGameAreSkipped(): void
    {
        // Thrown in this test file (outside the game dir); the first game frame is further up the trace
        $e = self::caught(fn() => Throwers::callBack(static fn() => throw new \RuntimeException('harness says no')));

        self::assertSame('modules/php/throwers.php:21', FailureReport::fromThrowable($e)['frame']);
    }

    public function testNoGameFrameGivesNull(): void
    {
        $e = new \RuntimeException('plain');

        self::assertNull(FailureReport::fromThrowable($e)['frame']);
    }

    public function testInternalFramesWithoutAFileAreSkipped(): void
    {
        // array_map's own frame has no file
        $e = self::caught(fn() => array_map(static fn() => throw new \RuntimeException('in a callback'), [1]));

        self::assertNull(FailureReport::fromThrowable($e)['frame']);
    }

    public function testAnotherGameDirCanBeConfigured(): void
    {
        $e = self::caught(fn() => Throwers::throwHere('x'));

        self::assertNull(FailureReport::fromThrowable($e, ['game_dir' => 'src/Game'])['frame']);
        self::assertSame('Kit/Fixtures/game/modules/php/throwers.php:15', FailureReport::fromThrowable($e, ['game_dir' => '/Kit/'])['frame']);
    }

    public function testANestedExceptionKeepsTheOuterMessageButFindsTheInnerFrameAndCheck(): void
    {
        $e = self::caught(fn() => Throwers::wrap());

        $report = FailureReport::fromThrowable($e);

        self::assertSame(\RuntimeException::class, $report['class']);
        self::assertSame('request failed', $report['message']);
        // The outer exception is thrown inside the game too (wrap(), line 29): the outermost wins
        self::assertSame('modules/php/throwers.php:29', $report['frame']);
        self::assertSame('B2', $report['check']);
        self::assertSame('validate', $report['kind']);
        self::assertStringContainsString('inner rule broke', $report['text']);
    }

    public function testTheInnerFrameIsUsedWhenTheOuterHasNoneInTheGame(): void
    {
        $inner = self::caught(fn() => Throwers::throwHere('deep'));
        $outer = new \RuntimeException('wrapper', 0, $inner);

        self::assertSame('modules/php/throwers.php:15', FailureReport::fromThrowable($outer)['frame']);
    }

    public function testTheCheckIdComesFromTheMessageWithOrWithoutBrackets(): void
    {
        self::assertSame('B2', FailureReport::fromThrowable(new \LogicException('[B2] bad'))['check']);
        self::assertSame('C13', FailureReport::fromThrowable(new \LogicException('C13 bad'))['check']);
        self::assertNull(FailureReport::fromThrowable(new \LogicException('bad B2'))['check']);
    }

    public function testTheCheckPatternCanBeConfigured(): void
    {
        $report = FailureReport::fromThrowable(new \LogicException('Payload rule P-7 failed'), ['check_pattern' => '/rule (P-\d+)/']);

        self::assertSame('P-7', $report['check']);
    }

    public function testABadCheckPatternIsRefused(): void
    {
        $this->expectException(KitException::class);
        $this->expectExceptionMessage('bad check_pattern');

        FailureReport::fromThrowable(new \LogicException('x'), ['check_pattern' => '/(unclosed']);
    }

    public function testAPatternWithoutAGroupFindsNoCheck(): void
    {
        $report = FailureReport::fromThrowable(new \LogicException('B2'), ['check_pattern' => '/B2/']);

        self::assertNull($report['check']);
    }

    public function testAnAssertionFailureIsAnAssertion(): void
    {
        $report = FailureReport::fromThrowable(new AssertionFailedError('Failed asserting that 1 is 2'));

        self::assertSame('assertion', $report['kind']);
    }

    public function testTheGamesKindWins(): void
    {
        $report = FailureReport::fromThrowable(new \LogicException('[B2] x'), ['kind' => 'payload']);

        self::assertSame('payload', $report['kind']);
        self::assertSame('B2', $report['check']);
    }

    public function testAKindOutsideTheListIsRefused(): void
    {
        $this->expectException(KitException::class);

        FailureReport::fromThrowable(new \LogicException('x'), ['kind' => 'weird']);
    }

    public function testAKindThatIsNotAStringIsRefused(): void
    {
        $this->expectException(KitException::class);

        FailureReport::fromThrowable(new \LogicException('x'), ['kind' => 5]);
    }

    public function testMovesGiveTheIndexAndTheLastTwenty(): void
    {
        $moves = array_map(fn(int $i) => "move {$i}", range(1, 30));

        $report = FailureReport::fromThrowable(new \LogicException('x'), [
            'moves' => $moves,
            'args' => ['cards' => [1, 2]],
            'trace' => ['t1', 't2'],
            'text' => 'the game\'s own file',
        ]);

        self::assertSame(30, $report['move']);
        self::assertCount(20, $report['moves_tail']);
        self::assertSame('move 11', $report['moves_tail'][0]);
        self::assertSame('move 30', $report['moves_tail'][19]);
        self::assertSame(['cards' => [1, 2]], $report['args']);
        self::assertSame(['t1', 't2'], $report['trace']);
        self::assertSame("the game's own file", $report['text']);
    }

    public function testAnUnknownContextKeyIsRefused(): void
    {
        $this->expectException(KitException::class);
        $this->expectExceptionMessage('movez');

        FailureReport::fromThrowable(new \LogicException('x'), ['movez' => []]);
    }

    public function testAWronglyTypedContextValueIsRefused(): void
    {
        $this->expectException(KitException::class);

        FailureReport::fromThrowable(new \LogicException('x'), ['moves' => 'a,b']);
    }

    public function testATextThatIsNotAStringIsRefused(): void
    {
        $this->expectException(KitException::class);

        FailureReport::fromThrowable(new \LogicException('x'), ['text' => ['a']]);
    }

    public function testTheReportSurvivesTheResultsFile(): void
    {
        $report = FailureReport::fromThrowable(new \LogicException('[B2] x'), ['moves' => ['a']]);

        self::assertSame($report, json_decode(json_encode($report, JSON_THROW_ON_ERROR), true));
    }
}
