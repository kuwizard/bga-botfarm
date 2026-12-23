<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\ClusterNote;

/** `cluster_notes`: Markdown. A note is never changed: a correction is another note, and one that shouldn't be there is deleted. */
final class ClusterNotes
{
    public function __construct(private readonly Store $store)
    {
    }

    public function add(int $clusterId, NoteAuthor $author, string $body, \DateTimeImmutable $at): int
    {
        return $this->store->insert(
            'INSERT INTO cluster_notes (cluster_id, author, body, at) VALUES (?, ?, ?, ?)',
            [$clusterId, $author->value, $body, Time::format($at)],
        );
    }

    /**
     * @param non-empty-list<int> $clusterIds a cluster and those merged into it ({@see Clusters::family()})
     * @return list<ClusterNote> the latest first
     */
    public function of(array $clusterIds): array
    {
        return array_map(ClusterNote::fromRow(...), $this->store->all(
            'SELECT * FROM cluster_notes WHERE cluster_id IN (' . Store::placeholders(count($clusterIds)) . ') ORDER BY at DESC, id DESC',
            $clusterIds,
        ));
    }

    /** @return bool whether one of these clusters had such a note */
    public function delete(int $id, int ...$clusterIds): bool
    {
        return $this->store->execute(
            'DELETE FROM cluster_notes WHERE id = ? AND cluster_id IN (' . Store::placeholders(count($clusterIds)) . ')',
            [$id, ...array_values($clusterIds)],
        ) > 0;
    }

    /**
     * What changes with every note added or deleted, for an ETag. Not the newest id alone: SQLite gives a deleted
     * newest note's id to the next one.
     *
     * @return list<array<string, mixed>>
     */
    public function marks(): array
    {
        return $this->store->all('SELECT id, at, length(body) AS length FROM cluster_notes ORDER BY id');
    }
}
