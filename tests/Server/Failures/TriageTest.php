<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Common\Time;
use Botfarm\Server\Failures\Triage;
use Botfarm\Server\Failures\TriageError;
use Botfarm\Server\Store\ClusterNotes;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\LinkKind;
use Botfarm\Server\Store\NoteAuthor;
use Botfarm\Server\Store\Record\Cluster;
use Botfarm\Server\Store\Record\ClusterLink;
use Botfarm\Server\Store\StoreException;
use PHPUnit\Framework\Attributes\DataProvider;

/** `Triage`: statuses, notes, links, merge and split. */
final class TriageTest extends ClusterTestCase
{
    private Triage $triage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->triage = new Triage($this->store, $this->clock, $this->history);
    }

    private function cluster(int $id): Cluster
    {
        return $this->clusters->get($id) ?? throw new \LogicException("no cluster {$id}");
    }

    /** @param \Closure(): mixed $do */
    private static function assertRefused(string $message, \Closure $do): void
    {
        try {
            $do();
        } catch (TriageError $e) {
            self::assertSame($message, $e->getMessage());

            return;
        }
        self::fail("not refused: {$message}");
    }

    /** @return list<string> */
    private static function links(Cluster $cluster): array
    {
        return array_map(static fn(ClusterLink $l): string => $l->key(), $cluster->links);
    }

    /** @return iterable<string, array{ClusterStatus, ClusterStatus}> */
    public static function transitions(): iterable
    {
        foreach (ClusterStatus::cases() as $from) {
            foreach (ClusterStatus::cases() as $to) {
                yield "{$from->value} to {$to->value}" => [$from, $to];
            }
        }
    }

    #[DataProvider('transitions')]
    public function testEveryTransitionOfAClusterThatWasFixedOnce(ClusterStatus $from, ClusterStatus $to): void
    {
        $id = $this->assigned('x');
        $this->clusters->setFixed($id, 'earlier', $this->clock->now());
        $this->clusters->setStatus($id, $from);
        $this->clock->advance(60);

        $cluster = $this->triage->setStatus($id, $to, $to === ClusterStatus::Fixed ? 'abc' : null);

        self::assertEquals($cluster, $this->cluster($id));
        self::assertSame($to, $cluster->status);
        self::assertSame(
            $to === ClusterStatus::Fixed ? [str_pad('abc', 40, '0'), '2026-12-05T12:01:00Z'] : ['earlier', '2026-12-05T12:00:00Z'],
            [$cluster->fixedInCommit, Time::format($cluster->fixedAt ?? throw new \LogicException())],
        );
    }

    #[DataProvider('transitions')]
    public function testEveryTransitionOfAClusterThatNeverWas(ClusterStatus $from, ClusterStatus $to): void
    {
        $id = $this->assigned('x');
        $this->clusters->setStatus($id, $from);
        $refusal = match ($to) {
            ClusterStatus::Fixed => 'fixed needs the commit of the fix; until it is committed, the status is fix-pending',
            ClusterStatus::Regressed => "Cluster {$id} was never fixed, so it can't be regressed",
            default => null,
        };
        if ($refusal === null) {
            self::assertSame($to, $this->triage->setStatus($id, $to)->status);
        } else {
            self::assertRefused($refusal, fn() => $this->triage->setStatus($id, $to));
            self::assertSame($from, $this->cluster($id)->status);
        }
        self::assertNull($this->cluster($id)->fixedInCommit);
    }

    public function testTheCommitOfTheFixMustBeInTheRepoAndGoesWithFixedOnly(): void
    {
        $id = $this->assigned('x');

        self::assertRefused('No commit "gone" in /Users/p/BGA/nemesis', fn() => $this->triage->setStatus($id, ClusterStatus::Fixed, 'gone'));
        self::assertRefused('Only fixed takes the commit of the fix, not wontfix', fn() => $this->triage->setStatus($id, ClusterStatus::Wontfix, 'abc'));
        self::assertSame(ClusterStatus::New, $this->cluster($id)->status);
    }

    public function testAFixMarkedByHandIsWhatARegressionIsCheckedAgainst(): void
    {
        $id = $this->assigned('x');
        $this->triage->setStatus($id, ClusterStatus::Fixed, 'abc');
        $this->contains = true;

        $this->assigned('x');

        self::assertSame(['/Users/p/BGA/nemesis ' . str_repeat('a', 40) . ' ' . str_pad('abc', 40, '0')], $this->asked);
        self::assertSame(ClusterStatus::Regressed, $this->cluster($id)->status);
    }

    public function testNotesAreAddedAndNeverChanged(): void
    {
        $id = $this->assigned('x');
        $this->triage->note($id, NoteAuthor::Claude, "\n- a list\n  - inside\n");
        $this->triage->note($id, NoteAuthor::Pavel, 'the same second');
        $this->clock->advance(60);
        $this->triage->note($id, NoteAuthor::Claude, '    indented code');

        $notes = (new ClusterNotes($this->store))->of([$id]);

        self::assertSame(['    indented code', 'the same second', "- a list\n  - inside"], array_column($notes, 'body'));
        self::assertSame([NoteAuthor::Claude, NoteAuthor::Pavel, NoteAuthor::Claude], array_column($notes, 'author'));
        self::assertSame('2026-12-05T12:01:00Z', Time::format($notes[0]->at));
        self::assertRefused('The note is empty', fn() => $this->triage->note($id, NoteAuthor::Pavel, " \n "));
        self::assertRefused('The note is not UTF-8 text', fn() => $this->triage->note($id, NoteAuthor::Pavel, "\xff"));
    }

    public function testLinks(): void
    {
        [$id, $other] = [$this->assigned('x'), $this->assigned('y')];
        $sha = str_pad('abc', 40, '0');

        $this->triage->link($id, LinkKind::Commit, 'abc');
        $this->triage->link($id, LinkKind::Bug, '123456');
        $this->triage->link($id, LinkKind::Bug, '123456');
        self::assertSame(["commit:{$sha}", 'bug:123456', "cluster:{$other}"], self::links($this->triage->link($id, LinkKind::Cluster, (string) $other)));
        self::assertTrue($this->clusters->isTriaged($this->cluster($id)));

        self::assertSame(['bug:123456', "cluster:{$other}"], self::links($this->triage->unlink($id, LinkKind::Commit, 'abc')), 'found by its short hash');
        $this->triage->unlink($id, LinkKind::Bug, '123456');
        self::assertRefused("Cluster {$id} has no link bug:123456", fn() => $this->triage->unlink($id, LinkKind::Bug, '123456'));

        self::assertRefused('A bug link needs a number, got "#12"', fn() => $this->triage->link($id, LinkKind::Bug, '#12'));
        self::assertRefused("Cluster {$id} can't be linked to itself", fn() => $this->triage->link($id, LinkKind::Cluster, (string) $id));
        self::assertRefused('No cluster 99', fn() => $this->triage->link($id, LinkKind::Cluster, '99'));
        self::assertRefused('No commit "gone" in /Users/p/BGA/nemesis', fn() => $this->triage->link($id, LinkKind::Commit, 'gone'));
    }

    public function testALinkToWhatIsGoneCanBeRemoved(): void
    {
        [$id, $other, $third] = [$this->assigned('x'), $this->assigned('y'), $this->assigned('z')];
        $this->clusters->setLinks($id, [new ClusterLink(LinkKind::Commit, 'gone'), new ClusterLink(LinkKind::Cluster, (string) $other)]);
        $this->triage->merge($other, $third);

        $this->triage->unlink($id, LinkKind::Commit, 'gone');
        self::assertSame([], $this->triage->unlink($id, LinkKind::Cluster, (string) $other)->links);
    }

    public function testAMergeMovesEverythingAndTheNotesAreReadThroughIt(): void
    {
        [$a, $b] = [$this->assigned('a'), $this->assigned('b')];
        $this->clock->advance(3600);
        $this->assigned('a');
        foreach ([[$a, 'cluster', (string) $b], [$a, 'bug', '1'], [$a, 'bug', '2'], [$b, 'bug', '1']] as [$on, $kind, $ref]) {
            $this->triage->link($on, LinkKind::from($kind), $ref);
        }
        $this->triage->note($a, NoteAuthor::Pavel, 'from a');
        $this->triage->setStatus($b, ClusterStatus::Investigating);

        $merged = $this->triage->merge($a, $b);

        self::assertSame([$b, 3, ClusterStatus::Investigating, 'LogicException: b'], [$merged->id, $merged->count, $merged->status, $merged->title]);
        self::assertSame('2026-12-05T13:00:00Z', Time::format($merged->lastSeen ?? throw new \LogicException()));
        self::assertSame(['bug:1', 'bug:2'], self::links($merged), 'each once, and not the one to itself');
        self::assertCount(2, $this->clusters->signaturesOf($b));
        self::assertSame([$b, 0, [], null], [$this->cluster($a)->mergedInto, $this->cluster($a)->count, $this->cluster($a)->links, $this->cluster($a)->lastSeen]);
        self::assertSame($b, $this->assigned('a'), 'the next one goes there too');

        $c = $this->assigned('c');
        $this->triage->merge($b, $c);
        self::assertSame([$c, $a, $b], $this->clusters->family($c));
        self::assertSame(['from a'], array_column((new ClusterNotes($this->store))->of($this->clusters->family($c)), 'body'));
        self::assertSame([$c], array_column($this->clusters->ofProject($this->projectId), 'id'));
    }

    public function testMergesThatMakeNoSense(): void
    {
        [$a, $b, $c] = [$this->assigned('a'), $this->assigned('b'), $this->assigned('c')];
        $robinson = $this->project('robinson');
        $other = $this->clusterer->assign($this->failure('a', codeId: $this->code($robinson), projectId: $robinson), $this->clock->now());

        self::assertRefused("Cluster {$a} can't be merged into itself", fn() => $this->triage->merge($a, $a));
        self::assertRefused("Clusters {$a} and {$other} are of different projects", fn() => $this->triage->merge($a, $other));
        self::assertRefused('No cluster 99', fn() => $this->triage->merge($a, 99));
        self::assertRefused('No cluster 99', fn() => $this->triage->merge(99, $a));

        $this->triage->merge($a, $b);
        $this->triage->merge($b, $c);
        self::assertRefused("Cluster {$a} was merged into {$c}; use that one", fn() => $this->triage->merge($a, $c));
        self::assertRefused("Cluster {$b} was merged into {$c}; use that one", fn() => $this->triage->merge($c, $b));
    }

    public function testAMergedClusterTakesNoChanges(): void
    {
        [$a, $b] = [$this->assigned('a'), $this->assigned('b')];
        $this->triage->merge($a, $b);
        foreach ([
            fn() => $this->triage->setStatus($a, ClusterStatus::Wontfix),
            fn() => $this->triage->note($a, NoteAuthor::Pavel, 'x'),
            fn() => $this->triage->link($a, LinkKind::Bug, '1'),
            fn() => $this->triage->unlink($a, LinkKind::Bug, '1'),
            fn() => $this->triage->link($b, LinkKind::Cluster, (string) $a),
            fn() => $this->triage->split($a, [1]),
        ] as $change) {
            self::assertRefused("Cluster {$a} was merged into {$b}; use that one", $change);
        }
    }

    public function testASplitMovesTheFailuresAndPinsTheirSignature(): void
    {
        $ids = [$this->failure('x 1'), $this->failure('x 2'), $this->failure('x 3')];
        foreach ($ids as $failure) {
            $this->clusterer->assign($failure, $this->clock->now());
        }
        $id = $this->clusterOf($ids[0]) ?? throw new \LogicException();
        $this->triage->setStatus($id, ClusterStatus::Wontfix);

        $new = $this->triage->split($id, [$ids[1], $ids[2], $ids[1]]);

        self::assertSame([ClusterStatus::New, 2, 'LogicException: x n'], [$new->status, $new->count, $new->title]);
        self::assertSame([$id, $new->id, $new->id], array_map($this->clusterOf(...), $ids));
        self::assertSame([1, ClusterStatus::Wontfix], [$this->cluster($id)->count, $this->cluster($id)->status]);
        self::assertSame($new->id, $this->assigned('x 4'), 'the next one goes to the new cluster');

        self::assertSame([], $this->clusterer->recluster($this->projectId, $this->clock->now())->created);
        self::assertSame([$id, $new->id, $new->id], array_map($this->clusterOf(...), $ids), 'recluster leaves both parts');
    }

    public function testAReclusterWithNewSignaturesKeepsASplit(): void
    {
        $ids = [$this->failure('x 1', 'old'), $this->failure('x 2', 'old')];
        foreach ($ids as $failure) {
            $this->clusterer->assign($failure, $this->clock->now());
        }
        $id = $this->clusterOf($ids[0]) ?? throw new \LogicException();
        $new = $this->triage->split($id, [$ids[1]])->id;

        self::assertSame(2, $this->clusterer->recluster($this->projectId, $this->clock->now())->changed);

        self::assertSame([$id, $new, $new], [$this->clusterOf($ids[0]), $this->clusterOf($ids[1]), $this->assigned('x 3')]);
    }

    public function testASplitCanUndoAMerge(): void
    {
        $failure = $this->failure('a');
        $a = $this->clusterer->assign($failure, $this->clock->now());
        $b = $this->assigned('b');
        $this->triage->merge($a, $b);

        $new = $this->triage->split($b, [$failure]);

        self::assertSame([$new->id, $b], [$this->assigned('a'), $this->assigned('b')]);
        self::assertSame('LogicException: a', $new->title);
    }

    public function testSplitsThatMakeNoSense(): void
    {
        [$one, $two] = [$this->failure('x'), $this->failure('x')];
        $id = $this->clusterer->assign($one, $this->clock->now());
        $this->clusterer->assign($two, $this->clock->now());
        $this->assigned('y');

        self::assertRefused('A split needs the failures to move', fn() => $this->triage->split($id, []));
        self::assertRefused("Not in cluster {$id}: failure 3", fn() => $this->triage->split($id, [$one, 3]));
        self::assertRefused("Not in cluster {$id}: failures 3, 99", fn() => $this->triage->split($id, [3, 99]));
        self::assertRefused("These are all of cluster {$id}'s failures, so there is nothing to split", fn() => $this->triage->split($id, [$one, $two]));
        self::assertRefused('No cluster 99', fn() => $this->triage->split(99, [$one]));
        self::assertSame(2, $this->cluster($id)->count);
    }

    public function testABrokenLinkInTheDatabaseIsAnError(): void
    {
        $id = $this->assigned('x');
        foreach (['[1]', '[{"kind":"tweet","ref":"1"}]', '[{"kind":"bug","ref":1}]'] as $json) {
            $this->store->execute('UPDATE clusters SET links = ?', [$json]);
            try {
                $this->clusters->get($id);
                self::fail("read: {$json}");
            } catch (StoreException $e) {
                self::assertSame('clusters.links: not a link: ' . substr($json, 1, -1), $e->getMessage());
            }
        }
    }

    public function testMergingRowsThatAreNotThereIsAnError(): void
    {
        $id = $this->assigned('x');
        foreach ([[99, $id], [$id, 99]] as [$from, $into]) {
            try {
                $this->clusters->merge($from, $into);
                self::fail('merged');
            } catch (StoreException $e) {
                self::assertSame('No cluster 99', $e->getMessage());
            }
        }
    }
}
