<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;

/** A row of `releases`: one agent release tarball. */
final readonly class Release
{
    public function __construct(
        public string $version,
        public string $sha256,
        public int $bytes,
        public \DateTimeImmutable $createdAt,
        public ?string $note,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'releases');

        return new self($r->string('version'), $r->string('sha256'), $r->int('bytes'), $r->time('created_at'), $r->stringOrNull('note'));
    }
}
