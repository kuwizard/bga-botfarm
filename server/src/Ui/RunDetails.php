<?php

declare(strict_types=1);

namespace Botfarm\Server\Ui;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Runs\Durations;
use Botfarm\Server\Runs\RunCommand;
use Botfarm\Server\Runs\Tallies;
use Botfarm\Server\Scheduler\ProjectRules;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\Store;

/**
 * Everything one run's page needs, in one JSON (F3; the shape is in PLAN.md §8, "As built").
 *
 * It reads every result of the run, so its {@see etag()} counts only what changes this run, not the whole
 * farm as {@see State}'s does: a run that ended costs nothing to keep open.
 */
final class RunDetails
{
    /** Failures listed per group and job errors listed in all; the page says how many there are. */
    public const int FAILURES_PER_GROUP = 50;
    public const int ERRORS = 100;

    private const string IMPORT = 'import';

    private readonly Runs $runs;
    private readonly Jobs $jobs;
    private readonly Results $results;
    private readonly Clusters $clusters;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->runs = new Runs($store);
        $this->jobs = new Jobs($store);
        $this->results = new Results($store);
        $this->clusters = new Clusters($store);
    }

    /** As with {@see State::etag()}, read it before {@see toArray()}. */
    public function etag(Run $run): string
    {
        return substr(sha1(Json::encode([
            $this->store->one('SELECT * FROM runs WHERE id = ?', [$run->id]),
            $this->jobs->countsByState($run->id),
            $this->results->errorCounts($run->id),
            $this->clusters->ofRuns([$run->id]),
            $this->runs->activeIds($run->projectId),
            $this->project($run)->manifest,
            $this->players($run),
            // The rates and the ETA move with time, until the run ends
            $run->finishedAt === null ? Metrics::minute($this->clock->now()) : null,
        ], 'run etag')), 0, 16);
    }

    /** @return array<string, mixed> */
    public function toArray(Run $run): array
    {
        $project = $this->project($run);
        $names = [Results::IMPORTED_CLIENT => null];
        foreach ((new Clients($this->store))->all(withRetired: true) as $client) {
            $names[$client->id] = $client->name;
        }

        $tallies = new Tallies(ProjectRules::of($project)->compareKeys, self::splits($project));
        $durations = [];
        foreach ($this->results->ofRun($run->id) as ['entry' => $entry, 'duration_ms' => $ms]) {
            if ($entry !== null) {
                $tallies->add($entry);
            }
            if ($ms !== null) {
                $durations[] = $ms;
            }
        }
        $errorCounts = $this->results->errorCounts($run->id);

        return [
            'server' => ['time' => Time::format($this->clock->now())],
            'run' => (new State($this->store, $this->clock))->describe([$run], null)[0],
            // What "Restart on current code" would stop
            'active' => $this->runs->activeIds($run->projectId),
            'clients' => $this->clients($run, $names, $errorCounts),
            'players' => $this->players($run),
            'tallies' => $tallies->toArray(),
            'failures' => $this->failures($run, $names),
            'errors' => [
                'total' => array_sum($errorCounts),
                'latest' => array_map(static fn(array $e): array => [
                    'id' => $e['error']->id, 'name' => $e['name'], 'client' => $names[$e['error']->clientId] ?? null, 'attempt' => $e['error']->attempt,
                    'kind' => $e['error']->kind->value, 'at' => Time::format($e['error']->at), 'text' => $e['error']->text,
                ], $this->results->errorsOfRun($run->id, self::ERRORS)),
            ],
            'durations' => Durations::histogram($durations),
            // An imported run's games were chosen by nobody here, and a replay's were a cluster's failures at the time: no command makes them again
            'command' => $run->origin === self::IMPORT || $run->isReplay() ? null : RunCommand::of($run, $project->name),
        ];
    }

    /**
     * @param array<int, ?string> $names by client id
     * @param array<int, int> $errors by client id
     * @return list<array<string, mixed>> each client that played or failed to
     */
    private function clients(Run $run, array $names, array $errors): array
    {
        $now = $this->clock->now();
        $tallies = $this->results->tallies([$run->id])[$run->id] ?? [];
        $stats = $this->results->clientStats($run->id);
        $recent = $this->results->clientCountsSince($run->id, $now->modify('-' . State::RATE_WINDOW_S . ' seconds'));

        return array_map(static function (int $id) use ($run, $now, $names, $errors, $tallies, $stats, $recent): array {
            $s = $stats[$id] ?? null;
            if ($id === Results::IMPORTED_CLIENT) {
                $rate = null;
            } elseif ($run->finishedAt === null) {
                $rate = State::rate($run, $recent[$id] ?? 0, $now);
            } else {
                // It ended: the average from the client's first game to its last
                $seconds = isset($s['first'], $s['last']) ? $s['last']->getTimestamp() - $s['first']->getTimestamp() : 0;
                $rate = $s !== null && $seconds > 0 ? $s['games'] * 60 / $seconds : null;
            }

            return [
                'client' => $names[$id] ?? null,
                'pass' => $tallies[$id]['pass'] ?? 0,
                'fail' => $tallies[$id]['fail'] ?? 0,
                'errors' => $errors[$id] ?? 0,
                'games_per_min' => $rate === null ? null : round($rate, 1),
                'mean_ms' => isset($s['mean_ms']) ? (int) round($s['mean_ms']) : null,
                'peak_rss_mb' => $s['peak_rss_mb'] ?? null,
            ];
        }, array_keys($stats + $errors));
    }

    /**
     * Who plays the run and who could, for the Include and Exclude buttons.
     *
     * @return list<array{client: string, state: string, plays: bool, why_not: ?string}> none once its clients can't be changed
     */
    private function players(Run $run): array
    {
        if ($run->finishedAt !== null || $run->status === RunStatus::Stopping) {
            return [];
        }
        $now = $this->clock->now();
        $startedAt = Sync::serverStart(new Meta($this->store), $now);
        $project = $this->project($run);
        $rules = ProjectRules::of($project);

        return array_map(static fn(Client $client): array => [
            'client' => $client->name,
            'state' => ClientStatus::of($client, $now, $startedAt)->state->value,
            'plays' => $run->isFor($client->name),
            'why_not' => Scheduler::whyNot($client, $project->name, $rules),
        ], (new Clients($this->store))->all());
    }

    /**
     * The failures by cluster, the biggest first. One without a cluster (stored before G1, until
     * `farm failures recluster`) goes with the others of its signature.
     *
     * @param array<int, ?string> $names by client id
     * @return list<array<string, mixed>>
     */
    private function failures(Run $run, array $names): array
    {
        $clusters = array_column($this->clusters->ofRuns([$run->id])[$run->id] ?? [], null, 'id');
        $groups = [];
        foreach ((new Failures($this->store))->ofRun($run->id) as $f) {
            $cluster = $f['cluster_id'] === null ? null : $clusters[$f['cluster_id']] ?? null;
            $key = $cluster === null ? "signature-{$f['signature']}" : "cluster-{$cluster['id']}";
            $groups[$key] ??= [
                'key' => $key, 'cluster' => $cluster === null ? null : ['id' => $cluster['id'], 'status' => $cluster['status']],
                'title' => $cluster['title'] ?? self::title($f),
                'message' => $f['message'], 'count' => 0, 'games' => [],
            ];
            $groups[$key]['count']++;
            if (count($groups[$key]['games']) < self::FAILURES_PER_GROUP) {
                $groups[$key]['games'][] = ['id' => $f['id'], 'name' => $f['name'], 'message' => $f['message'] === $groups[$key]['message'] ? null : $f['message'], 'client' => $names[$f['client_id']] ?? null];
            }
        }
        usort($groups, static fn(array $a, array $b): int => $b['count'] <=> $a['count']);

        return $groups;
    }

    /**
     * What the failures of one signature share, read off the first of them.
     *
     * @param array{message: ?string, class: ?string, frame: ?string, check: ?string, ...} $f
     */
    private static function title(array $f): string
    {
        return ($f['class'] === null ? '' : "{$f['class']}: ") . ($f['message'] ?? 'no message')
            . ($f['check'] === null ? '' : ", check {$f['check']}") . ($f['frame'] === null ? '' : ", at {$f['frame']}");
    }

    /** @return array<string, string> the manifest's `results.splits`, which C1 validated */
    private static function splits(Project $project): array
    {
        $results = $project->manifest['results'] ?? null;
        $splits = is_array($results) ? ($results['splits'] ?? null) : null;

        /** @var array<string, string> */
        return is_array($splits) ? $splits : [];
    }

    private function project(Run $run): Project
    {
        return (new Projects($this->store))->get($run->projectId) ?? throw new \LogicException("Run {$run->id} has no project"); // a foreign key
    }
}
