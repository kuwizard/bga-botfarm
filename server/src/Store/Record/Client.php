<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;

/** A row of `clients`. */
final readonly class Client
{
    /**
     * @param array<string, mixed> $info what the agent reported at enroll and on each start
     * @param array<string, mixed> $settings max_workers, projects, paused, … (§4.3)
     * @param ?array<string, mixed> $lastHeartbeat the latest heartbeat body only
     */
    public function __construct(
        public int $id,
        public string $name,
        public ?string $location,
        public string $tokenHash,
        public array $info,
        public array $settings,
        public ?string $agentVersion,
        public ?\DateTimeImmutable $lastSeen,
        public ?array $lastHeartbeat,
        public \DateTimeImmutable $enrolledAt,
        public ?\DateTimeImmutable $retiredAt,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'clients');

        return new self(
            $r->int('id'),
            $r->string('name'),
            $r->stringOrNull('location'),
            $r->string('token_hash'),
            $r->object('info'),
            $r->object('settings'),
            $r->stringOrNull('agent_version'),
            $r->timeOrNull('last_seen'),
            $r->objectOrNull('last_heartbeat'),
            $r->time('enrolled_at'),
            $r->timeOrNull('retired_at'),
        );
    }
}
