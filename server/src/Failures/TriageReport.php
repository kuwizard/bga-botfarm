<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

use Botfarm\Common\Clock;
use Botfarm\Common\CodeId;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\ClusterNotes;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Cluster;
use Botfarm\Server\Store\Record\ClusterLink;
use Botfarm\Server\Store\Record\ClusterNote;
use Botfarm\Server\Store\Record\Failure;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\Store;

/**
 * Reads clusters and failures for triage. The arrays are `farm`'s `--json` output, a contract (PLAN.md §4.9): add
 * keys, never rename or drop one.
 *
 * @phpstan-type Note array{id: int, cluster: int, author: string, at: string, body: string}
 * @phpstan-type CodeCount array{code: ?string, count: int, first_seen: string, last_seen: string}
 * @phpstan-type Summary array{id: int, status: string, title: string, count: int, last_7_days: int, first_seen: ?string, last_seen: ?string,
 *     fixed_in_commit: ?string, fixed_at: ?string, links: list<array{kind: string, ref: string}>, codes: list<CodeCount>, notes: int, last_note: ?Note}
 * @phpstan-type Sample array{id: int, seed: int, name: string, code: ?string, at: string, message: ?string, frame: ?string, check: ?string,
 *     move: ?int, text: string, truncated: bool}
 * @phpstan-type Replay array{run: string, code: string, commit: ?string, status: string, created_at: string, finished_at: ?string, total: int, played: int,
 *     failed: int, elsewhere: list<array{id: int, status: string, title: string, count: int}>}
 * @phpstan-type Details array{id: int, project: string, status: string, title: string, count: int, last_7_days: int, first_seen: ?string,
 *     last_seen: ?string, fixed_in_commit: ?string, fixed_at: ?string, merged_into: ?int, merged_from: list<int>, signatures: list<string>,
 *     links: list<array{kind: string, ref: string}>, codes: list<CodeCount>, replays: list<Replay>, notes: list<Note>, samples: list<Sample>}
 * @phpstan-type Whole array{id: int, project: string, cluster: ?int, seed: int, name: string, code: ?string, run: ?string, client: ?string,
 *     at: string, source: string, duration_ms: ?int, env: array<string, mixed>|\stdClass|null, kind: ?string, class: ?string, message: ?string,
 *     frame: ?string, check: ?string, move: ?int, signature: string, detail: array<string, mixed>|\stdClass|null, text: string}
 */
final class TriageReport
{
    /** A sample shows how the failure starts; `farm failure show` has all of it, 40 KB for a long game. */
    public const int SAMPLE_BYTES = 4000;

    private readonly Clusters $clusters;
    private readonly Failures $failures;
    private readonly ClusterNotes $notes;
    private readonly Projects $projects;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->clusters = new Clusters($store);
        $this->failures = new Failures($store);
        $this->notes = new ClusterNotes($store);
        $this->projects = new Projects($store);
    }

    /**
     * A project's clusters: new and regressed ones first, then by failures in the last 7 days, then by all of them.
     * Those merged into another aren't listed.
     *
     * @param list<ClusterStatus> $statuses only these; empty = all
     * @param ?\DateTimeImmutable $since only clusters that got a failure from then on
     * @return array{project: string, clusters: list<Summary>}
     */
    public function clusters(Project $project, array $statuses = [], ?\DateTimeImmutable $since = null): array
    {
        $recent = $this->failures->countsSince($project->id, $this->weekAgo());
        $codes = $this->failures->codesOfClusters($project->id);
        $list = [];
        foreach ($this->clusters->ofProject($project->id) as $cluster) {
            if (($statuses !== [] && !in_array($cluster->status, $statuses, true)) || ($since !== null && ($cluster->lastSeen === null || $cluster->lastSeen < $since))) {
                continue;
            }
            $notes = $this->notes->of($this->clusters->family($cluster->id));
            $list[] = [
                'id' => $cluster->id, 'status' => $cluster->status->value, 'title' => $cluster->title,
                'count' => $cluster->count, 'last_7_days' => $recent[$cluster->id] ?? 0,
                'first_seen' => self::time($cluster->firstSeen), 'last_seen' => self::time($cluster->lastSeen),
                'fixed_in_commit' => $cluster->fixedInCommit, 'fixed_at' => self::time($cluster->fixedAt),
                'links' => self::links($cluster), 'codes' => $codes[$cluster->id] ?? [],
                'notes' => count($notes), 'last_note' => $notes === [] ? null : self::note($notes[0]),
            ];
        }
        usort($list, self::byUrgency(...));

        return ['project' => $project->name, 'clusters' => $list];
    }

    /**
     * The order of {@see clusters()}.
     *
     * @param array{id: int, status: string, count: int, last_7_days: int, ...} $a
     * @param array{id: int, status: string, count: int, last_7_days: int, ...} $b
     */
    public static function byUrgency(array $a, array $b): int
    {
        $urgent = [ClusterStatus::New->value, ClusterStatus::Regressed->value];

        return [in_array($b['status'], $urgent, true), $b['last_7_days'], $b['count'], $a['id']]
            <=> [in_array($a['status'], $urgent, true), $a['last_7_days'], $a['count'], $b['id']];
    }

    /**
     * One cluster, with its notes (the latest first, those of the clusters merged into it too) and its latest failures.
     * One that was merged can still be read: `merged_into` says where its failures are.
     *
     * @return Details
     * @throws TriageError
     */
    public function cluster(int $id, int $samples): array
    {
        $cluster = $this->clusters->get($id) ?? throw new TriageError("No cluster {$id}");
        $family = $this->clusters->family($id);

        return [
            'id' => $id, 'project' => $this->projectName($cluster->projectId), 'status' => $cluster->status->value, 'title' => $cluster->title,
            'count' => $cluster->count, 'last_7_days' => $this->failures->countsSince($cluster->projectId, $this->weekAgo())[$id] ?? 0,
            'first_seen' => self::time($cluster->firstSeen), 'last_seen' => self::time($cluster->lastSeen),
            'fixed_in_commit' => $cluster->fixedInCommit, 'fixed_at' => self::time($cluster->fixedAt),
            'merged_into' => $cluster->mergedInto, 'merged_from' => array_slice($family, 1),
            'signatures' => $this->clusters->signaturesOf($id), 'links' => self::links($cluster),
            'codes' => $this->failures->codesOfClusters($cluster->projectId, $id)[$id] ?? [],
            'replays' => $this->replays($id),
            'notes' => array_map(self::note(...), $this->notes->of($family)),
            'samples' => array_map($this->sample(...), $this->failures->latestOf($id, $samples)),
        ];
    }

    /**
     * What came of the cluster's replays (G4), the newest first, those of the clusters merged into it too. `failed` is how
     * many games failed in this cluster again, `elsewhere` the clusters the others failed in: a game that dies of something
     * else first says nothing about the fix. `commit` is what the cluster is fixed in if none failed; null when the code
     * wasn't committed as it was.
     *
     * @return list<Replay>
     */
    public function replays(int $id): array
    {
        $runs = (new Runs($this->store))->replaysOf($this->clusters->family($id));
        $ids = array_column($runs, 'id');
        $tallies = (new Results($this->store))->tallies($ids);
        $clusters = $this->clusters->ofRuns($ids, resultsOnly: true);
        $replays = [];
        foreach ($runs as $run) {
            $code = (new Codes($this->store))->get($run->codeId) ?? throw new \LogicException("Run {$run->id} has no code"); // a foreign key
            $byClient = $tallies[$run->id] ?? [];
            $failedIn = $clusters[$run->id] ?? [];
            $replays[] = [
                'run' => $run->id, 'code' => $code->code, 'commit' => CodeId::parse($code->code)->isClean() ? $code->commitSha : null,
                'status' => $run->status->value, 'created_at' => Time::format($run->createdAt), 'finished_at' => self::time($run->finishedAt),
                'total' => $run->total, 'played' => array_sum(array_column($byClient, 'pass')) + array_sum(array_column($byClient, 'fail')),
                'failed' => array_column($failedIn, 'count', 'id')[$id] ?? 0,
                'elsewhere' => array_values(array_filter($failedIn, static fn(array $c): bool => $c['id'] !== $id)),
            ];
        }

        return $replays;
    }

    /**
     * One failure with its whole text.
     *
     * @return Whole
     * @throws TriageError
     */
    public function failure(int $id): array
    {
        $f = $this->failures->get($id) ?? throw new TriageError("No failure {$id}");
        $result = $f->jobId === null ? null : (new Results($this->store))->get($f->jobId);
        // A game that ended differently when played again (§4.4) isn't the job's result, whose client and time would mislead
        $result = $result?->failureId === $id ? $result : null;

        return [
            'id' => $id, 'project' => $this->projectName($f->projectId), 'cluster' => $f->clusterId, 'seed' => $f->seed, 'name' => $f->name,
            'code' => $this->code($f), 'run' => $f->jobId === null ? null : (new Jobs($this->store))->get($f->jobId)?->runId,
            'client' => $result === null ? null : (new Clients($this->store))->get($result->clientId)?->name,
            'at' => Time::format($f->at), 'source' => $f->source, 'duration_ms' => $result?->durationMs, 'env' => self::object($f->env),
            'kind' => $f->kind, 'class' => $f->class, 'message' => self::utf8($f->message), 'frame' => $f->frame, 'check' => $f->checkId,
            'move' => $f->move, 'signature' => $f->signature, 'detail' => self::object($f->detail), 'text' => mb_scrub($f->text, 'UTF-8'),
        ];
    }

    /** @return Sample */
    private function sample(Failure $f): array
    {
        return [
            'id' => $f->id, 'seed' => $f->seed, 'name' => $f->name, 'code' => $this->code($f), 'at' => Time::format($f->at),
            'message' => self::utf8($f->message), 'frame' => $f->frame, 'check' => $f->checkId, 'move' => $f->move,
            'text' => mb_strcut(mb_scrub($f->text, 'UTF-8'), 0, self::SAMPLE_BYTES, 'UTF-8'),
            'truncated' => strlen($f->text) > self::SAMPLE_BYTES,
        ];
    }

    /** @return Note */
    private static function note(ClusterNote $note): array
    {
        return ['id' => $note->id, 'cluster' => $note->clusterId, 'author' => $note->author->value, 'at' => Time::format($note->at), 'body' => $note->body];
    }

    /** @return list<array{kind: string, ref: string}> */
    private static function links(Cluster $cluster): array
    {
        return array_map(static fn(ClusterLink $l): array => $l->toArray(), $cluster->links);
    }

    private function code(Failure $f): ?string
    {
        return $f->codeId === null ? null : (new Codes($this->store))->get($f->codeId)?->code;
    }

    private function projectName(int $id): string
    {
        return $this->projects->get($id)->name ?? throw new TriageError("No project {$id}");
    }

    private function weekAgo(): \DateTimeImmutable
    {
        return $this->clock->now()->modify('-7 days');
    }

    private static function time(?\DateTimeImmutable $time): ?string
    {
        return $time === null ? null : Time::format($time);
    }

    /**
     * An empty array would be `[]` in the JSON, where a reader expects an object.
     *
     * @param ?array<string, mixed> $value
     * @return array<string, mixed>|\stdClass|null
     */
    private static function object(?array $value): array|\stdClass|null
    {
        return $value === [] ? new \stdClass() : $value;
    }

    /** An imported file may hold any bytes, and JSON takes only UTF-8. */
    private static function utf8(?string $text): ?string
    {
        return $text === null ? null : mb_scrub($text, 'UTF-8');
    }
}
