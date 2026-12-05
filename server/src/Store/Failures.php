<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Failure;

/**
 * `failures`: one row per failed game (§4.6, D-BF-8). The text is stored gzip-compressed
 * (D-BF-2). Clustering is G1's; until then `cluster_id` stays null.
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

    /** @return list<Failure> oldest first */
    public function forJob(int $jobId): array
    {
        return array_map(Failure::fromRow(...), $this->store->all('SELECT * FROM failures WHERE job_id = ? ORDER BY id', [$jobId]));
    }
}
