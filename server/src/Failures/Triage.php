<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

use Botfarm\Common\Clock;
use Botfarm\Server\Store\ClusterNotes;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\LinkKind;
use Botfarm\Server\Store\NoteAuthor;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Cluster;
use Botfarm\Server\Store\Record\ClusterLink;
use Botfarm\Server\Store\Store;

/**
 * What Pavel and Claude do with clusters (G2): status, notes, links, merge and split. {@see Clusterer} makes them.
 *
 * A cluster that was merged into another takes no changes: they would land where nobody looks. The error names the
 * cluster to use instead, since following the merge silently could change one the caller didn't mean.
 */
final class Triage
{
    private readonly Clusters $clusters;
    private readonly Failures $failures;
    private readonly ClusterNotes $notes;

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly History $history = new GitHistory(),
    ) {
        $this->clusters = new Clusters($store);
        $this->failures = new Failures($store);
        $this->notes = new ClusterNotes($store);
    }

    /**
     * Any status can follow any other, since a triage can be wrong. Two of them claim something about the code:
     *
     * - `fixed` needs the commit of the fix, one the repo has: without it no failure could ever be told to be a
     *   regression ({@see Clusterer}).
     * - `regressed` needs an earlier fix. The clusterer sets it by itself; by hand it is for when git couldn't tell.
     *
     * The last fix's commit stays when the status moves on from `fixed`.
     *
     * @throws TriageError
     */
    public function setStatus(int $id, ClusterStatus $status, ?string $fixedIn = null): Cluster
    {
        $cluster = $this->open($id);
        if ($status === ClusterStatus::Fixed) {
            if ($fixedIn === null) {
                throw new TriageError('fixed needs the commit of the fix; until it is committed, the status is fix-pending');
            }
            // Asked before the transaction: git may take its time, and agents wait to write
            $commit = $this->commit($cluster, $fixedIn);

            return $this->change($id, fn() => $this->clusters->setFixed($id, $commit, $this->clock->now()));
        }
        if ($fixedIn !== null) {
            throw new TriageError("Only fixed takes the commit of the fix, not {$status->value}");
        }

        return $this->change($id, function (Cluster $cluster) use ($id, $status): void {
            if ($status === ClusterStatus::Regressed && $cluster->fixedInCommit === null) {
                throw new TriageError("Cluster {$id} was never fixed, so it can't be regressed");
            }
            $this->clusters->setStatus($id, $status);
        });
    }

    /**
     * Adds a note. There is no editing: a correction is another note ({@see deleteNote()} for a mistaken one).
     *
     * @throws TriageError
     */
    public function note(int $id, NoteAuthor $author, string $markdown): Cluster
    {
        $body = trim($markdown, "\r\n");
        if (trim($body) === '') {
            throw new TriageError('The note is empty');
        }
        if (!mb_check_encoding($body, 'UTF-8')) {
            throw new TriageError('The note is not UTF-8 text');
        }

        return $this->change($id, fn() => $this->notes->add($id, $author, $body, $this->clock->now()));
    }

    /**
     * Deletes a note for good: one of the cluster's own, or of a cluster merged into it, as its page shows both.
     *
     * @throws TriageError
     */
    public function deleteNote(int $id, int $noteId): Cluster
    {
        return $this->change($id, function () use ($id, $noteId): void {
            if (!$this->notes->delete($noteId, ...$this->clusters->family($id))) {
                throw new TriageError("Cluster {$id} has no note {$noteId}");
            }
        });
    }

    /**
     * Links the cluster to a commit, a BGA bug report or another cluster. One it has already changes nothing.
     *
     * @param string $ref the commit as git takes it, the bug's number, or the cluster's id
     * @throws TriageError
     */
    public function link(int $id, LinkKind $kind, string $ref): Cluster
    {
        $link = $this->toLink($this->open($id), $kind, $ref);

        return $this->change($id, function (Cluster $cluster) use ($id, $link): void {
            if (!self::has($cluster, $link)) {
                $this->clusters->setLinks($id, [...$cluster->links, $link]);
            }
        });
    }

    /** @throws TriageError also when it has no such link */
    public function unlink(int $id, LinkKind $kind, string $ref): Cluster
    {
        $cluster = $this->open($id);
        $link = new ClusterLink($kind, $ref);
        // As it is stored first: its commit may be gone from the repo, and its cluster merged since
        if (!self::has($cluster, $link)) {
            $link = $this->toLink($cluster, $kind, $ref);
        }

        return $this->change($id, function (Cluster $cluster) use ($id, $link): void {
            if (!self::has($cluster, $link)) {
                throw new TriageError("Cluster {$id} has no link {$link->key()}");
            }
            $this->clusters->setLinks($id, array_values(array_filter(
                $cluster->links,
                static fn(ClusterLink $l): bool => $l->key() !== $link->key(),
            )));
        });
    }

    /**
     * Moves everything of `$from` into `$into`, whose status and title stay.
     *
     * @return Cluster `$into`
     * @throws TriageError
     */
    public function merge(int $from, int $into): Cluster
    {
        if ($from === $into) {
            throw new TriageError("Cluster {$from} can't be merged into itself");
        }

        return $this->change($into, function (Cluster $target) use ($from, $into): void {
            if ($this->open($from)->projectId !== $target->projectId) {
                throw new TriageError("Clusters {$from} and {$into} are of different projects");
            }
            $this->clusters->merge($from, $into);
        });
    }

    /**
     * Moves some of a cluster's failures to a new cluster and pins their signatures to it: the next failure like one of
     * them goes there, also when failures with the same signature stayed behind. `recluster` leaves both parts alone.
     *
     * @param list<int> $failureIds
     * @return Cluster the new one
     * @throws TriageError
     */
    public function split(int $id, array $failureIds): Cluster
    {
        $failureIds = array_values(array_unique($failureIds));
        if ($failureIds === []) {
            throw new TriageError('A split needs the failures to move');
        }

        return $this->store->transaction(function () use ($id, $failureIds): Cluster {
            $cluster = $this->open($id);
            $members = array_column($this->failures->ofCluster($id), null, 'id');
            $foreign = array_diff($failureIds, array_keys($members));
            if ($foreign !== []) {
                throw new TriageError('Not in cluster ' . $id . ': ' . (count($foreign) === 1 ? 'failure ' : 'failures ') . implode(', ', $foreign));
            }
            if (count($failureIds) === count($members)) {
                throw new TriageError("These are all of cluster {$id}'s failures, so there is nothing to split");
            }
            $first = $members[$failureIds[0]];
            $new = $this->clusters->add($cluster->projectId, $first['signature'], Signature::title(
                $first['kind'],
                $first['class'],
                $first['message'],
                $first['frame'],
                $first['check'],
            ));
            foreach ($failureIds as $failureId) {
                $this->failures->setCluster($failureId, $new);
                $this->clusters->setSignature($cluster->projectId, $members[$failureId]['signature'], $new);
            }
            $this->clusters->recount($cluster->projectId);

            return $this->clusters->resolve($new);
        });
    }

    /**
     * Runs a change in a transaction, on the cluster as it is by then.
     *
     * @param \Closure(Cluster): mixed $do
     */
    private function change(int $id, \Closure $do): Cluster
    {
        return $this->store->transaction(function () use ($id, $do): Cluster {
            $do($this->open($id));

            return $this->open($id);
        });
    }

    /** @throws TriageError when there is no such cluster, or it was merged into another */
    private function open(int $id): Cluster
    {
        $cluster = $this->clusters->get($id) ?? throw new TriageError("No cluster {$id}");
        if ($cluster->mergedInto !== null) {
            throw new TriageError("Cluster {$id} was merged into {$this->clusters->resolve($id)->id}; use that one");
        }

        return $cluster;
    }

    private static function has(Cluster $cluster, ClusterLink $link): bool
    {
        return in_array($link->key(), array_map(static fn(ClusterLink $l): string => $l->key(), $cluster->links), true);
    }

    private function toLink(Cluster $cluster, LinkKind $kind, string $ref): ClusterLink
    {
        if ($kind === LinkKind::Commit) {
            return new ClusterLink($kind, $this->commit($cluster, $ref));
        }
        if (preg_match('/^[1-9]\d{0,17}$/D', $ref) !== 1) {
            throw new TriageError("A {$kind->value} link needs a number, got \"{$ref}\"");
        }
        if ($kind === LinkKind::Cluster) {
            if ($ref === (string) $cluster->id) {
                throw new TriageError("Cluster {$ref} can't be linked to itself");
            }
            // Of any project: the games share their harness, so they can share a bug
            $this->open((int) $ref);
        }

        return new ClusterLink($kind, $ref);
    }

    private function commit(Cluster $cluster, string $commit): string
    {
        $project = (new Projects($this->store))->get($cluster->projectId) ?? throw new TriageError("Cluster {$cluster->id} has no project");

        return $this->history->resolve($project->repoPath, $commit) ?? throw new TriageError("No commit \"{$commit}\" in {$project->repoPath}");
    }
}
