<?php

declare(strict_types=1);

namespace Botfarm\Kit;

/**
 * Appends a finished game to `BOTFARM_RESULTS`, one JSON line per game (PLAN.md §4.2):
 * `{"job", "status": "pass|fail", "entry", "failure", "peak_mb", "duration_ms"}`.
 */
final class FarmResults
{
    /** @var array<string, list<array{job: int, name: string, data: list<mixed>}>> the batch of each jobs file read so far */
    private static array $batches = [];

    /**
     * The batch of a jobs file, read once: the data provider and {@see jobFor()} both need it.
     *
     * @return list<array{job: int, name: string, data: list<mixed>}>
     * @throws KitException
     */
    public static function jobs(string $file): array
    {
        return self::$batches[$file] ??= JobFile::read($file);
    }

    /** Whether this process was started by the farm, so a game's result has to be recorded. */
    public static function enabled(): bool
    {
        return Env::get('BOTFARM_RESULTS') !== null;
    }

    /**
     * The job id of a game of the batch, by its data set name (`$this->dataName()` in a test): so the
     * test never has to carry the id. Null when there is no batch, or the game isn't in it.
     */
    public static function jobFor(string $dataSetName): ?int
    {
        $file = Env::get('BOTFARM_JOBS');
        if ($file === null) {
            return null;
        }
        foreach (self::jobs($file) as $job) {
            if ($job['name'] === $dataSetName) {
                return $job['job'];
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $entry today's `runs.jsonl` fields (opaque here)
     * @param ?array<string, mixed> $failure §4.6, required for a fail and null for a pass
     * @throws KitException
     */
    public static function record(int $job, string $status, array $entry, ?array $failure, float $peakMb, int $durationMs): void
    {
        $file = Env::get('BOTFARM_RESULTS');
        if ($file === null) {
            throw new KitException('BOTFARM_RESULTS is not set; check FarmResults::enabled() first');
        }
        if ($status !== 'pass' && $status !== 'fail') {
            throw new KitException("status \"{$status}\": expected pass or fail");
        }
        if (($status === 'fail') !== ($failure !== null)) {
            throw new KitException($failure === null ? 'a fail needs its failure' : 'a pass has no failure');
        }
        $line = json_encode([
            'job' => $job,
            'status' => $status,
            'entry' => $entry,
            'failure' => $failure,
            'peak_mb' => round($peakMb, 1),
            'duration_ms' => $durationMs,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        // One write under LOCK_EX: workers of one agent share nothing, but a retry must not tear a line
        if (file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX) === false) {
            throw new KitException("BOTFARM_RESULTS={$file}: cannot write");
        }
    }

    /** For tests: forget the batches read so far. */
    public static function forget(): void
    {
        self::$batches = [];
    }
}
