<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;

/** A row of `enroll_tokens`. */
final readonly class EnrollToken
{
    public function __construct(
        public string $tokenHash,
        public \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $expiresAt,
        public ?int $usedBy,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'enroll_tokens');

        return new self($r->string('token_hash'), $r->time('created_at'), $r->time('expires_at'), $r->intOrNull('used_by'));
    }
}
