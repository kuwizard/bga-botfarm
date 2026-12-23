<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Row;

/** A row of `clusters`. */
final readonly class Cluster
{
    /** @param list<ClusterLink> $links */
    public function __construct(
        public int $id,
        public int $projectId,
        public ?string $signature,
        public string $title,
        public ClusterStatus $status,
        public ?string $fixedInCommit,
        public ?\DateTimeImmutable $fixedAt,
        public ?int $mergedInto,
        public ?\DateTimeImmutable $firstSeen,
        public ?\DateTimeImmutable $lastSeen,
        public int $count,
        public array $links,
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
            $r->timeOrNull('fixed_at'),
            $r->intOrNull('merged_into'),
            $r->timeOrNull('first_seen'),
            $r->timeOrNull('last_seen'),
            $r->int('count'),
            array_map(ClusterLink::fromJson(...), $r->listOrNull('links') ?? []),
        );
    }
}
