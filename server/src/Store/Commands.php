<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Command;

/** `commands`. When to redeliver is B3's rule; this only takes the cut-off time. */
final class Commands
{
    public function __construct(private readonly Store $store)
    {
    }

    /** @param ?array<string, mixed> $args */
    public function add(int $clientId, string $kind, ?array $args, \DateTimeImmutable $at): int
    {
        return $this->store->insert(
            'INSERT INTO commands (client_id, kind, args, created_at) VALUES (?, ?, ?, ?)',
            [$clientId, $kind, $args === null ? null : Store::jsonObject($args, "{$kind} args"), Time::format($at)],
        );
    }

    public function get(int $id): ?Command
    {
        $row = $this->store->one('SELECT * FROM commands WHERE id = ?', [$id]);

        return $row === null ? null : Command::fromRow($row);
    }

    /**
     * Unacked commands never sent, or last sent before `$resendBefore`.
     *
     * @return list<Command> oldest first
     */
    public function due(int $clientId, \DateTimeImmutable $resendBefore): array
    {
        return array_map(Command::fromRow(...), $this->store->all(
            'SELECT * FROM commands WHERE client_id = ? AND acked_at IS NULL AND (sent_at IS NULL OR sent_at < ?) ORDER BY id',
            [$clientId, Time::format($resendBefore)],
        ));
    }

    /** @param list<int> $ids */
    public function markSent(array $ids, \DateTimeImmutable $at): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->store->execute(
            'UPDATE commands SET sent_at = ? WHERE id IN (' . Store::placeholders(count($ids)) . ')',
            [Time::format($at), ...$ids],
        );
    }

    /** @return int 1 when acked now; 0 when unknown, another client's, or already acked */
    public function ack(int $clientId, int $id, string $outcome, \DateTimeImmutable $at): int
    {
        return $this->store->execute(
            'UPDATE commands SET acked_at = ?, outcome = ? WHERE id = ? AND client_id = ? AND acked_at IS NULL',
            [Time::format($at), $outcome, $id, $clientId],
        );
    }

    public function lastOfKind(int $clientId, string $kind): ?Command
    {
        $row = $this->store->one('SELECT * FROM commands WHERE client_id = ? AND kind = ? ORDER BY id DESC LIMIT 1', [$clientId, $kind]);

        return $row === null ? null : Command::fromRow($row);
    }

    /** @return list<Command> newest first */
    public function recent(int $clientId, int $limit): array
    {
        return array_map(Command::fromRow(...), $this->store->all(
            'SELECT * FROM commands WHERE client_id = ? ORDER BY id DESC LIMIT ?',
            [$clientId, $limit],
        ));
    }
}
