<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Store\Row;

/** A row of `duplicates`: a second result for a job that was already done (§4.4). */
final readonly class Duplicate
{
    /** @param ?array<string, mixed> $entry */
    public function __construct(
        public int $id,
        public int $jobId,
        public int $clientId,
        public ?ResultStatus $status,
        public ?array $entry,
        public bool $differs,
        public \DateTimeImmutable $receivedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'duplicates');

        return new self(
            $r->int('id'),
            $r->int('job_id'),
            $r->int('client_id'),
            $r->enumOrNull('status', ResultStatus::class),
            $r->objectOrNull('entry'),
            $r->bool('differs'),
            $r->time('received_at'),
        );
    }
}
