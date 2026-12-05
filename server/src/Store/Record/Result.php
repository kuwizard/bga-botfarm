<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Store\Row;

/** A row of `results`: the accepted result of a job (the first one; later ones are duplicates). */
final readonly class Result
{
    /** @param ?array<string, mixed> $entry today's runs.jsonl fields, as the kit wrote them */
    public function __construct(
        public int $jobId,
        public int $clientId,
        public ResultStatus $status,
        public ?array $entry,
        public ?int $durationMs,
        public ?float $peakMb,
        public ?float $rssMb,
        public ?int $failureId,
        public \DateTimeImmutable $receivedAt,
        public ?\DateTimeImmutable $exportedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'results');

        return new self(
            $r->int('job_id'),
            $r->int('client_id'),
            $r->enum('status', ResultStatus::class),
            $r->objectOrNull('entry'),
            $r->intOrNull('duration_ms'),
            $r->floatOrNull('peak_mb'),
            $r->floatOrNull('rss_mb'),
            $r->intOrNull('failure_id'),
            $r->time('received_at'),
            $r->timeOrNull('exported_at'),
        );
    }
}
