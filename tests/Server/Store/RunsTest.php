<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;

final class RunsTest extends StoreTestCase
{
    public function testCreateWithDefaults(): void
    {
        $id = $this->newRun();
        $run = (new Runs($this->store))->get($id);
        self::assertNotNull($run);
        self::assertSame('nemesis/20261205-120000', $run->id);
        self::assertSame(RunStatus::Queued, $run->status);
        self::assertSame([0, 1.0, '1-10', [], null, null, null, null, 10, null, null, null], [
            $run->priority, $run->weight, $run->seeds, $run->env, $run->onlyFilter, $run->clients, $run->offlineHours,
            $run->origin, $run->total, $run->startedAt, $run->finishedAt, $run->note,
        ]);
        self::assertSame('{}', $this->store->value('SELECT env FROM runs'));
    }

    public function testCreateWithEverything(): void
    {
        $projectId = $this->project();
        $runs = new Runs($this->store);
        $runs->create(
            'nemesis/20261205-130000', $projectId, $this->code($projectId), '1-3,7', 4, $this->clock->now(),
            status: RunStatus::Running, priority: 5, weight: 2.5, env: ['BOT_BRANCH' => '1'], onlyFilter: '5p',
            clients: ['attic-laptop'], offlineHours: 8.0, origin: 'replay:12', note: 'night',
        );
        $run = $runs->get('nemesis/20261205-130000');
        self::assertNotNull($run);
        self::assertSame(
            [$projectId, RunStatus::Running, 5, 2.5, ['BOT_BRANCH' => '1'], '5p', ['attic-laptop'], 8.0, 'replay:12', 'night'],
            [$run->projectId, $run->status, $run->priority, $run->weight, $run->env, $run->onlyFilter, $run->clients, $run->offlineHours, $run->origin, $run->note],
        );
        self::assertSame(1, $run->codeId);
    }

    public function testStatusTimesAndNote(): void
    {
        $id = $this->newRun();
        $runs = new Runs($this->store);
        $runs->setStatus($id, RunStatus::Running);
        $runs->markStarted($id, $this->clock->now());
        $this->clock->advance(30);
        $runs->markStarted($id, $this->clock->now()); // the first start stays
        $runs->markFinished($id, $this->clock->now());
        $runs->setNote($id, 'checked');

        $run = $runs->get($id);
        self::assertNotNull($run);
        self::assertSame(RunStatus::Running, $run->status);
        self::assertSame('2026-12-05T12:00:00Z', $run->startedAt === null ? null : Time::format($run->startedAt));
        self::assertSame('2026-12-05T12:00:30Z', $run->finishedAt === null ? null : Time::format($run->finishedAt));
        self::assertSame('checked', $run->note);

        $runs->markFinished($id, null);
        self::assertNull($runs->get($id)?->finishedAt);
        self::assertNull($runs->get('nope/20261205-120000'));
    }

    public function testAllNewestFirstAndByStatus(): void
    {
        $a = $this->newRun('nemesis', '20261205-120000');
        $this->clock->advance(60);
        $b = $this->newRun('robinson', '20261205-120100');
        $runs = new Runs($this->store);
        $runs->setStatus($b, RunStatus::Running);

        self::assertSame([$b, $a], array_map(fn($r) => $r->id, $runs->all()));
        self::assertSame([$b], array_map(fn($r) => $r->id, $runs->all([RunStatus::Running])));
        self::assertSame([$b, $a], array_map(fn($r) => $r->id, $runs->all([RunStatus::Running, RunStatus::Queued])));
        self::assertSame([], $runs->all([RunStatus::Done]));
    }

    public function testRecentCodeIdsAreTheNewestRunsCodesOfOneProject(): void
    {
        $runs = new Runs($this->store);
        $projectId = $this->project();
        $other = $this->project('robinson');
        $codes = [$this->code($projectId, 'aaaaaaaaaa'), $this->code($projectId, 'bbbbbbbbbb'), $this->code($projectId, 'cccccccccc')];
        $otherCode = $this->code($other, 'dddddddddd');
        // Oldest first; the third run reuses the first code, the fourth is another project's
        foreach ([[0, 'a'], [1, 'b'], [0, 'c'], [2, 'd']] as [$code, $suffix]) {
            $this->clock->advance(60);
            $runs->create("nemesis/20261205-12000{$suffix}", $projectId, $codes[$code], '1', 1, $this->clock->now());
        }
        $this->clock->advance(60);
        $runs->create('robinson/20261205-120000', $other, $otherCode, '1', 1, $this->clock->now());

        self::assertSame([$codes[2], $codes[0], $codes[1]], $runs->recentCodeIds($projectId, 10));
        self::assertSame([$codes[2], $codes[0]], $runs->recentCodeIds($projectId, 2));
        self::assertSame([$otherCode], $runs->recentCodeIds($other, 10));
        self::assertSame([], $runs->recentCodeIds(999, 10));
    }

    public function testActiveIdsAreTheProjectsUnfinishedRuns(): void
    {
        $runs = new Runs($this->store);
        $projectId = $this->project();
        $other = $this->project('robinson');
        $code = $this->code($projectId);
        foreach (['queued' => RunStatus::Queued, 'running' => RunStatus::Running, 'paused' => RunStatus::Paused, 'stopping' => RunStatus::Stopping,
                  'done' => RunStatus::Done, 'stopped' => RunStatus::Stopped] as $name => $status) {
            $this->clock->advance(60);
            $runs->create("nemesis/{$name}", $projectId, $code, '1', 1, $this->clock->now(), $status);
        }
        $runs->create('robinson/queued', $other, $this->code($other), '1', 1, $this->clock->now());

        self::assertSame(['nemesis/queued', 'nemesis/running', 'nemesis/paused'], $runs->activeIds($projectId));
        self::assertSame(['robinson/queued'], $runs->activeIds($other));
        self::assertSame([], $runs->activeIds(999));
    }
}
