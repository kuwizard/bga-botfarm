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
        foreach ($this->store->each(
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

    /**
     * A run's games as their results tell them, in the order the export wrote them to `runs.jsonl`, the
     * ones still to be exported last. One at a time: a run can have 25,000.
     *
     * @return \Generator<int, array{entry: ?array<string, mixed>, duration_ms: ?int}>
     */
    public function ofRun(string $runId): \Generator
    {
        foreach ($this->store->each(
            'SELECT r.entry, r.duration_ms FROM jobs j JOIN results r ON r.job_id = j.id WHERE j.run_id = ?
             ORDER BY r.exported_at IS NULL, r.exported_at, r.job_id',
            [$runId],
        ) as $row) {
            $row = new Row($row, 'results');
            yield ['entry' => $row->objectOrNull('entry'), 'duration_ms' => $row->intOrNull('duration_ms')];
        }
    }

    /**
     * What each client did in a run ({@see IMPORTED_CLIENT} for games played before the farm).
     *
     * @return array<int, array{games: int, mean_ms: ?float, peak_rss_mb: ?float, first: ?\DateTimeImmutable, last: ?\DateTimeImmutable}>
     *         by client id; `first` is when its first game was handed out, `last` when its last one ended
     */
    public function clientStats(string $runId): array
    {
        $stats = [];
        foreach ($this->store->all(
            'SELECT r.client_id, COUNT(*) AS games, AVG(r.duration_ms) AS mean_ms, MAX(r.rss_mb) AS peak_rss_mb,
                    MIN(j.started_at) AS first, MAX(j.finished_at) AS last
             FROM jobs j JOIN results r ON r.job_id = j.id WHERE j.run_id = ? GROUP BY r.client_id ORDER BY r.client_id',
            [$runId],
        ) as $row) {
            $row = new Row($row, 'results');
            $stats[$row->int('client_id')] = [
                'games' => $row->int('games'), 'mean_ms' => $row->floatOrNull('mean_ms'), 'peak_rss_mb' => $row->floatOrNull('peak_rss_mb'),
                'first' => $row->timeOrNull('first'), 'last' => $row->timeOrNull('last'),
            ];
        }

        return $stats;
    }

    /** @return array<int, int> a run's results received per client id from `$since` on; clients with none are left out */
    public function clientCountsSince(string $runId, \DateTimeImmutable $since): array
    {
        $counts = [];
        foreach ($this->store->all(
            'SELECT r.client_id, COUNT(*) AS n FROM results r JOIN jobs j ON j.id = r.job_id
             WHERE r.received_at >= ? AND j.run_id = ? GROUP BY r.client_id',
            [Time::format($since), $runId],
        ) as $row) {
            $row = new Row($row, 'results');
            $counts[$row->int('client_id')] = $row->int('n');
        }

        return $counts;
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

    /** @return array<int, int> a run's job errors per client id; clients with none are left out */
    public function errorCounts(string $runId): array
    {
        $counts = [];
        foreach ($this->store->all(
            'SELECT e.client_id, COUNT(*) AS n FROM job_errors e JOIN jobs j ON j.id = e.job_id WHERE j.run_id = ? GROUP BY e.client_id ORDER BY e.client_id',
            [$runId],
        ) as $row) {
            $row = new Row($row, 'job_errors');
            $counts[$row->int('client_id')] = $row->int('n');
        }

        return $counts;
    }

    /** @return list<array{error: JobError, name: string}> a run's job errors with the game's name, newest first */
    public function errorsOfRun(string $runId, int $limit): array
    {
        return array_map(
            static fn(array $row): array => ['error' => JobError::fromRow($row), 'name' => (new Row($row, 'jobs'))->string('name')],
            $this->store->all(
                'SELECT e.*, j.name FROM job_errors e JOIN jobs j ON j.id = e.job_id WHERE j.run_id = ? ORDER BY e.id DESC LIMIT ?',
                [$runId, $limit],
            ),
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

    /** How many of a client's latest timed games are looked at, and how many of the project's among them count */
    public const int TIMED_LOOKBACK = 5000;
    public const int TIMED_GAMES = 100;

    /** How long the client's latest games of the project took on average, in ms; null when it has none lately. */
    public function averageDurationMs(int $clientId, int $projectId): ?float
    {
        $row = $this->store->one(
            'SELECT AVG(duration_ms) AS ms FROM (
                 SELECT t.duration_ms FROM (
                     SELECT job_id, duration_ms, received_at FROM results
                     WHERE client_id = ? AND duration_ms IS NOT NULL ORDER BY received_at DESC LIMIT ' . self::TIMED_LOOKBACK . '
                 ) t
                 JOIN jobs j ON j.id = t.job_id JOIN runs r ON r.id = j.run_id
                 WHERE r.project_id = ? AND t.duration_ms > 0 ORDER BY t.received_at DESC LIMIT ' . self::TIMED_GAMES . '
             )',
            [$clientId, $projectId],
        );
        $ms = $row['ms'] ?? null;

        return is_int($ms) || is_float($ms) ? (float) $ms : null;
    }
}
