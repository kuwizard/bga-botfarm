<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Row;

/** A row of `clusters`. Its `links` are G2's. */
final readonly class Cluster
{
    public function __construct(
        public int $id,
        public int $projectId,
        public ?string $signature,
        public string $title,
        public ClusterStatus $status,
        public ?string $fixedInCommit,
        public ?int $mergedInto,
        public ?\DateTimeImmutable $firstSeen,
        public ?\DateTimeImmutable $lastSeen,
        public int $count,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'clusters');

        return new self(
            $r->int('id'),
            $r->int('project_id'),
            $r->stringOrNull('signature'),
            $r->string('title'),
            ClusterStatus::from($r->string('status')),
            $r->stringOrNull('fixed_in_commit'),
            $r->intOrNull('merged_into'),
            $r->timeOrNull('first_seen'),
            $r->timeOrNull('last_seen'),
            $r->int('count'),
        );
    }
}
