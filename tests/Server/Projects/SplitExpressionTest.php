<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Projects;

use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Server\Projects\SplitExpression;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SplitExpressionTest extends TestCase
{
    public function testOneCondition(): void
    {
        self::assertSame([['path' => ['branch', 'index'], 'op' => '!=', 'value' => null]], SplitExpression::parse('branch.index != null', 'x'));
    }

    public function testConditionsJoinedByAnd(): void
    {
        self::assertSame([
            ['path' => ['branch'], 'op' => '==', 'value' => null],
            ['path' => ['cantLose'], 'op' => '==', 'value' => true],
        ], SplitExpression::parse('branch == null && cantLose == true', 'x'));
    }

    public function testEveryKindOfValue(): void
    {
        $values = array_map(
            static fn(array $c) => $c['value'],
            SplitExpression::parse('a == false && b == 12 && c != -3 && d == 1.5 && e == "x y" && f == "a && b" && g == "q\"é\n"', 'x'),
        );
        self::assertSame([false, 12, -3, 1.5, 'x y', 'a && b', "q\"é\n"], $values);
    }

    public function testSpacingDoesNotMatter(): void
    {
        self::assertSame(
            SplitExpression::parse('a==1&&b.c!="x"', 'x'),
            SplitExpression::parse("  a == 1 \n && b.c != \"x\"  ", 'x'),
        );
    }

    #[DataProvider('invalid')]
    public function testWhatItCannotReadSaysWhereItStopped(string $text, string $message): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage($message);
        SplitExpression::parse($text, 'splits.A');
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalid(): iterable
    {
        yield 'empty' => ['', 'splits.A: expected `key.path == value` or `key.path != value` (value: null, true, false, a number or a "string") at the end in ""'];
        yield 'an operator it does not have' => ['a > 1', 'at "a > 1"'];
        yield 'a single equals sign' => ['a = 1', 'at "a = 1"'];
        yield 'a bare word' => ['a == yes', 'at "a == yes"'];
        yield 'a PHP call' => ['count(a) == 1', 'at "count(a) == 1"'];
        yield 'an unterminated string' => ['a == "x', 'at "a == "x"'];
        yield 'a bad escape' => ['a == "\q"', 'at "a == "\q""'];
        yield 'a key starting with a digit' => ['1a == 1', 'at "1a == 1"'];
        yield 'a dangling and' => ['a == 1 &&', 'at the end'];
        yield 'an and with nothing before it' => ['&& a == 1', 'at "&& a == 1"'];
        yield 'an or' => ['a == 1 || b == 2', 'expected && between conditions at "|| b == 2"'];
        yield 'junk after a condition' => ['a == 1 b == 2', 'expected && between conditions at "b == 2"'];
        yield 'a number glued to junk' => ['a == 12abc', 'expected && between conditions at "abc"'];
    }
}
