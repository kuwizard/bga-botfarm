<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;

/** A row of `codes`: one snapshot of a project's repo. The bundle fields are set once packed (C2). */
final readonly class Code
{
    public function __construct(
        public int $id,
        public int $projectId,
        public string $code,
        public string $commitSha,
        public string $treeSha,
        public ?string $srcSha256,
        public ?int $srcBytes,
        public ?string $vendorKey,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'codes');

        return new self(
            $r->int('id'),
            $r->int('project_id'),
            $r->string('code'),
            $r->string('commit_sha'),
            $r->string('tree_sha'),
            $r->stringOrNull('src_sha256'),
            $r->intOrNull('src_bytes'),
            $r->stringOrNull('vendor_key'),
            $r->time('created_at'),
        );
    }
}
