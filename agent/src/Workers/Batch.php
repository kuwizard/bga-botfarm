<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workers;

use Botfarm\Common\Protocol\LeasedJob;

/** A running worker and its games, for the {@see Pool}. */
final class Batch
{
    /** Bytes of the results file read so far (whole lines only) */
    public int $offset = 0;
    /** True once the agent decided to kill the worker: its end is then no crash */
    public bool $killed = false;
    /** When SIGKILL follows the SIGTERM */
    public int $killAt = 0;
    /** True when the memory guard killed it: every unfinished job gets a memory error */
    public bool $memoryKilled = false;
    /** The job whose time ran out */
    public ?int $timedOut = null;
    /** @var array<int, true> jobs a `cancel_jobs` named */
    public array $cancelled = [];

    /**
     * @param array<int, LeasedJob> $jobs those without a result yet, in the order they are played
     */
    public function __construct(
        public readonly string $id,
        public readonly string $run,
        public array $jobs,
        public readonly WorkerProcess $process,
        /** When the game being played now started: the worker's start, then each result */
        public int $since,
    ) {
    }

    /** The game being played now (PHPUnit takes the data sets in order); null when all have results. */
    public function current(): ?LeasedJob
    {
        $key = array_key_first($this->jobs);

        return $key === null ? null : $this->jobs[$key];
    }
}
