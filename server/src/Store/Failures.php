<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Failure;

/**
 * `failures`: one row per failed game (§4.6, D-BF-8). The text is stored gzip-compressed
 * (D-BF-2). `Failures\Clusterer` sets `cluster_id` right after a failure is added.
 */
final class Failures
{
    public const string SOURCE_FARM = 'farm';
    public const string SOURCE_IMPORT = 'import';

    public function __construct(private readonly Store $store)
    {
    }

    /**
     * @param array<string, string> $env the run's env, to replay the game with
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

    public function setSignature(int $id, string $signature): void
    {
        $this->store->execute('UPDATE failures SET signature = ? WHERE id = ?', [$signature, $id]);
    }

    /**
     * What a project's failures' signatures are made from, without their text, oldest first.
     *
     * @return list<array{id: int, signature: string, cluster_id: ?int, kind: ?string, class: ?string, message: ?string, frame: ?string, check: ?string}>
     */
    public function signatures(int $projectId): array
    {
        return array_map(static function (array $row): array {
            $row = new Row($row, 'failures');

            return [
                'id' => $row->int('id'), 'signature' => $row->string('signature'), 'cluster_id' => $row->intOrNull('cluster_id'),
                'kind' => $row->stringOrNull('kind'), 'class' => $row->stringOrNull('class'), 'message' => $row->stringOrNull('message'),
                'frame' => $row->stringOrNull('frame'), 'check' => $row->stringOrNull('check_id'),
            ];
        }, $this->store->all(
            'SELECT id, signature, cluster_id, kind, class, message, frame, check_id FROM failures WHERE project_id = ? ORDER BY id',
            [$projectId],
        ));
    }

    /** @return list<Failure> oldest first */
    public function forJob(int $jobId): array
    {
        return array_map(Failure::fromRow(...), $this->store->all('SELECT * FROM failures WHERE job_id = ? ORDER BY id', [$jobId]));
    }
}
