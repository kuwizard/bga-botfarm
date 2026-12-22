<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Server\Failures\ReclusterReport;
use Botfarm\Server\Failures\Signature;
use Botfarm\Server\Store\ClusterStatus;

/** `Clusterer::recluster`. A failure stored with another signature than today's is one from before the normalizer changed. */
final class ReclusterTest extends ClusterTestCase
{
    private function recluster(): ReclusterReport
    {
        return $this->clusterer->recluster($this->projectId, $this->clock->now());
    }

    private function signature(string $message): string
    {
        return Signature::ofFields('exception', 'LogicException', $message, null, null);
    }

    public function testNothingChangesWhenTheNormalizerDidNot(): void
    {
        $a = $this->assigned('a');
        $this->clusters->merge($b = $this->assigned('b'), $a);
        $this->store->execute('UPDATE failures SET cluster_id = ?', [$a]);

        $report = $this->recluster();

        self::assertSame(['failures' => 2, 'changed' => 0, 'assigned' => 0, 'created' => [], 'merged' => []], $report->toArray());
        self::assertSame([2, 0], [$this->clusters->get($a)?->count, $this->clusters->get($b)?->count]);
    }

    public function testAClusterFollowsItsRenamedSignature(): void
    {
        $id = $this->assigned('x 1', 'old');
        $this->clusters->setStatus($id, ClusterStatus::Investigating);

        self::assertSame([1, 0, []], [$this->recluster()->changed, $this->recluster()->changed, $this->recluster()->created]);

        self::assertSame($id, $this->assigned('x 2'), 'new failures find it too');
        self::assertSame(ClusterStatus::Investigating, $this->clusters->get($id)?->status);
    }

    public function testSeveralClustersThatBecomeOneKeepTheTriagedOne(): void
    {
        $plain = $this->assigned('x 1', 'old1');
        $noted = $this->assigned('x 2', 'old2');
        $this->store->execute("INSERT INTO cluster_notes (cluster_id, author, body, at) VALUES (?, 'pavel', 'seen it', '2026-12-05T12:00:00Z')", [$noted]);
        $fixed = $this->assigned('x 3', 'old3');
        $this->clusters->setStatus($fixed, ClusterStatus::Fixed);

        $report = $this->recluster();

        self::assertSame([['from' => $plain, 'into' => $noted], ['from' => $fixed, 'into' => $noted]], $report->toArray()['merged']);
        self::assertSame([3, 0, 0], [$this->clusters->get($noted)?->count, $this->clusters->get($plain)?->count, $this->clusters->get($fixed)?->count]);
        self::assertSame($noted, $this->clusters->resolve($plain)->id);
    }

    public function testUntouchedClustersThatBecomeOneKeepTheOldest(): void
    {
        $first = $this->assigned('x 1', 'old1');
        $second = $this->assigned('x 2', 'old2');

        self::assertSame([$second => $first], $this->recluster()->merged);
    }

    public function testAClusterThatSplitsStaysWithTheBiggestPart(): void
    {
        $id = $this->assigned('a', 'old');
        $this->assigned('b', 'old');
        $this->assigned('b', 'old');

        $report = $this->recluster();

        self::assertCount(1, $report->created);
        self::assertSame([], $report->merged);
        self::assertSame([$id, $report->created[0]], [$this->assigned('b'), $this->assigned('a')]);
        self::assertSame('LogicException: a', $this->clusters->get($report->created[0])?->title);
        self::assertSame([3, 2], [$this->clusters->get($id)?->count, $this->clusters->resolve($report->created[0])->count]);
    }

    public function testASignatureSomeFailuresKeepKeepsItsCluster(): void
    {
        $id = $this->assigned('a');
        $this->assigned('b', $this->signature('a'));
        $this->assigned('b', $this->signature('a'));

        $report = $this->recluster();

        self::assertCount(1, $report->created);
        self::assertSame([$id, $report->created[0]], [$this->assigned('a'), $this->assigned('b')]);
    }

    public function testAManualMergeSurvives(): void
    {
        $a = $this->assigned('a', 'old1');
        $b = $this->assigned('b', 'old2');
        $this->clusters->merge($a, $b);

        $report = $this->recluster();

        self::assertSame([2, [], []], [$report->changed, $report->created, $report->merged]);
        self::assertSame([$b, $b], [$this->assigned('a'), $this->assigned('b')]);
    }

    public function testAFailureMovedByHandStays(): void
    {
        $id = $this->assigned('a', 'old');
        $byHand = $this->assigned('split off');
        $moved = $this->failure('a', 'old');
        $this->failures->setCluster($moved, $byHand);

        $this->recluster();

        self::assertSame([$byHand, $id], [$this->clusterOf($moved), $this->assigned('a')]);
        self::assertSame(2, $this->clusters->get($byHand)?->count);
    }

    public function testAnOldSignatureWithNoClusterOfItsOwnMovesNothing(): void
    {
        $byHand = $this->assigned('split off');
        $moved = $this->failure('a', 'never registered');
        $this->failures->setCluster($moved, $byHand);

        $report = $this->recluster();

        self::assertSame($byHand, $this->clusterOf($moved));
        self::assertCount(1, $report->created, 'the next failure like it has a cluster to go to');
    }

    public function testFailuresWithoutAClusterGetOne(): void
    {
        $ids = [$this->failure('x 1', 'old'), $this->failure('x 2')];

        $report = $this->recluster();

        self::assertSame([2, 1, 2], [$report->failures, $report->changed, $report->assigned]);
        self::assertSame($this->clusterOf($ids[0]), $this->clusterOf($ids[1]));
        self::assertSame(2, $this->clusters->get($this->clusterOf($ids[0]) ?? 0)?->count);
    }

    public function testGamesThatDifferedStayTogether(): void
    {
        $id = $this->assigned('two different games', Signature::NONDETERMINISM);
        $this->store->execute("UPDATE failures SET kind = 'nondeterminism'");

        self::assertSame(0, $this->recluster()->changed);
        self::assertSame(1, $this->clusters->get($id)?->count);
    }
}
