<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common;

use Botfarm\Common\WorkerSizing;
use PHPUnit\Framework\TestCase;

final class WorkerSizingTest extends TestCase
{
    public function testThreadsMemoryMysqlAndTheProjectBudget(): void
    {
        // The plan's laptop: 7.9 GB, 1 GB MySQL, 1 GB reserve, 300 MB workers → 19, capped at 16.
        self::assertSame(16, WorkerSizing::auto(8, 7900, 300));
        self::assertSame(9, WorkerSizing::auto(8, 7900, 600));
        self::assertSame(6, WorkerSizing::auto(8, 7900, 600, 3000));
        self::assertSame(0, WorkerSizing::auto(8, 1024, 300));

        $this->expectException(\InvalidArgumentException::class);
        WorkerSizing::auto(8, 7900, 0);
    }
}
