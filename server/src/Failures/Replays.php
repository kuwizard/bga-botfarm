<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

use Botfarm\Server\Runs\CreatedRun;
use Botfarm\Server\Runs\RunOptions;
use Botfarm\Server\Runs\RunService;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Cluster;
use Botfarm\Server\Store\Record\Failure;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Store;

/**
 * Plays a cluster's failed games again, to check a fix (G4). Ported from Nemesis's `tools/replay-failures.sh`, with
 * its rule that a game failing on several codes plays once. The script made a `composer bot` run per environment;
 * here each job has its own, so one run covers them all.
 *
 * What came of a replay is {@see TriageReport::replays()}.
 */
final class Replays
{
    /** Someone is waiting for the answer, and a replay is short: before the night's runs. */
    public const int PRIORITY = 10;

    private readonly Clusters $clusters;
    private readonly Failures $failures;
    private readonly Jobs $jobs;
    private readonly Projects $projects;

    public function __construct(Store $store, private readonly RunService $runs)
    {
        $this->clusters = new Clusters($store);
        $this->failures = new Failures($store);
        $this->jobs = new Jobs($store);
        $this->projects = new Projects($store);
    }

    /**
     * @param ?list<int> $failureIds only these of its failures; null = all
     * @param ?string $code one bundled before; null = the repo as it is now
     * @param ?list<string> $clients names; null = any
     * @throws TriageError
     * @throws \Botfarm\Server\Runs\RunError
     */
    public function create(int $clusterId, ?array $failureIds = null, ?string $code = null, ?array $clients = null): CreatedRun
    {
        $cluster = $this->clusters->get($clusterId) ?? throw new TriageError("No cluster {$clusterId}");
        if ($cluster->mergedInto !== null) {
            throw new TriageError("Cluster {$clusterId} was merged into {$this->clusters->resolve($clusterId)->id}; use that one");
        }
        $project = $this->projects->get($cluster->projectId) ?? throw new \LogicException("Cluster {$clusterId} has no project"); // never deleted
        $games = $this->games($cluster, $failureIds);

        return $this->runs->createOf($games, new RunOptions(
            $project->name,
            clients: $clients,
            priority: self::PRIORITY,
            note: "Replay of cluster {$clusterId}" . ($failureIds === null ? '' : ', picked failures only'),
            origin: Run::REPLAY . $clusterId,
        ), $code);
    }

    /**
     * Each failed game once, the games of one environment together: a worker process has one environment, so the agent
     * can only batch those.
     *
     * @param ?list<int> $failureIds
     * @return non-empty-list<array{name: string, data: list<mixed>, seed: int, env: array<string, string>}>
     */
    private function games(Cluster $cluster, ?array $failureIds): array
    {
        $members = $this->failures->ofCluster($cluster->id);
        $ids = array_column($members, 'id');
        if ($failureIds !== null) {
            $foreign = array_diff($failureIds, $ids);
            if ($foreign !== []) {
                throw new TriageError("Not in cluster {$cluster->id}: " . (count($foreign) === 1 ? 'failure ' : 'failures ') . implode(', ', $foreign));
            }
            $ids = array_values(array_unique($failureIds));
        }
        $kinds = array_column($members, 'kind', 'id');
        $games = [];
        foreach ($ids as $id) {
            if ($kinds[$id] === Signature::NONDETERMINISM) {
                continue; // it takes two plays on one code to see that one, and a replay is one
            }
            // One at a time: the texts of a big cluster are tens of MB
            $failure = $this->failures->get($id);
            $job = $failure?->jobId === null ? null : $this->jobs->get($failure->jobId);
            if ($failure === null || $job === null) {
                throw new TriageError("Failure {$id} has no game stored, so it can't be replayed");
            }
            $env = self::env($failure);
            $games[json_encode([$env, $failure->seed, $failure->name], JSON_THROW_ON_ERROR)] = [
                'name' => $failure->name, 'data' => $job->data, 'seed' => $failure->seed, 'env' => $env,
            ];
        }
        if ($games === []) {
            throw new TriageError($ids === []
                ? "Cluster {$cluster->id} has no failures to replay"
                : 'These games ended differently when played twice on the same code; a replay plays each once, so it would show nothing');
        }
        // The key starts with the environment. Arrays with different keys have no order, so it is compared as text
        uksort($games, static fn(string $a, string $b): int => strnatcmp($a, $b));

        return array_values($games);
    }

    /**
     * What the game was really played with. A run's `BOT_CANT_LOSE=0.5` is a share of its games, and which way this one
     * went is in the failure text's own command, which the game wrote:
     * `Replay: BOT_SEEDS=149 BOT_BRANCH=0 BOT_CANT_LOSE=1 composer bot -- …`. It counts more than the run's environment,
     * and is all there is for an imported failure. The seed is the job's.
     *
     * @return array<string, string>
     */
    public static function env(Failure $failure): array
    {
        /** @var array<string, string> $env written only by Failures::add */
        $env = $failure->env ?? [];
        if (preg_match('/^Replay:\h+((?:[A-Z_][A-Z0-9_]*=\S*\h+)+)/m', $failure->text, $line) === 1) {
            preg_match_all('/([A-Z_][A-Z0-9_]*)=(\S*)/', $line[1], $pairs, PREG_SET_ORDER);
            foreach ($pairs as [, $key, $value]) {
                $env[$key] = $value;
            }
        }
        unset($env['BOT_SEEDS']);
        ksort($env);

        return $env;
    }
}
