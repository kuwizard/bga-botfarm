<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;

/** `clusters`: only what the overview (F1) and the alerts (F5) read. G1 fills the table and adds the rest. */
final class Clusters
{
    public function __construct(private readonly Store $store)
    {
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
