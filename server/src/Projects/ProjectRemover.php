<?php

declare(strict_types=1);

namespace Botfarm\Server\Projects;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Bundles\Pruner;
use Botfarm\Server\Clients\ClientService;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Export\Exporter;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\LinkKind;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\ClusterLink;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Ui\Sync;

/**
 * `farm project remove` (J5d): deletes a project with its whole history from the farm. The game's
 * repository, its `runs.jsonl` included, is not touched.
 *
 * SQLite gives the highest ids again after a delete. So a client that played the project must be
 * online: one that is away may still hold results, and would send them for a job id that by then
 * belongs to another game. The events stay, as they are the clients' history too.
 */
final class ProjectRemover
{
    private const string RUNS = 'SELECT id FROM runs WHERE project_id = ?';
    private const string JOBS = 'SELECT id FROM jobs WHERE run_id IN (' . self::RUNS . ')';
    private const string CLUSTERS = 'SELECT id FROM clusters WHERE project_id = ?';

    private readonly Projects $projects;
    private readonly Codes $codes;
    private readonly Clients $clients;
    private readonly Clusters $clusters;

    public function __construct(private readonly Store $store, private readonly Clock $clock, private readonly BundleStore $bundles)
    {
        $this->projects = new Projects($store);
        $this->codes = new Codes($store);
        $this->clients = new Clients($store);
        $this->clusters = new Clusters($store);
    }

    /**
     * What {@see remove()} would delete. Changes nothing.
     *
     * @throws ProjectError
     */
    public function plan(string $name): Removal
    {
        $project = (new ProjectRegistry($this->projects, $this->clock))->get($name);

        return $this->describe($project, $this->players($project));
    }

    /** @throws ProjectError when a run is not finished, or a client that played it is not online */
    public function remove(string $name): Removal
    {
        [$removal, $codes] = $this->store->transaction(function () use ($name): array {
            $project = (new ProjectRegistry($this->projects, $this->clock))->get($name);
            $players = $this->players($project);
            $this->check($project, $players);
            $removal = $this->describe($project, $players);
            $codes = $this->codes->bundled($project->id);

            $service = new ClientService($this->store, $this->clock);
            foreach ($players as $client) {
                $service->command($client->id, CommandKind::PurgeWorkspace, $name);
            }
            $this->forgetInSettings($name);
            $this->unlink($project);
            $this->deleteRows($project);
            (new Meta($this->store))->delete(Exporter::STATE_KEY . $name);
            // Also what makes an open dashboard refresh: deletes don't count as changes there
            (new Events($this->store))->add(
                null, null, EventLevel::Info, 'project_removed',
                "Project {$name} was removed, with {$removal->runs} runs and {$removal->clusters} clusters", $this->clock->now(),
            );

            return [$removal, $codes];
        });
        // Only once the rows are gone for good
        foreach ($codes as $code) {
            $this->bundles->removeCode($name, $code->code);
        }
        $this->bundles->removeProject($name);
        (new Pruner($this->bundles, $this->codes, new Runs($this->store)))->pruneVendors();

        return $removal;
    }

    /** @param list<Client> $players */
    private function check(Project $project, array $players): void
    {
        $active = $this->store->value("SELECT id FROM runs WHERE project_id = ? AND status NOT IN ('done', 'stopped') ORDER BY id LIMIT 1", [$project->id]);
        if (is_string($active)) {
            throw new ProjectError("Run {$active} is not finished; stop it first with `farm stop {$active}`");
        }
        $now = $this->clock->now();
        $startedAt = Sync::serverStart(new Meta($this->store), $now);
        $away = array_filter($players, static fn(Client $c): bool => ClientStatus::of($c, $now, $startedAt)->state !== ClientState::Online);
        if ($away !== []) {
            throw new ProjectError(
                'Not online: ' . implode(', ', array_map(static fn(Client $c): string => $c->name, $away)) . ". It played {$project->name} and may still "
                . 'hold results of it. Turn it on (the server must run too), or retire it',
            );
        }
    }

    /** @return list<Client> the clients, not retired, that played the project's games or had them leased */
    private function players(Project $project): array
    {
        $ids = array_column($this->store->all(
            'SELECT client_id FROM jobs WHERE id IN (' . self::JOBS . ') AND client_id IS NOT NULL
             UNION SELECT client_id FROM results WHERE job_id IN (' . self::JOBS . ')
             UNION SELECT client_id FROM duplicates WHERE job_id IN (' . self::JOBS . ')
             UNION SELECT client_id FROM job_errors WHERE job_id IN (' . self::JOBS . ')',
            array_fill(0, 4, $project->id),
        ), 'client_id');

        return array_values(array_filter($this->clients->all(), static fn(Client $c): bool => $c->retiredAt === null && in_array($c->id, $ids, true)));
    }

    /** @param list<Client> $players */
    private function describe(Project $project, array $players): Removal
    {
        return new Removal(
            $project,
            $this->count('runs WHERE project_id = ?', $project),
            $this->count('jobs WHERE run_id IN (' . self::RUNS . ')', $project),
            $this->count('failures WHERE project_id = ?', $project),
            $this->count('clusters WHERE project_id = ? AND merged_into IS NULL', $project),
            $this->count('cluster_notes WHERE cluster_id IN (' . self::CLUSTERS . ')', $project),
            $this->count('results WHERE exported_at IS NULL AND job_id IN (' . self::JOBS . ')', $project),
            array_map(static fn(Client $c): string => $c->name, $players),
        );
    }

    private function count(string $from, Project $project): int
    {
        $count = $this->store->value("SELECT COUNT(*) FROM {$from}", [$project->id]);

        return is_int($count) ? $count : 0;
    }

    private function forgetInSettings(string $name): void
    {
        foreach ($this->clients->all() as $client) {
            $projects = $client->settings['projects'] ?? null;
            if (is_array($projects) && in_array($name, $projects, true)) {
                $this->clients->setSettings($client->id, ['projects' => array_values(array_diff($projects, [$name]))] + $client->settings);
            }
        }
    }

    /** Other projects' clusters may link to these. */
    private function unlink(Project $project): void
    {
        $gone = array_map(static fn(mixed $id): string => is_int($id) ? (string) $id : '', array_column($this->store->all(self::CLUSTERS, [$project->id]), 'id'));
        foreach ($this->projects->all() as $other) {
            foreach ($other->id === $project->id ? [] : $this->clusters->ofProject($other->id) as $cluster) {
                $links = array_values(array_filter(
                    $cluster->links,
                    static fn(ClusterLink $l): bool => $l->kind !== LinkKind::Cluster || !in_array($l->ref, $gone, true),
                ));
                if (count($links) !== count($cluster->links)) {
                    $this->clusters->setLinks($cluster->id, $links);
                }
            }
        }
    }

    /** What points at a row goes before it. */
    private function deleteRows(Project $project): void
    {
        foreach ([
            'DELETE FROM duplicates WHERE job_id IN (' . self::JOBS . ')',
            'DELETE FROM job_errors WHERE job_id IN (' . self::JOBS . ')',
            'DELETE FROM results WHERE job_id IN (' . self::JOBS . ')',
            'DELETE FROM failures WHERE project_id = ?',
            'DELETE FROM cluster_notes WHERE cluster_id IN (' . self::CLUSTERS . ')',
            'DELETE FROM signatures WHERE project_id = ?',
            'UPDATE clusters SET merged_into = NULL WHERE project_id = ?',
            'DELETE FROM clusters WHERE project_id = ?',
            'DELETE FROM jobs WHERE run_id IN (' . self::RUNS . ')',
            'DELETE FROM runs WHERE project_id = ?',
            'DELETE FROM codes WHERE project_id = ?',
            'DELETE FROM projects WHERE id = ?',
        ] as $sql) {
            $this->store->execute($sql, [$project->id]);
        }
    }
}
