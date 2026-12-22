<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Duplicate;
use Botfarm\Server\Store\Record\JobError;
use Botfarm\Server\Store\Record\Result;

/** What came back for a job: `results`, `duplicates` and `job_errors`. Ingest rules are `Scheduler\ResultIngest`'s. */
final class Results
{
    /** `results.client_id` of a game played before the farm (C4 import): no client played it. */
    public const int IMPORTED_CLIENT = 0;

    public function __construct(private readonly Store $store)
    {
    }

    /** @param ?array<string, mixed> $entry */
    public function add(
        int $jobId,
        int $clientId,
        ResultStatus $status,
        ?array $entry,
        \DateTimeImmutable $receivedAt,
        ?int $durationMs = null,
        ?float $peakMb = null,
        ?float $rssMb = null,
        ?int $failureId = null,
    ): void {
        $this->store->execute(
            'INSERT INTO results (job_id, client_id, status, entry, duration_ms, peak_mb, rss_mb, failure_id, received_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $jobId, $clientId, $status->value, $entry === null ? null : Store::jsonObject($entry, 'result entry'),
                $durationMs, $peakMb, $rssMb, $failureId, Time::format($receivedAt),
            ],
        );
    }

    public function get(int $jobId): ?Result
    {
        $row = $this->store->one('SELECT * FROM results WHERE job_id = ?', [$jobId]);

        return $row === null ? null : Result::fromRow($row);
    }

    /** @return list<Result> not exported yet (D-BF-7), oldest job first */
    public function unexported(int $limit): array
    {
        return array_map(
            Result::fromRow(...),
            $this->store->all('SELECT * FROM results WHERE exported_at IS NULL ORDER BY job_id LIMIT ?', [$limit]),
        );
    }

    /**
     * @return list<Result> the project's results not exported yet, oldest job first (D-BF-7)
     */
    public function unexportedOf(int $projectId, int $limit): array
    {
        return array_map(
            Result::fromRow(...),
            $this->store->all(
                'SELECT r.* FROM results r JOIN jobs j ON j.id = r.job_id JOIN runs u ON u.id = j.run_id
                 WHERE u.project_id = ? AND r.exported_at IS NULL ORDER BY r.job_id LIMIT ?',
                [$projectId, $limit],
            ),
        );
    }

    /**
     * The fingerprints of a run's stored entries, `sha1` of each entry's JSON: what an import
     * checks to stay idempotent (the same line, read again, is the same game's same result).
     *
     * @return array<string, true>
     */
    public function entryHashes(string $runId): array
    {
        $hashes = [];
        foreach ($this->store->all(
            'SELECT r.entry FROM results r JOIN jobs j ON j.id = r.job_id WHERE j.run_id = ? AND r.entry IS NOT NULL',
            [$runId],
        ) as $row) {
            $hashes[sha1((new Row($row, 'results'))->string('entry'))] = true;
        }

        return $hashes;
    }

    /**
     * Who played what of some runs: passes and fails per run and client ({@see IMPORTED_CLIENT} for
     * games played before the farm).
     *
     * @param list<string> $runIds
     * @return array<string, array<int, array{pass: int, fail: int}>> run id → client id → counts
     */
    public function tallies(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }
        $tallies = [];
        foreach ($this->store->all(
            "SELECT j.run_id, r.client_id, SUM(r.status = 'pass') AS pass, SUM(r.status = 'fail') AS fail
             FROM jobs j JOIN results r ON r.job_id = j.id WHERE j.run_id IN (" . Store::placeholders(count($runIds)) . ')
             GROUP BY j.run_id, r.client_id ORDER BY j.run_id, r.client_id',
            $runIds,
        ) as $row) {
            $row = new Row($row, 'results');
            $tallies[$row->string('run_id')][$row->int('client_id')] = ['pass' => $row->int('pass'), 'fail' => $row->int('fail')];
        }

        return $tallies;
    }

    /** @return array<string, int> results received per run from `$since` on; runs with none are left out */
    public function countsSince(\DateTimeImmutable $since): array
    {
        $counts = [];
        foreach ($this->store->all(
            'SELECT j.run_id, COUNT(*) AS n FROM results r JOIN jobs j ON j.id = r.job_id
             WHERE r.received_at >= ? AND r.client_id <> ? GROUP BY j.run_id',
            [Time::format($since), self::IMPORTED_CLIENT],
        ) as $row) {
            $row = new Row($row, 'results');
            $counts[$row->string('run_id')] = $row->int('n');
        }

        return $counts;
    }

    /** @param list<int> $jobIds */
    public function markExported(array $jobIds, \DateTimeImmutable $at): int
    {
        if ($jobIds === []) {
            return 0;
        }

        return $this->store->execute(
            'UPDATE results SET exported_at = ? WHERE job_id IN (' . Store::placeholders(count($jobIds)) . ')',
            [Time::format($at), ...$jobIds],
        );
    }

    /** @param ?array<string, mixed> $entry */
    public function addDuplicate(int $jobId, int $clientId, ?ResultStatus $status, ?array $entry, bool $differs, \DateTimeImmutable $at): int
    {
        return $this->store->insert(
            'INSERT INTO duplicates (job_id, client_id, status, entry, differs, received_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$jobId, $clientId, $status?->value, $entry === null ? null : Store::jsonObject($entry, 'duplicate entry'), $differs, Time::format($at)],
        );
    }

    /** @return list<Duplicate> oldest first */
    public function duplicates(int $jobId): array
    {
        return array_map(Duplicate::fromRow(...), $this->store->all('SELECT * FROM duplicates WHERE job_id = ? ORDER BY id', [$jobId]));
    }

    public function addError(int $jobId, int $clientId, ?int $attempt, ErrorKind $kind, ?string $text, \DateTimeImmutable $at): int
    {
        return $this->store->insert(
            'INSERT INTO job_errors (job_id, client_id, attempt, kind, text, at) VALUES (?, ?, ?, ?, ?, ?)',
            [$jobId, $clientId, $attempt, $kind->value, $text, Time::format($at)],
        );
    }

    /** Whether this error was recorded already: an agent re-sending its spool sends it again. */
    public function hasError(int $jobId, int $clientId, int $attempt, ErrorKind $kind): bool
    {
        return $this->store->value(
            'SELECT 1 FROM job_errors WHERE job_id = ? AND client_id = ? AND attempt = ? AND kind = ?',
            [$jobId, $clientId, $attempt, $kind->value],
        ) !== null;
    }

    /** @return list<JobError> oldest first */
    public function errors(int $jobId): array
    {
        return array_map(JobError::fromRow(...), $this->store->all('SELECT * FROM job_errors WHERE job_id = ? ORDER BY id', [$jobId]));
    }
}
