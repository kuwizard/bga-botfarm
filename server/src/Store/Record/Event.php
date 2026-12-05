<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Server\Store\Row;

/** A row of `events`: from an agent's heartbeat, or the server's own (`client_lost`, …). */
final readonly class Event
{
    public function __construct(
        public int $id,
        public ?int $clientId,
        public ?string $runId,
        public EventLevel $level,
        public string $kind,
        public string $text,
        public \DateTimeImmutable $at,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'events');

        return new self(
            $r->int('id'),
            $r->intOrNull('client_id'),
            $r->stringOrNull('run_id'),
            $r->enum('level', EventLevel::class),
            $r->string('kind'),
            $r->string('text'),
            $r->time('at'),
        );
    }
}
