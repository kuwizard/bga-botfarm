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

    /**
     * @param list<EventLevel> $levels empty = any
     * @return list<Event> newest first, optionally of one client and/or one run
     */
    public function recent(int $limit, ?int $clientId = null, ?string $runId = null, array $levels = []): array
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
        if ($levels !== []) {
            $where[] = 'level IN (' . Store::placeholders(count($levels)) . ')';
            array_push($params, ...array_map(static fn(EventLevel $l): string => $l->value, $levels));
        }
        $params[] = $limit;
        $sql = 'SELECT * FROM events' . ($where === [] ? '' : ' WHERE ' . implode(' AND ', $where)) . ' ORDER BY id DESC LIMIT ?';

        return array_map(Event::fromRow(...), $this->store->all($sql, $params));
    }

    /** @param list<EventLevel> $levels empty = any */
    public function last(int $clientId, array $levels = []): ?Event
    {
        $where = $levels === [] ? '' : ' AND level IN (' . Store::placeholders(count($levels)) . ')';
        $row = $this->store->one(
            "SELECT * FROM events WHERE client_id = ?{$where} ORDER BY id DESC LIMIT 1",
            [$clientId, ...array_map(static fn(EventLevel $l): string => $l->value, $levels)],
        );

        return $row === null ? null : Event::fromRow($row);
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

    public function exists(string $kind, string $text): bool
    {
        return $this->store->value('SELECT 1 FROM events WHERE kind = ? AND text = ? LIMIT 1', [$kind, $text]) !== null;
    }

    /** The newest event's id, 0 when there is none. */
    public function maxId(): int
    {
        $id = $this->store->value('SELECT MAX(id) FROM events');

        return is_int($id) ? $id : 0;
    }

    /**
     * @param non-empty-list<string> $kinds
     * @return list<Event> the events of these kinds with `$after` < id <= `$upTo`, oldest first
     */
    public function between(int $after, int $upTo, array $kinds): array
    {
        return array_map(Event::fromRow(...), $this->store->all(
            'SELECT * FROM events WHERE id > ? AND id <= ? AND kind IN (' . Store::placeholders(count($kinds)) . ') ORDER BY id',
            [$after, $upTo, ...$kinds],
        ));
    }

    /** @return int how many were deleted */
    public function pruneBefore(\DateTimeImmutable $before): int
    {
        return $this->store->execute('DELETE FROM events WHERE at < ?', [Time::format($before)]);
    }
}
