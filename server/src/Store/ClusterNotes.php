<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\ClusterNote;

/** `cluster_notes`: Markdown, append-only. A correction is another note, so nothing here changes or deletes one. */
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
}
