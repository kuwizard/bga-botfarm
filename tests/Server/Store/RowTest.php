<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Row;
use Botfarm\Server\Store\StoreException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What a row written by something other than the repositories gives: a clear error, not a guess. */
final class RowTest extends TestCase
{
    public function testReadsGoodValues(): void
    {
        $row = new Row([
            'i' => 3, 'f' => 2, 'g' => 2.5, 'b' => 1, 's' => 'x', 't' => '2026-12-05T12:00:00Z',
            'o' => '{"a":1}', 'l' => '[1,"b"]', 'e' => 'leased', 'n' => null,
        ], 'jobs');
        self::assertSame([3, 2.0, 2.5, true, 'x', 'leased'], [$row->int('i'), $row->float('f'), $row->float('g'), $row->bool('b'), $row->string('s'), $row->string('e')]);
        self::assertSame('2026-12-05 12:00:00', $row->time('t')->format('Y-m-d H:i:s'));
        self::assertSame(['a' => 1], $row->object('o'));
        self::assertSame([1, 'b'], $row->list('l'));
        self::assertSame(JobState::Leased, $row->enum('e', JobState::class));
        self::assertSame([null, null, null, null, null, null, null, null], [
            $row->intOrNull('n'), $row->floatOrNull('n'), $row->stringOrNull('n'), $row->timeOrNull('n'),
            $row->objectOrNull('n'), $row->listOrNull('n'), $row->enumOrNull('n', JobState::class), $row->intOrNull('n'),
        ]);
    }

    /** @return iterable<string, array{\Closure(Row): mixed, string}> */
    public static function badReads(): iterable
    {
        yield 'int' => [fn(Row $r) => $r->int('s'), "jobs.s: expected an integer, got string 'x'"];
        yield 'float' => [fn(Row $r) => $r->float('s'), "jobs.s: expected a number, got string 'x'"];
        yield 'bool' => [fn(Row $r) => $r->bool('i'), 'jobs.i: expected 0 or 1, got int 3'];
        yield 'string' => [fn(Row $r) => $r->string('i'), 'jobs.i: expected text, got int 3'];
        yield 'time' => [fn(Row $r) => $r->time('s'), "jobs.s: expected a UTC time, got string 'x'"];
        yield 'object' => [fn(Row $r) => $r->object('l'), 'Expected a JSON object for jobs.l'];
        yield 'json' => [fn(Row $r) => $r->object('s'), 'Cannot decode jobs.s as JSON'];
        yield 'list json' => [fn(Row $r) => $r->list('s'), 'Cannot decode jobs.s as JSON'];
        yield 'list' => [fn(Row $r) => $r->list('o'), "jobs.o: expected a JSON list, got string '{\"a\":1}'"];
        yield 'enum' => [fn(Row $r) => $r->enum('s', JobState::class), 'jobs.s: expected a Botfarm\Server\Store\JobState, got string \'x\''];
        yield 'missing' => [fn(Row $r) => $r->int('nope'), 'jobs.nope: no such column in the row'];
    }

    /** @param \Closure(Row): mixed $read */
    #[DataProvider('badReads')]
    public function testRefusesBadValues(\Closure $read, string $message): void
    {
        $this->expectException(StoreException::class);
        $this->expectExceptionMessage($message);
        $read(new Row(['i' => 3, 's' => 'x', 'o' => '{"a":1}', 'l' => '[1]'], 'jobs'));
    }
}
