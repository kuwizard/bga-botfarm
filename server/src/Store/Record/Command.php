<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;

/** A row of `commands`: one command for one client, riding back on its heartbeat reply. */
final readonly class Command
{
    /**
     * @param string $kind text, not an enum: §4.8 lets an agent ack a kind it doesn't know
     * @param ?array<string, mixed> $args
     */
    public function __construct(
        public int $id,
        public int $clientId,
        public string $kind,
        public ?array $args,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $sentAt,
        public ?\DateTimeImmutable $ackedAt,
        public ?string $outcome,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'commands');

        return new self(
            $r->int('id'),
            $r->int('client_id'),
            $r->string('kind'),
            $r->objectOrNull('args'),
            $r->time('created_at'),
            $r->timeOrNull('sent_at'),
            $r->timeOrNull('acked_at'),
            $r->stringOrNull('outcome'),
        );
    }
}
