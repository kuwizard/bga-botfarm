<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Results;

final class ResultsTest extends StoreTestCase
{
    private Results $results;
    private int $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->results = new Results($this->store);
        $this->client = $this->client();
        (new Jobs($this->store))->insertMany($this->newRun(), [
            ['name' => 'a', 'data' => [1], 'seed' => 1],
            ['name' => 'b', 'data' => [2], 'seed' => 2],
            ['name' => 'c', 'data' => [3], 'seed' => 3],
        ]);
    }

    public function testAddAndGet(): void
    {
        $entry = ['seed' => 1, 'result' => 'pass', 'round' => 7, 'end' => 'win', 'path' => 'a/b'];
        $this->results->add(1, $this->client, ResultStatus::Pass, $entry, $this->clock->now(), 23411, 143.2, 180.0);
        $this->results->add(2, $this->client, ResultStatus::Cancelled, null, $this->clock->now());

        $result = $this->results->get(1);
        self::assertNotNull($result);
        self::assertSame([1, $this->client, ResultStatus::Pass, $entry, 23411, 143.2, 180.0, null, null], [
            $result->jobId, $result->clientId, $result->status, $result->entry, $result->durationMs, $result->peakMb,
            $result->rssMb, $result->failureId, $result->exportedAt,
        ]);
        self::assertSame('2026-12-05T12:00:00Z', Time::format($result->receivedAt));
        $cancelled = $this->results->get(2);
        self::assertNotNull($cancelled);
        self::assertSame([null, null, null, null], [$cancelled->entry, $cancelled->durationMs, $cancelled->peakMb, $cancelled->rssMb]);
        self::assertNull($this->results->get(3));
    }

    public function testOneResultPerJob(): void
    {
        $this->results->add(1, $this->client, ResultStatus::Pass, ['seed' => 1, 'result' => 'pass'], $this->clock->now());
        $this->expectException(\PDOException::class);
        $this->results->add(1, $this->client, ResultStatus::Pass, ['seed' => 1, 'result' => 'pass'], $this->clock->now());
    }

    public function testExport(): void
    {
        foreach ([3, 1, 2] as $job) {
            $this->results->add($job, $this->client, ResultStatus::Pass, ['seed' => $job, 'result' => 'pass'], $this->clock->now());
        }
        self::assertSame([1, 2], array_map(fn($r) => $r->jobId, $this->results->unexported(2)));
        $this->clock->advance(5);
        self::assertSame(2, $this->results->markExported([1, 2], $this->clock->now()));
        self::assertSame(0, $this->results->markExported([], $this->clock->now()));
        self::assertSame([3], array_map(fn($r) => $r->jobId, $this->results->unexported(10)));
        self::assertSame('2026-12-05T12:00:05Z', Time::format($this->results->get(1)->exportedAt ?? $this->clock->now()->modify('-1 day')));
    }

    /** The ticker asks every 5 s under the write lock: reading every result for it would hold up the agents. */
    public function testLookingForUnexportedResultsUsesTheIndex(): void
    {
        // The query of Results::unexportedOf()
        $plan = $this->store->all('EXPLAIN QUERY PLAN SELECT r.* FROM results r JOIN jobs j ON j.id = r.job_id JOIN runs u ON u.id = j.run_id
             WHERE u.project_id = 1 AND r.exported_at IS NULL ORDER BY r.job_id LIMIT 500');

        self::assertStringContainsString('results_unexported', implode(' ', array_map(static fn(array $r): string => is_string($r['detail']) ? $r['detail'] : '', $plan)));
    }

    public function testDuplicates(): void
    {
        $id = $this->results->addDuplicate(1, $this->client, ResultStatus::Fail, ['seed' => 1, 'result' => 'fail'], true, $this->clock->now());
        $this->results->addDuplicate(1, $this->client, null, null, false, $this->clock->now());
        $duplicates = $this->results->duplicates(1);
        self::assertCount(2, $duplicates);
        self::assertSame([$id, 1, $this->client, ResultStatus::Fail, ['seed' => 1, 'result' => 'fail'], true], [
            $duplicates[0]->id, $duplicates[0]->jobId, $duplicates[0]->clientId, $duplicates[0]->status, $duplicates[0]->entry, $duplicates[0]->differs,
        ]);
        self::assertSame([null, null, false], [$duplicates[1]->status, $duplicates[1]->entry, $duplicates[1]->differs]);
        self::assertSame('2026-12-05T12:00:00Z', Time::format($duplicates[1]->receivedAt));
        self::assertSame([], $this->results->duplicates(2));
    }

    public function testJobErrors(): void
    {
        $this->results->addError(1, $this->client, 1, ErrorKind::Crash, 'Segfault', $this->clock->now());
        $this->results->addError(1, $this->client, null, ErrorKind::Memory, null, $this->clock->now());
        $errors = $this->results->errors(1);
        self::assertSame([[1, $this->client, 1, ErrorKind::Crash, 'Segfault'], [1, $this->client, null, ErrorKind::Memory, null]], array_map(
            fn($e) => [$e->jobId, $e->clientId, $e->attempt, $e->kind, $e->text],
            $errors,
        ));
        self::assertSame([1, 2], array_map(fn($e) => $e->id, $errors));
        self::assertSame('2026-12-05T12:00:00Z', Time::format($errors[0]->at));
        self::assertSame([], $this->results->errors(2));
    }
}
