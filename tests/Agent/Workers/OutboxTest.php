<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Workers;

use Botfarm\Agent\Workers\Outbox;
use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\JobError;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\ResultStatus;
use PHPUnit\Framework\TestCase;

final class OutboxTest extends TestCase
{
    private static function error(int $job, int $bytes = 1): JobResult
    {
        return new JobResult($job, 1, ResultStatus::Error, '2026-12-06T10:00:00Z', error: new JobError(ErrorKind::Crash, str_repeat('x', $bytes)));
    }

    public function testARequestHoldsAtMost200Results(): void
    {
        $outbox = new Outbox();
        for ($i = 1; $i <= 201; $i++) {
            $outbox->add(self::error($i));
        }

        self::assertCount(200, $outbox->batch());
        self::assertCount(1, $outbox->batch(1));
        $outbox->drop(200);
        self::assertSame([201], $outbox->jobIds());
        self::assertSame(1, $outbox->count());
    }

    public function testAndAboutFourMegabytes(): void
    {
        $outbox = new Outbox();
        $outbox->add(self::error(1, 5 * 1024 * 1024));
        $outbox->add(self::error(2, 3 * 1024 * 1024));
        $outbox->add(self::error(3, 3 * 1024 * 1024));

        self::assertCount(1, $outbox->batch(), 'one that is too big still goes');
        $outbox->drop(1);
        self::assertCount(1, $outbox->batch());
    }
}
