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

    public function testTheDurableSpoolReloadsInOrderAndOnlyDropsAcknowledgedRows(): void
    {
        $file = sys_get_temp_dir() . '/botfarm-results-' . bin2hex(random_bytes(5)) . '/results.jsonl';
        $outbox = new Outbox($file);
        $outbox->add(self::error(10));
        $outbox->add(self::error(11));

        $restarted = new Outbox($file);
        self::assertSame([10, 11], $restarted->jobIds());
        $restarted->drop(1);
        self::assertSame([11], (new Outbox($file))->jobIds());
        self::assertSame([11], array_map(static fn(JobResult $r): int => $r->job, $restarted->batch()));

        @unlink($file);
        @rmdir(dirname($file));
    }

    public function testManyResultsAreSpooledTogetherInOrder(): void
    {
        $dir = sys_get_temp_dir() . '/botfarm-results-' . bin2hex(random_bytes(5));
        $file = "{$dir}/results.jsonl";
        $outbox = new Outbox($file);
        $outbox->addAll([]);
        self::assertFileDoesNotExist($file, 'nothing to write');

        $outbox->add(self::error(10));
        $outbox->addAll([self::error(11), self::error(12)]);

        self::assertSame([10, 11, 12], $outbox->jobIds());
        self::assertSame([10, 11, 12], (new Outbox($file))->jobIds());

        exec('rm -rf ' . escapeshellarg($dir));
    }

    public function testATornLastLineLosesOnlyItself(): void
    {
        $dir = sys_get_temp_dir() . '/botfarm-results-' . bin2hex(random_bytes(5));
        $file = "{$dir}/results.jsonl";
        $outbox = new Outbox($file);
        $outbox->add(self::error(10));
        $outbox->add(self::error(11));
        file_put_contents($file, '{"job":12,"att', FILE_APPEND); // the power went during a write

        $restarted = new Outbox($file);
        self::assertTrue($restarted->recoverableDataWasCorrupt());
        self::assertSame([10, 11], $restarted->jobIds());
        $restarted->add(self::error(13));
        $again = new Outbox($file);
        self::assertFalse($again->recoverableDataWasCorrupt());
        self::assertSame([10, 11, 13], $again->jobIds());
        $kept = (array) glob("{$file}.corrupt.*");
        self::assertCount(1, $kept);
        self::assertStringEndsWith('{"job":12,"att', (string) file_get_contents((string) $kept[0]));

        exec('rm -rf ' . escapeshellarg($dir));
    }
}
