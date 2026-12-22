<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Cluster;
use Botfarm\Server\Store\Record\Failure;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Store\StoreException;

/**
 * Puts failures into clusters by their signature (G1, D-BF-8).
 *
 * **A fixed cluster regresses** only when the failure's code has the fix in its history. A run can play
 * an old code for a day after the fix (Nemesis's `20261130-232354` did), and its failures say nothing
 * new (§13.7): they count in the cluster and leave its status alone. When git can't tell (the commit was
 * rebased away, the repo is missing), the status stays too, and an event says so.
 */
final class Clusterer
{
    /** The event that {@see \Botfarm\Server\Notify\AlertKind::ClusterRegressed} alerts about. */
    public const string REGRESSED_EVENT = 'cluster_regressed';
    public const string UNKNOWN_EVENT = 'regression_unknown';

    private readonly Clusters $clusters;
    private readonly Failures $failures;

    public function __construct(private readonly Store $store, private readonly History $history = new GitHistory())
    {
        $this->clusters = new Clusters($store);
        $this->failures = new Failures($store);
    }

    /** @return int the cluster's id */
    public function assign(int $failureId, \DateTimeImmutable $now): int
    {
        return $this->store->transaction(function () use ($failureId, $now): int {
            $failure = $this->failures->get($failureId) ?? throw new StoreException("No failure {$failureId}");
            $cluster = $this->clusters->bySignature($failure->projectId, $failure->signature);
            if ($cluster === null) {
                $id = $this->create($failure->projectId, $failure->signature, $failure->kind, $failure->class, $failure->message, $failure->frame, $failure->checkId);
            } else {
                $id = $cluster->id;
                if ($cluster->status === ClusterStatus::Fixed) {
                    $this->checkRegression($cluster, $failure, $now);
                }
            }
            $this->failures->setCluster($failureId, $id);
            $this->clusters->addFailure($id, $failure->at);

            return $id;
        });
    }

    private function create(int $projectId, string $signature, ?string $kind, ?string $class, ?string $message, ?string $frame, ?string $check): int
    {
        $id = $this->clusters->add($projectId, $signature, Signature::title($kind, $class, $message, $frame, $check));
        $this->clusters->setSignature($projectId, $signature, $id);

        return $id;
    }

    private function checkRegression(Cluster $cluster, Failure $failure, \DateTimeImmutable $now): void
    {
        $project = (new Projects($this->store))->get($failure->projectId) ?? throw new StoreException("Failure {$failure->id} has no project");
        $code = $failure->codeId === null ? null : (new Codes($this->store))->get($failure->codeId);
        $fix = $cluster->fixedInCommit;
        $contains = $code === null || $fix === null ? null : $this->history->contains($project->repoPath, $code->commitSha, $fix);
        if ($contains === false) {
            return;
        }
        $events = new Events($this->store);
        $of = "{$project->name}: cluster {$cluster->id}, fixed in " . ($fix ?? 'an unknown commit') . ',';
        $on = 'code ' . ($code->code ?? 'unknown');
        $runId = $failure->jobId === null ? null : (new Jobs($this->store))->get($failure->jobId)?->runId;
        if ($contains === true) {
            $this->clusters->setStatus($cluster->id, ClusterStatus::Regressed);
            $events->add(null, $runId, EventLevel::Warn, self::REGRESSED_EVENT, "{$of} failed again on {$on} ({$failure->name}): {$cluster->title}", $now);

            return;
        }
        // Once per cluster and code, not once per failure
        $text = "{$of} got a failure on {$on}, and git can't tell whether that has the fix: {$cluster->title}";
        if (!$events->exists(self::UNKNOWN_EVENT, $text)) {
            $events->add(null, $runId, EventLevel::Warn, self::UNKNOWN_EVENT, $text, $now);
        }
    }

    /**
     * Brings a project's stored failures up to date after {@see Signature} changed, keeping what was done
     * by hand:
     *
     * - **A cluster follows its signature**: the new signature that most failures of an old one got takes
     *   over the old one's cluster, with its status, notes and merges. The others get clusters of their own.
     * - **When several clusters become one signature**, a triaged one is kept before an untouched one, then the
     *   oldest. One left empty is merged into it, so its notes and links still lead somewhere.
     * - **A failure moved by hand** (it isn't where its signature points, G2's split) stays where it is.
     * - A failure with no cluster gets one, as if it had just come in.
     */
    public function recluster(int $projectId, \DateTimeImmutable $now): ReclusterReport
    {
        return $this->store->transaction(function () use ($projectId, $now): ReclusterReport {
            $total = 0;
            $changed = 0;
            $unassigned = [];
            /** @var array<string, array<string, int>> $sizes old signature => new one => failures */
            $sizes = [];
            /** @var array<string, array<string, list<array{id: int, signature: string, cluster_id: ?int, kind: ?string, class: ?string, message: ?string, frame: ?string, check: ?string}>>> $moves */
            $moves = [];
            foreach ($this->failures->signatures($projectId) as $f) {
                $total++;
                $old = $f['signature'];
                $new = Signature::ofFields($f['kind'], $f['class'], $f['message'], $f['frame'], $f['check']);
                if ($new !== $old) {
                    $changed++;
                    $this->failures->setSignature($f['id'], $new);
                }
                if ($f['cluster_id'] === null) {
                    $unassigned[] = $f['id'];
                    continue;
                }
                $sizes[$old][$new] = ($sizes[$old][$new] ?? 0) + 1;
                if ($new !== $old) {
                    $moves[$old][$new][] = $f;
                }
            }

            $homes = [];
            foreach (array_keys($moves) as $old) {
                $homes[$old] = $this->clusters->bySignature($projectId, $old);
            }
            $this->inherit($projectId, $sizes, $homes);

            $created = [];
            $left = [];
            foreach ($moves as $old => $byNew) {
                foreach ($byNew as $new => $failures) {
                    $target = $this->clusters->bySignature($projectId, $new)?->id;
                    if ($target === null) {
                        $f = $failures[0];
                        $target = $this->create($projectId, $new, $f['kind'], $f['class'], $f['message'], $f['frame'], $f['check']);
                        $created[] = $target;
                    }
                    foreach ($failures as $f) {
                        $current = $this->clusters->resolve((int) $f['cluster_id'])->id;
                        if ($current === ($homes[$old]->id ?? null) && $current !== $target) {
                            $this->failures->setCluster($f['id'], $target);
                            $left[$current] ??= $target;
                        }
                    }
                }
            }
            foreach ($unassigned as $id) {
                $this->assign($id, $now);
            }
            $this->clusters->recount($projectId);

            $merged = [];
            foreach ($left as $from => $into) {
                if ($this->clusters->resolve($from)->count === 0) {
                    $this->clusters->merge($from, $into);
                    $merged[$from] = $into;
                }
            }

            return new ReclusterReport($total, $changed, count($unassigned), $created, $merged);
        });
    }

    /**
     * Points each new signature that takes over an old one at the old one's cluster.
     *
     * @param array<string, array<string, int>> $sizes old signature => new one => failures
     * @param array<string, ?Cluster> $homes the clusters of the old signatures that changed
     */
    private function inherit(int $projectId, array $sizes, array $homes): void
    {
        /** @var array<string, array<int, Cluster>> $heirs new signature => the clusters it could take over */
        $heirs = [];
        foreach ($homes as $old => $home) {
            // An old signature that some failures still have keeps its cluster
            if ($home !== null && !isset($sizes[$old][$old])) {
                $heirs[self::largest($sizes[$old])][$home->id] = $home;
            }
        }
        foreach ($heirs as $new => $candidates) {
            if ($this->clusters->bySignature($projectId, $new) !== null) {
                continue;
            }
            ksort($candidates);
            $triaged = array_filter($candidates, $this->clusters->isTriaged(...));
            foreach ($triaged === [] ? $candidates : $triaged as $id => $_) {
                $this->clusters->setSignature($projectId, $new, $id);
                break;
            }
        }
    }

    /**
     * @param array<string, int> $sizes
     * @return string the key of the biggest one, the first of equals
     */
    private static function largest(array $sizes): string
    {
        arsort($sizes); // stable

        return (string) array_key_first($sizes);
    }
}
