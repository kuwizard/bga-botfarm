<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;

/** A row of `projects`. */
final readonly class Project
{
    /** @param array<string, mixed> $manifest the project's `botfarm.json`, decoded */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $title,
        public string $repoPath,
        public array $manifest,
        public \DateTimeImmutable $addedAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'projects');

        return new self(
            $r->int('id'),
            $r->string('name'),
            $r->stringOrNull('title'),
            $r->string('repo_path'),
            $r->object('manifest'),
            $r->time('added_at'),
        );
    }
}
