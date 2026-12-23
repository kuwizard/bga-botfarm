<?php

declare(strict_types=1);

namespace Botfarm\Server\Ui;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Failures\ReplayCommand;
use Botfarm\Server\Failures\TriageError;
use Botfarm\Server\Failures\TriageReport;
use Botfarm\Server\Store\ClusterNotes;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Cluster;
use Botfarm\Server\Store\Record\Failure;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\Store;

/**
 * What the failure pages need (G3; the shapes are in PLAN.md §10, "As built"): the list of clusters, one cluster,
 * one failure. The triage part of each is {@see TriageReport}'s, as `farm … --json` prints it.
 *
 * The ETags don't use `ui.changes`, which every heartbeat raises: with a client online these pages would be read
 * again every poll. They hash the clusters' rows, which every new, moved or triaged failure changes, and the
 * notes' ids, times and lengths; a cluster's page also what came of its replays.
 */
final class FailurePages
{
    private readonly Clusters $clusters;
    private readonly ClusterNotes $notes;
    private readonly Failures $failures;
    private readonly Projects $projects;
    private readonly Runs $runs;
    private readonly TriageReport $report;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->clusters = new Clusters($store);
        $this->notes = new ClusterNotes($store);
        $this->failures = new Failures($store);
        $this->projects = new Projects($store);
        $this->runs = new Runs($store);
        $this->report = new TriageReport($store, $clock);
    }

    /** As with {@see State::etag()}, read an ETag before what it stands for. */
    public function listEtag(): string
    {
        return $this->etag(null, array_map(fn(Project $p): array => [$p->name, $p->title, $this->runs->latestCode($p->id)], $this->projects->all()));
    }

    /** @return array<string, mixed> every project's clusters; the page filters them */
    public function list(): array
    {
        $projects = [];
        $clusters = [];
        foreach ($this->projects->all() as $project) {
            $current = $this->runs->latestCode($project->id);
            $projects[] = ['name' => $project->name, 'title' => $project->title, 'current_code' => $current];
            foreach ($this->report->clusters($project)['clusters'] as $cluster) {
                $clusters[] = ['project' => $project->name, ...$cluster, 'on_current' => self::on($current, $cluster['codes'])];
            }
        }
        usort($clusters, TriageReport::byUrgency(...));

        return ['server' => $this->server(), 'projects' => $projects, 'clusters' => $clusters];
    }

    public function clusterEtag(Cluster $cluster, int $members): string
    {
        return $this->etag($cluster->projectId, [$cluster->id, $members, $this->runs->latestCode($cluster->projectId), $this->report->replays($cluster->id)]);
    }

    /**
     * @param int $members how many of its failures to list, the latest first
     * @return array<string, mixed>
     * @throws TriageError
     */
    public function cluster(Cluster $cluster, int $members): array
    {
        $details = $this->report->cluster($cluster->id, 0);
        unset($details['samples']);
        $current = $this->runs->latestCode($cluster->projectId);

        return [
            'server' => $this->server(),
            'cluster' => $details,
            'current_code' => $current,
            'on_current' => self::on($current, $details['codes']),
            'members' => $this->failures->members($cluster->id, $members),
            // What it can be merged into
            'others' => array_values(array_map(
                static fn(Cluster $c): array => ['id' => $c->id, 'status' => $c->status->value, 'title' => $c->title],
                array_filter($this->clusters->ofProject($cluster->projectId), static fn(Cluster $c): bool => $c->id !== $cluster->id),
            )),
        ];
    }

    /** A failure never changes; where it belongs, and how its project replays it, can. */
    public function failureEtag(Failure $failure): string
    {
        return self::hash([$failure->id, $this->clusterOf($failure), $this->template($failure)]);
    }

    /**
     * @return array<string, mixed>
     * @throws TriageError
     */
    public function failure(Failure $failure): array
    {
        $template = $this->template($failure);

        return [
            'server' => $this->server(),
            'failure' => $this->report->failure($failure->id),
            'cluster' => $this->clusterOf($failure),
            'replay' => $template === null ? null : ReplayCommand::of($template, $failure->seed, $failure->name, $failure->env ?? []),
        ];
    }

    /** @return ?array{id: int, status: string, title: string} */
    private function clusterOf(Failure $failure): ?array
    {
        $cluster = $failure->clusterId === null ? null : $this->clusters->get($failure->clusterId);

        return $cluster === null ? null : ['id' => $cluster->id, 'status' => $cluster->status->value, 'title' => $cluster->title];
    }

    private function template(Failure $failure): ?string
    {
        $template = $this->projects->get($failure->projectId)->manifest['replay'] ?? null;

        return is_string($template) ? $template : null;
    }

    /**
     * @param ?string $current the code of the project's newest run
     * @param list<array{code: ?string, count: int, first_seen: string, last_seen: string}> $codes
     */
    private static function on(?string $current, array $codes): int
    {
        return $current === null ? 0 : (array_column($codes, 'count', 'code')[$current] ?? 0);
    }

    /** @return array{time: string} */
    private function server(): array
    {
        return ['time' => Time::format($this->clock->now())];
    }

    private function etag(?int $projectId, mixed $more): string
    {
        return self::hash([
            $projectId === null
                ? $this->store->all('SELECT * FROM clusters ORDER BY id')
                : $this->store->all('SELECT * FROM clusters WHERE project_id = ? ORDER BY id', [$projectId]),
            $this->notes->marks(),
            // "In the last 7 days" moves with time
            $this->clock->now()->format('Y-m-d H'),
            $more,
        ]);
    }

    private static function hash(mixed $what): string
    {
        return substr(sha1(Json::encode($what, 'failures etag')), 0, 16);
    }
}
