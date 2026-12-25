<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workers;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Common\Protocol\ResultsRequest;

/**
 * The results not yet taken by the server, oldest first, persisted to disk when configured.
 */
final class Outbox
{
    /** A request stays about this small: failure texts are long */
    public const int MAX_BYTES = 4 * 1024 * 1024;

    /** @var list<JobResult> */
    private array $results = [];
    private bool $corrupt = false;
    private bool $unavailable = false;

    public function __construct(private readonly ?string $spoolFile = null)
    {
        if ($spoolFile !== null && is_file($spoolFile)) {
            $this->restore($spoolFile);
        }
    }

    /**
     * A power cut can tear the last line. Only what can't be read is lost: the whole file is kept
     * aside for a look, and the good lines are written back.
     */
    private function restore(string $file): void
    {
        $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $this->corrupt = $lines === false;
        foreach ($lines === false ? [] : $lines as $line) {
            try {
                $this->results[] = JobResult::fromArray(Json::decodeObject($line), 'spool result');
            } catch (\JsonException | ProtocolException) {
                $this->corrupt = true;
            }
        }
        if (!$this->corrupt) {
            return;
        }
        $this->unavailable = !@rename($file, $file . '.corrupt.' . gmdate('YmdHis') . '.' . bin2hex(random_bytes(3)));
        $this->persist();
    }

    public function add(JobResult $result): void
    {
        $this->addAll([$result]);
    }

    /**
     * Many results in one write. Each write waits for the disk, about 50 ms on a hard disk: one per
     * job kept `msi` busy for 157 s with 1506 cancelled jobs, without a heartbeat (2026-12-25).
     *
     * @param list<JobResult> $results
     */
    public function addAll(array $results): void
    {
        if ($results === []) {
            return;
        }
        array_push($this->results, ...$results);
        $this->append($results);
    }

    public function count(): int
    {
        return count($this->results);
    }

    /** @return list<int> */
    public function jobIds(): array
    {
        return array_map(static fn(JobResult $r): int => $r->job, $this->results);
    }

    /**
     * The next request's results: up to `$max`, and about {@see MAX_BYTES} (always at least one).
     *
     * @return list<JobResult>
     */
    public function batch(int $max = ResultsRequest::MAX_RESULTS): array
    {
        $batch = [];
        $bytes = 0;
        foreach (array_slice($this->results, 0, $max) as $result) {
            $bytes += strlen(Json::encode($result->toArray(), "the result of job {$result->job}"));
            if ($batch !== [] && $bytes > self::MAX_BYTES) {
                break;
            }
            $batch[] = $result;
        }

        return $batch;
    }

    /** The server answered for the first `$count`. */
    public function drop(int $count): void
    {
        $this->results = array_slice($this->results, $count);
        $this->persist();
    }

    public function recoverableDataWasCorrupt(): bool
    {
        return $this->corrupt;
    }

    private function persist(): void
    {
        if ($this->spoolFile === null) {
            return;
        }
        if ($this->unavailable) {
            return;
        }
        $dir = dirname($this->spoolFile);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create result spool directory {$dir}");
        }
        $data = '';
        foreach ($this->results as $result) {
            $data .= Json::encode($result->toArray(), "the result of job {$result->job}") . "\n";
        }
        self::atomicReplace($this->spoolFile, $data);
    }

    /** @param list<JobResult> $results */
    private function append(array $results): void
    {
        if ($this->spoolFile === null || $this->unavailable) {
            return;
        }
        $dir = dirname($this->spoolFile);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create result spool directory {$dir}");
        }
        $stream = @fopen($this->spoolFile, 'ab');
        if ($stream === false) {
            throw new \RuntimeException("Cannot append result spool {$this->spoolFile}");
        }
        $lines = '';
        foreach ($results as $result) {
            $lines .= Json::encode($result->toArray(), "the result of job {$result->job}") . "\n";
        }
        $ok = flock($stream, LOCK_EX) && fwrite($stream, $lines) === strlen($lines) && fflush($stream)
            && (!function_exists('fsync') || fsync($stream));
        flock($stream, LOCK_UN);
        fclose($stream);
        if (!$ok) {
            throw new \RuntimeException("Cannot durably append result spool {$this->spoolFile}");
        }
    }

    private static function atomicReplace(string $file, string $contents): void
    {
        $tmp = $file . '.tmp';
        $stream = @fopen($tmp, 'wb');
        if ($stream === false) {
            throw new \RuntimeException("Cannot open result spool temp file {$tmp}");
        }
        $ok = fwrite($stream, $contents) === strlen($contents) && fflush($stream)
            && (!function_exists('fsync') || fsync($stream));
        fclose($stream);
        if (!$ok || !rename($tmp, $file)) {
            @unlink($tmp);
            throw new \RuntimeException("Cannot persist result spool {$file}");
        }
        @chmod($file, 0600);
    }
}
