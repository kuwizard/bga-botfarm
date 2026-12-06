<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Backoff;
use PHPUnit\Framework\TestCase;

final class BackoffTest extends TestCase
{
    public function testDoublesUpToThirtyAndResets(): void
    {
        $backoff = new Backoff();
        $waits = [];
        for ($i = 0; $i < 8; $i++) {
            $waits[] = $backoff->next();
        }
        self::assertSame([1, 2, 4, 8, 16, 30, 30, 30], $waits);

        $backoff->reset();
        self::assertSame(1, $backoff->next());
    }
}
