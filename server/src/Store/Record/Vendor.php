<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;

/** A row of `vendors`: a packed `vendor/` tarball, shared by every code with the same key (D-BF-6). */
final readonly class Vendor
{
    public function __construct(
        public string $key,
        public string $sha256,
        public int $bytes,
        public \DateTimeImmutable $createdAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'vendors');

        return new self($r->string('key'), $r->string('sha256'), $r->int('bytes'), $r->time('created_at'));
    }
}
