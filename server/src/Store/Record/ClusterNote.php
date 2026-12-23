<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\NoteAuthor;
use Botfarm\Server\Store\Row;

/** A row of `cluster_notes`. */
final readonly class ClusterNote
{
    public function __construct(
        public int $id,
        public int $clusterId,
        public NoteAuthor $author,
        public string $body,
        public \DateTimeImmutable $at,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'cluster_notes');

        return new self($r->int('id'), $r->int('cluster_id'), $r->enum('author', NoteAuthor::class), $r->string('body'), $r->time('at'));
    }
}
