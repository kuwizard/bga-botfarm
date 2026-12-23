<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Run;

/** `runs`. Its jobs are in {@see Jobs}; status rules are `Scheduler\RunLifecycle`'s. */
final class Runs
{
    public function __construct(private readonly Store $store)
    {
    }

    /**
     * @param array<string, string> $env
     * @param ?list<string> $clients client names; null = any
     */
    public function create(
        string $id,
        int $projectId,
        int $codeId,
        string $seeds,
        int $total,
        \DateTimeImmutable $createdAt,
        RunStatus $status = RunStatus::Queued,
        int $priority = 0,
        float $weight = 1.0,
        array $env = [],
        ?string $onlyFilter = null,
        ?array $clients = null,
        ?float $offlineHours = null,
        ?string $origin = null,
        ?string $note = null,
    ): void {
        $this->store->execute(
            'INSERT INTO runs (id, project_id, code_id, status, priority, weight, seeds, env, only_filter, clients,
                               offline_hours, origin, total, created_at, note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $id, $projectId, $codeId, $status->value, $priority, $weight, $seeds,
                Store::jsonObject($env, 'run env'), $onlyFilter,
                $clients === null ? null : Json::encode($clients, 'run clients'),
                $offlineHours, $origin, $total, Time::format($createdAt), $note,
            ],
        );
    }

    public function get(string $id): ?Run
    {
        $row = $this->store->one('SELECT * FROM runs WHERE id = ?', [$id]);

        return $row === null ? null : Run::fromRow($row);
    }

    /**
     * @param list<RunStatus> $statuses empty = all
     * @return list<Run> newest first
     */
    public function all(array $statuses = []): array
    {
        $where = $statuses === [] ? '' : 'WHERE status IN (' . Store::placeholders(count($statuses)) . ')';
        $rows = $this->store->all(
            "SELECT * FROM runs {$where} ORDER BY created_at DESC, id DESC",
            array_map(static fn(RunStatus $s): string => $s->value, $statuses),
        );

        return array_map(Run::fromRow(...), $rows);
    }

    /**
     * The replays of some clusters (G4).
     *
     * @param non-empty-list<int> $clusterIds
     * @return list<Run> newest first
     */
    public function replaysOf(array $clusterIds): array
    {
        return array_map(Run::fromRow(...), $this->store->all(
            'SELECT * FROM runs WHERE origin IN (' . Store::placeholders(count($clusterIds)) . ') ORDER BY created_at DESC, id DESC',
            array_map(static fn(int $id): string => Run::REPLAY . $id, $clusterIds),
        ));
    }

    public function setStatus(string $id, RunStatus $status): void
    {
        $this->store->execute('UPDATE runs SET status = ? WHERE id = ?', [$status->value, $id]);
    }

    /** Sets `started_at` the first time only. */
    public function markStarted(string $id, \DateTimeImmutable $at): void
    {
        $this->store->execute('UPDATE runs SET started_at = COALESCE(started_at, ?) WHERE id = ?', [Time::format($at), $id]);
    }

    public function markFinished(string $id, ?\DateTimeImmutable $at): void
    {
        $this->store->execute('UPDATE runs SET finished_at = ? WHERE id = ?', [$at === null ? null : Time::format($at), $id]);
    }

    /** What an import changes when it adds games to a run it made before. */
    public function setGames(string $id, string $seeds, int $total, ?\DateTimeImmutable $startedAt, ?\DateTimeImmutable $finishedAt): void
    {
        $this->store->execute(
            'UPDATE runs SET seeds = ?, total = ?, started_at = ?, finished_at = ? WHERE id = ?',
            [$seeds, $total, $startedAt === null ? null : Time::format($startedAt), $finishedAt === null ? null : Time::format($finishedAt), $id],
        );
    }

    public function setPriority(string $id, int $priority): void
    {
        $this->store->execute('UPDATE runs SET priority = ? WHERE id = ?', [$priority, $id]);
    }

    /** @param ?list<string> $clients client names; null = any */
    public function setClients(string $id, ?array $clients): void
    {
        $this->store->execute('UPDATE runs SET clients = ? WHERE id = ?', [$clients === null ? null : Json::encode($clients, 'run clients'), $id]);
    }

    /** @return list<Run> the runs that ended last, newest end first */
    public function recentlyFinished(int $limit): array
    {
        return array_map(Run::fromRow(...), $this->store->all(
            "SELECT * FROM runs WHERE status IN ('done', 'stopped') ORDER BY finished_at DESC, id DESC LIMIT ?",
            [$limit],
        ));
    }

    public function setNote(string $id, ?string $note): void
    {
        $this->store->execute('UPDATE runs SET note = ? WHERE id = ?', [$note, $id]);
    }

    /** The code of a project's newest run, which is what "current" means to the failure pages; null before its first run. */
    public function latestCode(int $projectId): ?string
    {
        $code = $this->store->value(
            'SELECT c.code FROM runs r JOIN codes c ON c.id = r.code_id WHERE r.project_id = ? ORDER BY r.created_at DESC, r.id DESC LIMIT 1',
            [$projectId],
        );

        return is_string($code) ? $code : null;
    }

    /**
     * The codes of a project's newest runs, for the bundles worth keeping (C2).
     *
     * @return list<int> code ids, each once
     */
    public function recentCodeIds(int $projectId, int $runs): array
    {
        $rows = $this->store->all(
            'SELECT DISTINCT code_id FROM (SELECT code_id FROM runs WHERE project_id = ? ORDER BY created_at DESC, id DESC LIMIT ?)',
            [$projectId, $runs],
        );

        return array_map(static fn(array $row): int => (int) $row['code_id'], $rows);
    }

    /**
     * The project's runs that still have games to play (or are being stopped): `--replace` stops them.
     *
     * @return list<string> run ids, oldest first
     */
    public function activeIds(int $projectId): array
    {
        /** @var list<string> */
        return array_column(
            $this->store->all(
                "SELECT id FROM runs WHERE project_id = ? AND status IN ('queued', 'running', 'paused') ORDER BY created_at, id",
                [$projectId],
            ),
            'id',
        );
    }
}
