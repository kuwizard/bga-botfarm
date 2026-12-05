<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** One of a heartbeat's `running` jobs (§4.3). Strict. */
final readonly class RunningJob implements Dto
{
    public function __construct(
        public int $job,
        public int $pid,
        public float $rssMb,
        public string $startedAt,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'running', ['job', 'pid', 'rss_mb', 'started_at'], strict: true);

        return new static($r->int('job', min: 1), $r->int('pid', min: 1), $r->float('rss_mb'), $r->time('started_at'));
    }

    public function toArray(): array
    {
        return ['job' => $this->job, 'pid' => $this->pid, 'rss_mb' => $this->rssMb, 'started_at' => $this->startedAt];
    }
}
