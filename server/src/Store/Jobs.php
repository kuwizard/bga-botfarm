<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Job;

/** `jobs`: the games of each run. The lifecycle's rules (§4.4) are in `Botfarm\Server\Scheduler`. */
final class Jobs
{
    /** Rows per INSERT when a run is created (D-BF-2). */
    public const int INSERT_CHUNK = 500;

    public function __construct(private readonly Store $store)
    {
    }

    /**
     * Inserts a run's games as `pending`, in one transaction, {@see INSERT_CHUNK} rows per
     * statement. Ids follow the order given, so seed order is id order (§4.5 step 3).
     *
     * @param iterable<array{name: string, data: list<mixed>, seed: int, env?: ?array<string, string>}> $games `env` instead of the run's, if any
     * @return int how many were inserted
     */
    public function insertMany(string $runId, iterable $games): int
    {
        return $this->store->transaction(function (Store $store) use ($runId, $games): int {
            $count = 0;
            $chunk = [];
            foreach ($games as $game) {
                $chunk[] = $game;
                if (count($chunk) === self::INSERT_CHUNK) {
                    $count += $this->insertChunk($store, $runId, $chunk);
                    $chunk = [];
                }
            }
            if ($chunk !== []) {
                $count += $this->insertChunk($store, $runId, $chunk);
            }

            return $count;
        });
    }

    /** @param non-empty-list<array{name: string, data: list<mixed>, seed: int, env?: ?array<string, string>}> $chunk */
    private function insertChunk(Store $store, string $runId, array $chunk): int
    {
        $params = [];
        foreach ($chunk as $game) {
            $env = $game['env'] ?? null;
            array_push(
                $params, $runId, $game['name'], Json::encode($game['data'], "job data of {$game['name']}"), $game['seed'],
                $env === null ? null : Store::jsonObject($env, "job env of {$game['name']}"),
            );
        }
        $values = implode(', ', array_fill(0, count($chunk), "(?, ?, ?, ?, ?, 'pending')"));

        return $store->execute("INSERT INTO jobs (run_id, name, data, seed, env, state) VALUES {$values}", $params);
    }

    /**
     * A game that was played before the farm existed (C4 import): `done` at once, never leased.
     *
     * @param list<mixed> $data
     */
    public function addDone(string $runId, string $name, array $data, int $seed, \DateTimeImmutable $finishedAt): int
    {
        return $this->store->insert(
            "INSERT INTO jobs (run_id, name, data, seed, state, attempt, finished_at) VALUES (?, ?, ?, ?, 'done', 1, ?)",
            [$runId, $name, Json::encode($data, "job data of {$name}"), $seed, Time::format($finishedAt)],
        );
    }

    /**
     * What a run's games add up to: each seed once, how many games, when the first and the last
     * one finished.
     *
     * @return array{seeds: list<int>, total: int, first: ?string, last: ?string}
     */
    public function summary(string $runId): array
    {
        /** @var list<int> $seeds */
        $seeds = array_column($this->store->all('SELECT DISTINCT seed FROM jobs WHERE run_id = ? ORDER BY seed', [$runId]), 'seed');
        $row = new Row(
            $this->store->one('SELECT COUNT(*) AS total, MIN(finished_at) AS first, MAX(finished_at) AS last FROM jobs WHERE run_id = ?', [$runId]) ?? [],
            'jobs',
        );

        return ['seeds' => $seeds, 'total' => $row->int('total'), 'first' => $row->stringOrNull('first'), 'last' => $row->stringOrNull('last')];
    }

    /** @return list<array{name: string, data: list<mixed>, seed: int, env: ?array<string, string>}> a run's games as {@see insertMany()} takes them */
    public function games(string $runId): array
    {
        return array_map(static function (array $row): array {
            $job = Job::fromRow($row);

            return ['name' => $job->name, 'data' => $job->data, 'seed' => $job->seed, 'env' => $job->env];
        }, $this->store->all('SELECT * FROM jobs WHERE run_id = ? ORDER BY id', [$runId]));
    }

    public function get(int $id): ?Job
    {
        $row = $this->store->one('SELECT * FROM jobs WHERE id = ?', [$id]);

        return $row === null ? null : Job::fromRow($row);
    }

    /**
     * @param list<int> $ids
     * @return list<Job> by id; unknown ids are left out
     */
    public function byIds(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $rows = $this->store->all('SELECT * FROM jobs WHERE id IN (' . Store::placeholders(count($ids)) . ') ORDER BY id', $ids);

        return array_map(Job::fromRow(...), $rows);
    }

    /** @return list<int> the run's lowest pending ids */
    public function pendingIds(string $runId, int $limit): array
    {
        /** @var list<int> */
        return array_column(
            $this->store->all("SELECT id FROM jobs WHERE run_id = ? AND state = 'pending' ORDER BY id LIMIT ?", [$runId, $limit]),
            'id',
        );
    }

    public function pendingCount(string $runId): int
    {
        return (new Row($this->store->one("SELECT COUNT(*) AS n FROM jobs WHERE run_id = ? AND state = 'pending'", [$runId]) ?? [], 'jobs'))->int('n');
    }

    public function leasedCountForClient(string $runId, int $clientId): int
    {
        return (new Row($this->store->one("SELECT COUNT(*) AS n FROM jobs WHERE run_id = ? AND state = 'leased' AND client_id = ?", [$runId, $clientId]) ?? [], 'jobs'))->int('n');
    }

    public function pendingAndLeasedCount(string $runId): int
    {
        return (new Row($this->store->one("SELECT COUNT(*) AS n FROM jobs WHERE run_id = ? AND state IN ('pending', 'leased')", [$runId]) ?? [], 'jobs'))->int('n');
    }

    /**
     * Pending and leased budgets for a set of runs, in one query.
     * @param list<string> $runIds
     * @return array<string, array{pending: int, leased: int, client_leased: int}>
     */
    public function leaseBudgetCounts(array $runIds, int $clientId): array
    {
        if ($runIds === []) {
            return [];
        }
        $counts = [];
        foreach ($this->store->all(
            "SELECT run_id,
                    SUM(CASE WHEN state = 'pending' THEN 1 ELSE 0 END) AS pending,
                    SUM(CASE WHEN state = 'leased' THEN 1 ELSE 0 END) AS leased,
                    SUM(CASE WHEN state = 'leased' AND client_id = ? THEN 1 ELSE 0 END) AS client_leased
             FROM jobs WHERE run_id IN (" . Store::placeholders(count($runIds)) . ") AND state IN ('pending', 'leased') GROUP BY run_id",
            [$clientId, ...$runIds],
        ) as $row) {
            $row = new Row($row, 'jobs');
            $counts[$row->string('run_id')] = [
                'pending' => $row->int('pending'),
                'leased' => $row->int('leased'),
                'client_leased' => $row->int('client_leased'),
            ];
        }

        return $counts;
    }

    /**
     * The lease UPDATE of PLAN.md B4: only jobs still `pending` change, so the caller compares the
     * count with what it chose.
     *
     * @param list<int> $ids
     * @return int how many were leased
     */
    public function lease(array $ids, int $clientId, \DateTimeImmutable $leaseUntil, \DateTimeImmutable $startedAt): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->store->execute(
            "UPDATE jobs SET state = 'leased', client_id = ?, attempt = attempt + 1, lease_until = ?, started_at = ?
             WHERE id IN (" . Store::placeholders(count($ids)) . ") AND state = 'pending'",
            [$clientId, Time::format($leaseUntil), Time::format($startedAt), ...$ids],
        );
    }

    /**
     * Pushes `lease_until` for the jobs a client still holds (a heartbeat's `held`). Jobs no longer
     * leased to that client are left alone.
     *
     * @param list<int> $ids
     */
    public function extendLeases(int $clientId, array $ids, \DateTimeImmutable $until): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->store->execute(
            "UPDATE jobs SET lease_until = ? WHERE client_id = ? AND state = 'leased' AND id IN (" . Store::placeholders(count($ids)) . ')',
            [Time::format($until), $clientId, ...$ids],
        );
    }

    /**
     * Returns every job leased to the client to `pending` at once, `attempt` unchanged: the
     * client said goodbye on shutdown (§4.3), so none of them will be played there.
     *
     * @return list<int> the jobs released
     */
    public function releaseClient(int $clientId): array
    {
        /** @var list<int> $ids */
        $ids = array_column(
            $this->store->all("SELECT id FROM jobs WHERE client_id = ? AND state = 'leased' ORDER BY id", [$clientId]),
            'id',
        );
        $this->setState($ids, JobState::Pending);

        return $ids;
    }

    /** @return list<int> leased jobs whose lease ended before `$now` */
    public function expiredLeaseIds(\DateTimeImmutable $now): array
    {
        /** @var list<int> */
        return array_column(
            $this->store->all("SELECT id FROM jobs WHERE state = 'leased' AND lease_until < ? ORDER BY id", [Time::format($now)]),
            'id',
        );
    }

    /**
     * Sets the state and clears the lease. `client_id` and `attempt` stay: they say who held it
     * last and how often it was tried.
     *
     * @param list<int> $ids
     */
    public function setState(array $ids, JobState $state, ?\DateTimeImmutable $finishedAt = null): int
    {
        if ($ids === []) {
            return 0;
        }

        return $this->store->execute(
            'UPDATE jobs SET state = ?, lease_until = NULL, finished_at = ? WHERE id IN (' . Store::placeholders(count($ids)) . ')',
            [$state->value, $finishedAt === null ? null : Time::format($finishedAt), ...$ids],
        );
    }

    /**
     * Puts a job back in the queue, its lease cleared. A memory error doesn't count as an attempt
     * (§4.4), so `$countAttempt` false gives back the one its lease took.
     */
    public function requeue(int $id, bool $countAttempt): int
    {
        return $this->store->execute(
            "UPDATE jobs SET state = 'pending', lease_until = NULL, finished_at = NULL,
                             attempt = CASE WHEN ? THEN attempt ELSE MAX(attempt - 1, 0) END
             WHERE id = ?",
            [$countAttempt, $id],
        );
    }

    /**
     * @param list<string> $runIds
     * @return array<string, int> jobs leased right now per run; runs with none are left out
     */
    public function leasedCounts(array $runIds): array
    {
        if ($runIds === []) {
            return [];
        }
        $counts = [];
        $rows = $this->store->all(
            "SELECT run_id, COUNT(*) AS n FROM jobs WHERE state = 'leased' AND run_id IN (" . Store::placeholders(count($runIds)) . ') GROUP BY run_id',
            $runIds,
        );
        foreach ($rows as $row) {
            $row = new Row($row, 'jobs');
            $counts[$row->string('run_id')] = $row->int('n');
        }

        return $counts;
    }

    /** @return array<int, int> jobs leased right now per client id; clients with none are left out */
    public function leasedCountsByClient(): array
    {
        $counts = [];
        foreach ($this->store->all("SELECT client_id, COUNT(*) AS n FROM jobs WHERE state = 'leased' GROUP BY client_id") as $row) {
            $row = new Row($row, 'jobs');
            $counts[$row->int('client_id')] = $row->int('n');
        }

        return $counts;
    }

    /** @return list<int> the run's jobs in that state, by id */
    public function idsInState(string $runId, JobState $state): array
    {
        /** @var list<int> */
        return array_column(
            $this->store->all('SELECT id FROM jobs WHERE run_id = ? AND state = ? ORDER BY id', [$runId, $state->value]),
            'id',
        );
    }

    /** The project the client holds the most games of; null when it holds none. */
    public function mainProjectOf(int $clientId): ?int
    {
        $row = $this->store->one(
            "SELECT r.project_id AS project FROM jobs j JOIN runs r ON r.id = j.run_id
             WHERE j.state = 'leased' AND j.client_id = ? GROUP BY r.project_id ORDER BY COUNT(*) DESC, r.project_id LIMIT 1",
            [$clientId],
        );

        return $row === null ? null : (new Row($row, 'jobs'))->int('project');
    }

    /** @return array<int, list<int>> the run's leased jobs by the client holding them */
    public function leasedByClient(string $runId): array
    {
        $byClient = [];
        foreach ($this->store->all("SELECT id, client_id FROM jobs WHERE run_id = ? AND state = 'leased' ORDER BY id", [$runId]) as $row) {
            $row = new Row($row, 'jobs');
            $byClient[$row->int('client_id')][] = $row->int('id');
        }

        return $byClient;
    }

    /** @return array<value-of<JobState>, int> every state, zero when none */
    public function countsByState(string $runId): array
    {
        $counts = array_fill_keys(array_map(static fn(JobState $s): string => $s->value, JobState::cases()), 0);
        foreach ($this->store->all('SELECT state, COUNT(*) AS n FROM jobs WHERE run_id = ? GROUP BY state', [$runId]) as $row) {
            $row = new Row($row, 'jobs');
            $counts[$row->enum('state', JobState::class)->value] = $row->int('n');
        }

        return $counts;
    }

    /**
     * Every seed of the project's jobs on any code, any run, except the cancelled ones: those never
     * ran. A pending or leased job counts, so a second `new:` run doesn't take the first one's seeds.
     * What `new:N` skips (C3); imported history (C4) is in the same table.
     *
     * @return list<int> ascending, each once
     */
    public function playedSeeds(int $projectId): array
    {
        /** @var list<int> */
        return array_column(
            $this->store->all(
                "SELECT DISTINCT j.seed FROM jobs j JOIN runs r ON r.id = j.run_id
                 WHERE r.project_id = ? AND j.state != 'cancelled' ORDER BY j.seed",
                [$projectId],
            ),
            'seed',
        );
    }
}
