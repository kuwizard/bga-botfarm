<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Failure;

/**
 * `failures`: one row per failed game (§4.6, D-BF-8). The text is stored gzip-compressed
 * (D-BF-2). `Failures\Clusterer` sets `cluster_id` right after a failure is added.
 *
 * @phpstan-type SignatureFields array{id: int, signature: string, cluster_id: ?int, kind: ?string, class: ?string, message: ?string, frame: ?string, check: ?string}
 */
final class Failures
{
    public const string SOURCE_FARM = 'farm';
    public const string SOURCE_IMPORT = 'import';

    public function __construct(private readonly Store $store)
    {
    }

    /**
     * @param array<string, string> $env the game's env (its own or the run's), to replay it with
     * @param array<string, mixed> $detail the rest of the structured failure (moves, args, trace)
     */
    public function add(
        int $projectId,
        ?int $jobId,
        ?int $codeId,
        int $seed,
        string $name,
        array $env,
        ?string $kind,
        ?string $class,
        ?string $message,
        ?string $frame,
        ?string $checkId,
        ?int $move,
        string $signature,
        string $text,
        array $detail,
        string $source,
        \DateTimeImmutable $at,
    ): int {
        $gz = gzencode($text, 6);
        if ($gz === false) {
            throw new StoreException("Cannot gzip the failure text of {$name}"); // @codeCoverageIgnore
        }

        return $this->store->insert(
            'INSERT INTO failures (project_id, job_id, code_id, seed, name, env, kind, class, message, frame, check_id, move,
                                   signature, text_gz, detail, source, at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $projectId, $jobId, $codeId, $seed, $name, Store::jsonObject($env, 'failure env'), $kind, $class, $message,
                $frame, $checkId, $move, $signature, new Blob($gz), Json::encode($detail === [] ? new \stdClass() : $detail, 'failure detail'),
                $source, Time::format($at),
            ],
        );
    }

    public function get(int $id): ?Failure
    {
        $row = $this->store->one('SELECT * FROM failures WHERE id = ?', [$id]);

        return $row === null ? null : Failure::fromRow($row);
    }

    /**
     * A run's failures without their text, oldest first.
     *
     * @return list<array{id: int, name: string, message: ?string, class: ?string, frame: ?string, check: ?string, signature: string, cluster_id: ?int, client_id: int}>
     */
    public function ofRun(string $runId): array
    {
        return array_map(static function (array $row): array {
            $row = new Row($row, 'failures');

            return [
                'id' => $row->int('id'), 'name' => $row->string('name'), 'message' => $row->stringOrNull('message'), 'class' => $row->stringOrNull('class'),
                'frame' => $row->stringOrNull('frame'), 'check' => $row->stringOrNull('check_id'),
                'signature' => $row->string('signature'), 'cluster_id' => $row->intOrNull('cluster_id'), 'client_id' => $row->int('client_id'),
            ];
        }, $this->store->all(
            'SELECT f.id, f.name, f.message, f.class, f.frame, f.check_id, f.signature, f.cluster_id, r.client_id
             FROM jobs j JOIN results r ON r.job_id = j.id JOIN failures f ON f.id = r.failure_id WHERE j.run_id = ? ORDER BY f.id',
            [$runId],
        ));
    }

    public function setCluster(int $id, int $clusterId): void
    {
        $this->store->execute('UPDATE failures SET cluster_id = ? WHERE id = ?', [$clusterId, $id]);
    }

    /**
     * How many failures of a project's clusters came from each code, the latest seen first.
     *
     * @return array<int, list<array{code: ?string, count: int, first_seen: string, last_seen: string}>> by cluster id; a null code isn't known
     */
    public function codesOfClusters(int $projectId, ?int $clusterId = null): array
    {
        $codes = [];
        foreach ($this->store->all(
            'SELECT f.cluster_id, c.code, COUNT(*) AS n, MIN(f.at) AS first_at, MAX(f.at) AS last_at
             FROM failures f LEFT JOIN codes c ON c.id = f.code_id
             WHERE f.project_id = ? AND f.cluster_id ' . ($clusterId === null ? 'IS NOT NULL' : '= ?') . '
             GROUP BY f.cluster_id, f.code_id ORDER BY last_at DESC, f.code_id DESC',
            $clusterId === null ? [$projectId] : [$projectId, $clusterId],
        ) as $row) {
            $row = new Row($row, 'failures');
            $codes[$row->int('cluster_id')][] = [
                'code' => $row->stringOrNull('code'), 'count' => $row->int('n'),
                'first_seen' => $row->string('first_at'), 'last_seen' => $row->string('last_at'),
            ];
        }

        return $codes;
    }

    /** @return array<int, int> cluster id => failures from `$since` on; a cluster with none is left out */
    public function countsSince(int $projectId, \DateTimeImmutable $since): array
    {
        $counts = [];
        foreach ($this->store->all(
            'SELECT cluster_id, COUNT(*) AS n FROM failures WHERE project_id = ? AND cluster_id IS NOT NULL AND at >= ? GROUP BY cluster_id',
            [$projectId, Time::format($since)],
        ) as $row) {
            $row = new Row($row, 'failures');
            $counts[$row->int('cluster_id')] = $row->int('n');
        }

        return $counts;
    }

    /** @return list<Failure> the latest first */
    public function latestOf(int $clusterId, int $limit): array
    {
        return array_map(
            Failure::fromRow(...),
            $this->store->all('SELECT * FROM failures WHERE cluster_id = ? ORDER BY at DESC, id DESC LIMIT ?', [$clusterId, $limit]),
        );
    }

    /**
     * A cluster's failures as its page lists them, the latest first. The client is the one whose result it is: a game
     * that ended differently when played again (§4.4) has none, and neither has an imported one.
     *
     * @return list<array{id: int, seed: int, name: string, code: ?string, client: ?string, at: string}>
     */
    public function members(int $clusterId, int $limit): array
    {
        return array_map(static function (array $row): array {
            $row = new Row($row, 'failures');

            return [
                'id' => $row->int('id'), 'seed' => $row->int('seed'), 'name' => $row->string('name'), 'code' => $row->stringOrNull('code'),
                'client' => $row->stringOrNull('client'), 'at' => $row->string('at'),
            ];
        }, $this->store->all(
            'SELECT f.id, f.seed, f.name, c.code, l.name AS client, f.at
             FROM failures f LEFT JOIN codes c ON c.id = f.code_id
             LEFT JOIN results r ON r.job_id = f.job_id AND r.failure_id = f.id LEFT JOIN clients l ON l.id = r.client_id
             WHERE f.cluster_id = ? ORDER BY f.at DESC, f.id DESC LIMIT ?',
            [$clusterId, $limit],
        ));
    }

    public function setSignature(int $id, string $signature): void
    {
        $this->store->execute('UPDATE failures SET signature = ? WHERE id = ?', [$signature, $id]);
    }

    /**
     * What a project's failures' signatures are made from, without their text, oldest first.
     *
     * @return list<SignatureFields>
     */
    public function signatures(int $projectId): array
    {
        return $this->signatureFields('project_id', $projectId);
    }

    /** @return list<SignatureFields> the same of one cluster's failures */
    public function ofCluster(int $clusterId): array
    {
        return $this->signatureFields('cluster_id', $clusterId);
    }

    /**
     * @param 'project_id'|'cluster_id' $column
     * @return list<SignatureFields>
     */
    private function signatureFields(string $column, int $id): array
    {
        return array_map(static function (array $row): array {
            $row = new Row($row, 'failures');

            return [
                'id' => $row->int('id'), 'signature' => $row->string('signature'), 'cluster_id' => $row->intOrNull('cluster_id'),
                'kind' => $row->stringOrNull('kind'), 'class' => $row->stringOrNull('class'), 'message' => $row->stringOrNull('message'),
                'frame' => $row->stringOrNull('frame'), 'check' => $row->stringOrNull('check_id'),
            ];
        }, $this->store->all(
            "SELECT id, signature, cluster_id, kind, class, message, frame, check_id FROM failures WHERE {$column} = ? ORDER BY id",
            [$id],
        ));
    }

    /** @return list<Failure> oldest first */
    public function forJob(int $jobId): array
    {
        return array_map(Failure::fromRow(...), $this->store->all('SELECT * FROM failures WHERE job_id = ? ORDER BY id', [$jobId]));
    }
}
