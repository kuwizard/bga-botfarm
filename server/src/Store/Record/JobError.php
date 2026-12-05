<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Server\Store\Row;

/**
 * A row of `job_errors`: a crash, timeout, memory kill or setup error. These are never
 * `failures`, so they never pollute the clusters (PLAN.md §13.4).
 */
final readonly class JobError
{
    public function __construct(
        public int $id,
        public int $jobId,
        public int $clientId,
        public ?int $attempt,
        public ErrorKind $kind,
        public ?string $text,
        public \DateTimeImmutable $at,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'job_errors');

        return new self(
            $r->int('id'),
            $r->int('job_id'),
            $r->int('client_id'),
            $r->intOrNull('attempt'),
            $r->enum('kind', ErrorKind::class),
            $r->stringOrNull('text'),
            $r->time('at'),
        );
    }
}
