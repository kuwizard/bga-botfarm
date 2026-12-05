<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Event;

/** `events`, from agents' heartbeats and from the server itself. */
final class Events
{
    public function __construct(private readonly Store $store)
    {
    }

    public function add(?int $clientId, ?string $runId, EventLevel $level, string $kind, string $text, \DateTimeImmutable $at): int
    {
        return $this->store->insert(
            'INSERT INTO events (client_id, run_id, level, kind, text, at) VALUES (?, ?, ?, ?, ?, ?)',
            [$clientId, $runId, $level->value, $kind, $text, Time::format($at)],
        );
    }

    /** @return list<Event> newest first, optionally of one client and/or one run */
    public function recent(int $limit, ?int $clientId = null, ?string $runId = null): array
    {
        $where = [];
        $params = [];
        if ($clientId !== null) {
            $where[] = 'client_id = ?';
            $params[] = $clientId;
        }
        if ($runId !== null) {
            $where[] = 'run_id = ?';
            $params[] = $runId;
        }
        $params[] = $limit;
        $sql = 'SELECT * FROM events' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY id DESC LIMIT ?';

        return array_map(Event::fromRow(...), $this->store->all($sql, $params));
    }

    /**
     * The latest event of a client with one of these kinds, e.g. whether its last word on being
     * lost was `client_lost` or `client_back`.
     *
     * @param non-empty-list<string> $kinds
     */
    public function lastOfKinds(int $clientId, array $kinds): ?Event
    {
        $row = $this->store->one(
            'SELECT * FROM events WHERE client_id = ? AND kind IN (' . Store::placeholders(count($kinds)) . ') ORDER BY id DESC LIMIT 1',
            [$clientId, ...$kinds],
        );

        return $row === null ? null : Event::fromRow($row);
    }

    /** @return int how many were deleted */
    public function pruneBefore(\DateTimeImmutable $before): int
    {
        return $this->store->execute('DELETE FROM events WHERE at < ?', [Time::format($before)]);
    }
}
