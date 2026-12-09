<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Tasks;
use PHPUnit\Framework\TestCase;

final class TasksTest extends TestCase
{
    public function testATaskRunsToItsFirstWaitAndIsResumed(): void
    {
        $tasks = new Tasks();
        $steps = [];
        $slow = function () use (&$steps): void {
            $steps[] = 1;
            \Fiber::suspend();
            $steps[] = 2;
            \Fiber::suspend();
            $steps[] = 3;
        };

        self::assertTrue($tasks->start('slow', $slow));
        self::assertFalse($tasks->start('slow', $slow), 'one of a name at a time');
        self::assertTrue($tasks->start('quick', static fn() => null));
        self::assertSame([1], $steps);
        self::assertTrue($tasks->any());

        $tasks->resume();
        $tasks->resume();

        self::assertSame([1, 2, 3], $steps);
        self::assertFalse($tasks->any());
        self::assertTrue($tasks->start('slow', static fn() => null));
    }
}
