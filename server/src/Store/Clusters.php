<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Cluster;

/** `clusters` and `signatures`, which says which cluster a project's signature goes to. The rules are `Failures\Clusterer`'s. */
final class Clusters
{
    public function __construct(private readonly Store $store)
    {
    }

    public function add(int $projectId, string $signature, string $title): int
    {
        return $this->store->insert('INSERT INTO clusters (project_id, signature, title) VALUES (?, ?, ?)', [$projectId, $signature, $title]);
    }

    public function get(int $id): ?Cluster
    {
        $row = $this->store->one('SELECT * FROM clusters WHERE id = ?', [$id]);

        return $row === null ? null : Cluster::fromRow($row);
    }

    /** The cluster itself, or the one it was merged into, however many merges ago. */
    public function resolve(int $id): Cluster
    {
        $seen = [];
        while (true) {
            $cluster = $this->get($id) ?? throw new StoreException("No cluster {$id}");
            if ($cluster->mergedInto === null) {
                return $cluster;
            }
            $seen[$id] = true;
            $id = $cluster->mergedInto;
            if (isset($seen[$id])) {
                throw new StoreException("Cluster {$id} is merged into itself");
            }
        }
    }

    /** The cluster a signature's failures go to, merges followed; null for a signature never seen in the project. */
    public function bySignature(int $projectId, string $signature): ?Cluster
    {
        $id = $this->store->value('SELECT cluster_id FROM signatures WHERE project_id = ? AND signature = ?', [$projectId, $signature]);

        return is_int($id) ? $this->resolve($id) : null;
    }

    public function setSignature(int $projectId, string $signature, int $clusterId): void
    {
        $this->store->execute(
            'INSERT INTO signatures (project_id, signature, cluster_id) VALUES (?, ?, ?)
             ON CONFLICT(project_id, signature) DO UPDATE SET cluster_id = excluded.cluster_id',
            [$projectId, $signature, $clusterId],
        );
    }

    /** Counts one more failure. An import brings old ones, so either end can move. */
    public function addFailure(int $id, \DateTimeImmutable $at): void
    {
        $time = Time::format($at);
        $this->store->execute(
            'UPDATE clusters SET count = count + 1, first_seen = MIN(COALESCE(first_seen, ?), ?), last_seen = MAX(COALESCE(last_seen, ?), ?) WHERE id = ?',
            [$time, $time, $time, $time, $id],
        );
    }

    public function setStatus(int $id, ClusterStatus $status): void
    {
        $this->store->execute('UPDATE clusters SET status = ? WHERE id = ?', [$status->value, $id]);
    }

    public function merge(int $from, int $into): void
    {
        $this->store->execute('UPDATE clusters SET merged_into = ? WHERE id = ?', [$into, $from]);
    }

    /** Whether someone worked on it: a status set, a note, or another cluster merged into it. */
    public function isTriaged(Cluster $cluster): bool
    {
        return $cluster->status !== ClusterStatus::New || $this->store->value(
            'SELECT EXISTS (SELECT 1 FROM cluster_notes WHERE cluster_id = ?) OR EXISTS (SELECT 1 FROM clusters WHERE merged_into = ?)',
            [$cluster->id, $cluster->id],
        ) === 1;
    }

    /** Counts a project's clusters again from their failures. */
    public function recount(int $projectId): void
    {
        $this->store->execute(
            'UPDATE clusters SET count = (SELECT COUNT(*) FROM failures f WHERE f.cluster_id = clusters.id),
                                 first_seen = (SELECT MIN(f.at) FROM failures f WHERE f.cluster_id = clusters.id),
                                 last_seen = (SELECT MAX(f.at) FROM failures f WHERE f.cluster_id = clusters.id)
             WHERE project_id = ?',
            [$projectId],
        );
    }

    /**
     * The clusters some runs' failures fell into, the biggest first.
     *
     * @param list<string> $runIds
     * @return array<string, list<array{id: int, title: string, status: string, count: int}>> by run id; `count` is the run's own
     */
    public function ofRuns(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }
        $byRun = [];
        foreach ($this->store->all(
            'SELECT j.run_id, c.id, c.title, c.status, COUNT(*) AS n
             FROM failures f JOIN jobs j ON j.id = f.job_id JOIN clusters c ON c.id = f.cluster_id
             WHERE j.run_id IN (' . Store::placeholders(count($runIds)) . ') GROUP BY j.run_id, c.id ORDER BY n DESC, c.id',
            $runIds,
        ) as $row) {
            $row = new Row($row, 'clusters');
            $byRun[$row->string('run_id')][] = [
                'id' => $row->int('id'), 'title' => $row->string('title'), 'status' => $row->string('status'), 'count' => $row->int('n'),
            ];
        }

        return $byRun;
    }

    /**
     * Clusters that got failures from `$since` on, the most first.
     *
     * @return list<array{id: int, project: string, title: string, status: string, count: int, new: int, last_seen: string}>
     */
    public function withNewFailures(\DateTimeImmutable $since, int $limit): array
    {
        return array_map(static function (array $row): array {
            $row = new Row($row, 'clusters');

            return [
                'id' => $row->int('id'), 'project' => $row->string('project'), 'title' => $row->string('title'), 'status' => $row->string('status'),
                'count' => $row->int('count'), 'new' => $row->int('new'), 'last_seen' => $row->string('last_at'),
            ];
        }, $this->store->all(
            'SELECT c.id, p.name AS project, c.title, c.status, c.count, COUNT(*) AS new, MAX(f.at) AS last_at
             FROM clusters c JOIN failures f ON f.cluster_id = c.id JOIN projects p ON p.id = c.project_id
             WHERE f.at >= ? GROUP BY c.id ORDER BY new DESC, c.id LIMIT ?',
            [Time::format($since), $limit],
        ));
    }

    /** The newest cluster's id, 0 when there is none. */
    public function maxId(): int
    {
        $id = $this->store->value('SELECT MAX(id) FROM clusters');

        return is_int($id) ? $id : 0;
    }

    /** @return list<array{id: int, project: string, title: string}> clusters made after `$id`, oldest first */
    public function createdAfter(int $id): array
    {
        return array_map(static function (array $row): array {
            $row = new Row($row, 'clusters');

            return ['id' => $row->int('id'), 'project' => $row->string('project'), 'title' => $row->string('title')];
        }, $this->store->all(
            'SELECT c.id, p.name AS project, c.title FROM clusters c JOIN projects p ON p.id = c.project_id WHERE c.id > ? ORDER BY c.id',
            [$id],
        ));
    }
}
