<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workers;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\ResultsRequest;

/**
 * The results not yet taken by the server, oldest first. In memory: E6 adds the spool on disk.
 */
final class Outbox
{
    /** A request stays about this small: failure texts are long */
    public const int MAX_BYTES = 4 * 1024 * 1024;

    /** @var list<JobResult> */
    private array $results = [];

    public function add(JobResult $result): void
    {
        $this->results[] = $result;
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
    }
}
