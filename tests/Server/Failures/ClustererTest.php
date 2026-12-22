<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;
use Botfarm\Server\Failures\Clusterer;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\StoreException;

/** `Clusterer::assign`: new clusters, known ones, merges, and regressions. */
final class ClustererTest extends ClusterTestCase
{
    public function testANewSignatureMakesAClusterAndAKnownOneJoinsIt(): void
    {
        $first = $this->failure('No card 7 left');
        $id = $this->clusterer->assign($first, $this->clock->now());
        $this->clock->advance(60);
        self::assertSame($id, $this->assigned('No card 12 left'));
        self::assertNotSame($id, $this->assigned('Something else'));

        $cluster = $this->clusters->get($id) ?? throw new \LogicException();
        self::assertSame(
            ['LogicException: no card n left', ClusterStatus::New, 2, $this->projectId, null],
            [$cluster->title, $cluster->status, $cluster->count, $cluster->projectId, $cluster->mergedInto],
        );
        self::assertSame(
            ['2026-12-05T12:00:00Z', '2026-12-05T12:01:00Z'],
            [Time::format($cluster->firstSeen ?? throw new \LogicException()), Time::format($cluster->lastSeen ?? throw new \LogicException())],
        );
        self::assertSame($id, $this->clusterOf($first));
        self::assertSame([], $this->asked, 'git is only asked about fixed clusters');
    }

    public function testAnOlderFailureMovesFirstSeenOnly(): void
    {
        $id = $this->assigned('x');
        $this->store->execute("UPDATE failures SET at = '2026-11-01T00:00:00Z' WHERE id = ?", [$old = $this->failure('x')]);
        $this->clusterer->assign($old, $this->clock->now());

        $cluster = $this->clusters->get($id);
        self::assertSame(['2026-11-01', '2026-12-05'], [$cluster?->firstSeen?->format('Y-m-d'), $cluster?->lastSeen?->format('Y-m-d')]);
    }

    public function testTheSameSignatureInAnotherProjectIsAnotherCluster(): void
    {
        $id = $this->assigned('Deadlock found');
        $robinson = $this->project('robinson');

        $other = $this->clusterer->assign($this->failure('Deadlock found', codeId: $this->code($robinson), projectId: $robinson), $this->clock->now());

        self::assertNotSame($id, $other);
        self::assertSame($robinson, $this->clusters->get($other)?->projectId);
    }

    public function testMergesAreFollowed(): void
    {
        [$a, $b, $c] = [$this->assigned('a'), $this->assigned('b'), $this->assigned('c')];
        $this->clusters->merge($a, $b);
        $this->clusters->merge($b, $c);

        self::assertSame($c, $this->assigned('a'));
    }

    public function testBrokenRowsAreErrors(): void
    {
        [$a, $b] = [$this->assigned('a'), $this->assigned('b')];
        $this->clusters->merge($a, $b);
        $this->clusters->merge($b, $a);
        foreach ([
            "Cluster {$a} is merged into itself" => fn() => $this->clusters->resolve($a),
            'No cluster 99' => fn() => $this->clusters->resolve(99),
            'No failure 99' => fn() => $this->clusterer->assign(99, $this->clock->now()),
        ] as $message => $call) {
            try {
                $call();
                self::fail("no exception: {$message}");
            } catch (StoreException $e) {
                self::assertSame($message, $e->getMessage());
            }
        }
    }

    public function testAFixedClusterThatFailsOnCodeWithTheFixRegressesOnce(): void
    {
        $id = $this->fixedCluster();
        $this->contains = true;
        $run = 'nemesis/20261205-120000';
        (new Runs($this->store))->create($run, $this->projectId, $this->codeId, '7', 1, $this->clock->now());
        $jobs = new Jobs($this->store);
        $jobs->insertMany($run, [['name' => '2p, seed 7', 'data' => [], 'seed' => 7]]);
        $failure = $this->failure('x');
        $this->store->execute('UPDATE failures SET job_id = (SELECT MAX(id) FROM jobs) WHERE id = ?', [$failure]);

        $this->clusterer->assign($failure, $this->clock->now());
        $this->assigned('x');

        self::assertSame(['/Users/p/BGA/nemesis ' . str_repeat('a', 40) . ' fee1900d'], $this->asked, 'a regressed cluster is not asked about again');
        self::assertSame([ClusterStatus::Regressed, 3], [$this->clusters->get($id)?->status, $this->clusters->get($id)?->count]);
        $events = (new Events($this->store))->recent(9);
        self::assertCount(1, $events);
        self::assertSame(
            [Clusterer::REGRESSED_EVENT, EventLevel::Warn, $run, "nemesis: cluster {$id}, fixed in fee1900d, failed again on code 0123456789 (2p, seed 7): LogicException: x"],
            [$events[0]->kind, $events[0]->level, $events[0]->runId, $events[0]->text],
        );
    }

    public function testAFailureOnOldCodeReopensNothing(): void
    {
        $id = $this->fixedCluster();
        $this->contains = false;

        $this->assigned('x');

        self::assertSame([ClusterStatus::Fixed, 2], [$this->clusters->get($id)?->status, $this->clusters->get($id)?->count]);
        self::assertSame([], (new Events($this->store))->recent(9));
    }

    public function testWhenGitCantTellTheStatusStaysAndOneEventSaysSo(): void
    {
        $id = $this->fixedCluster();

        $this->assigned('x');
        $this->assigned('x');
        self::assertCount(1, (new Events($this->store))->recent(9), 'once per code');
        $this->clusterer->assign($this->failure('x', noCode: true), $this->clock->now());

        $this->store->execute('UPDATE clusters SET fixed_in_commit = NULL');
        $this->assigned('x');

        self::assertSame(ClusterStatus::Fixed, $this->clusters->get($id)?->status);
        $events = (new Events($this->store))->recent(9);
        self::assertSame([Clusterer::UNKNOWN_EVENT], array_values(array_unique(array_map(static fn($e): string => $e->kind, $events))));
        self::assertStringContainsString('fixed in an unknown commit, got a failure on code 0123456789', $events[0]->text);
        self::assertStringContainsString('got a failure on code unknown', $events[1]->text);
    }

    public function testOtherStatusesNeverRegress(): void
    {
        $id = $this->assigned('x');
        $this->contains = true;
        foreach ([ClusterStatus::Investigating, ClusterStatus::FixPending, ClusterStatus::Wontfix, ClusterStatus::Flaky] as $status) {
            $this->clusters->setStatus($id, $status);
            $this->assigned('x');
            self::assertSame($status, $this->clusters->get($id)?->status);
        }
        self::assertSame([], $this->asked);
    }

    private function fixedCluster(): int
    {
        $id = $this->assigned('x');
        $this->store->execute("UPDATE clusters SET status = 'fixed', fixed_in_commit = 'fee1900d' WHERE id = ?", [$id]);

        return $id;
    }
}
