<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Ui;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Ui\RunDetails;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Scheduler\SchedulerTestCase;

/** `GET /api/ui/runs/<id>`'s content and its ETag, on a database seeded through the real scheduler and ingest. */
final class RunDetailsTest extends SchedulerTestCase
{
    private RunDetails $details;
    private Results $results;

    protected function setUp(): void
    {
        parent::setUp();
        $this->details = new RunDetails($this->store, $this->clock);
        $this->results = new Results($this->store);
    }

    private function getRun(string $id): Run
    {
        return $this->runs->get($id) ?? throw new \LogicException("No run {$id}");
    }

    /** @return array<string, mixed> as the page gets it: through JSON */
    private function read(string $id): array
    {
        return Json::decodeObject(Json::encode($this->details->toArray($this->getRun($id))));
    }

    /**
     * @param array<string, mixed> $change to the failure
     * @return array<string, mixed>
     */
    private function failed(int $job, array $change = []): array
    {
        return $this->wire($job, 'fail', ['failure' => array_replace(Fixtures::failure(), $change)]);
    }

    public function testARunNobodyHasPlayedYet(): void
    {
        $id = $this->makeRun('nemesis', 3, ['origin' => 'ui']);

        $page = $this->read($id);

        self::assertSame(['server', 'run', 'active', 'clients', 'players', 'tallies', 'failures', 'errors', 'durations', 'command'], array_keys($page));
        self::assertIsArray($page['run']);
        self::assertSame([$id, 'queued'], [$page['run']['id'], $page['run']['status']]);
        self::assertSame(['time' => '2026-12-05T12:00:00Z'], $page['server']);
        self::assertSame([
            [$id], [], ['keys' => ['round', 'end'], 'seeds' => '', 'groups' => []], [], ['total' => 0, 'latest' => []], null,
            'bin/farm run nemesis --seeds 1-3',
        ], [$page['active'], $page['clients'], $page['tallies'], $page['failures'], $page['errors'], $page['durations'], $page['command']]);
    }

    public function testWhoPlaysItAndWhoCould(): void
    {
        $this->agent('attic-laptop');
        $this->agent('mac');
        $this->agent('paused', ['paused' => true]);
        $id = $this->makeRun('nemesis', 3, ['clients' => ['mac']]);

        self::assertSame([
            ['client' => 'attic-laptop', 'state' => 'online', 'plays' => false, 'why_not' => null],
            ['client' => 'mac', 'state' => 'online', 'plays' => true, 'why_not' => null],
            ['client' => 'paused', 'state' => 'online', 'plays' => false, 'why_not' => 'it is paused'],
        ], $this->read($id)['players']);

        $before = $this->details->etag($this->getRun($id));
        $this->clock->advance(20);
        self::assertNotSame($before, $this->details->etag($this->getRun($id)), 'they are lagging now');

        $this->lifecycle->stop($id, $this->clock->now());
        self::assertSame([], $this->read($id)['players']);
    }

    public function testWhatEachClientDid(): void
    {
        $laptop = $this->agent('attic-laptop');
        $mac = $this->agent('mac');
        $id = $this->makeRun('nemesis', 20);
        $mine = $this->leaseIds($laptop, 10);
        $theirs = $this->leaseIds($mac, 10);
        $this->clock->advance(120);
        $at = ['finished_at' => '2026-12-05T12:01:00Z'];
        $this->send($laptop, $this->wire($mine[0], 'pass', $at + ['duration_ms' => 1000, 'rss_mb' => 150.5]), $this->failed($mine[1], []));
        $this->send($mac, $this->wire($theirs[0], 'error'));

        self::assertEquals([
            ['client' => 'attic-laptop', 'pass' => 1, 'fail' => 1, 'errors' => 0, 'games_per_min' => 1.0, 'mean_ms' => 12206, 'peak_rss_mb' => 150.5],
            ['client' => 'mac', 'pass' => 0, 'fail' => 0, 'errors' => 1, 'games_per_min' => 0.0, 'mean_ms' => null, 'peak_rss_mb' => null],
        ], $this->read($id)['clients']);

        $this->clock->advance(3600);
        self::assertIsArray($clients = $this->read($id)['clients']);
        self::assertEquals(0.0, $clients[0]['games_per_min'], 'none in the last 10 minutes');

        // Ended: 2 games between 12:00:00, when they were handed out, and 12:01:00
        $this->runs->markFinished($id, $this->clock->now());
        self::assertIsArray($clients = $this->read($id)['clients']);
        self::assertEquals([2.0, null], array_column($clients, 'games_per_min') + [1 => null]);
    }

    public function testImportedGames(): void
    {
        $id = $this->makeRun('nemesis', 0, ['origin' => 'import']);
        $job = $this->jobs->addDone($id, 'old game', [], 5, $this->clock->now());
        $this->results->add($job, Results::IMPORTED_CLIENT, ResultStatus::Pass, ['seed' => 5, 'round' => 2], $this->clock->now());
        $empty = $this->jobs->addDone($id, 'without its entry', [], 6, $this->clock->now());
        $this->results->add($empty, Results::IMPORTED_CLIENT, ResultStatus::Pass, null, $this->clock->now());

        $page = $this->read($id);

        self::assertSame([['client' => null, 'pass' => 2, 'fail' => 0, 'errors' => 0, 'games_per_min' => null, 'mean_ms' => null, 'peak_rss_mb' => null]], $page['clients']);
        self::assertSame([null, null], [$page['command'], $page['durations']]);
        self::assertSame([['label' => null, 'games' => 1, 'failed' => 0, 'counts' => [[['2', 1]], [['?', 1]]]]], $page['tallies']['groups'] ?? null);
    }

    public function testTalliesFollowTheManifestAndTheOrderOfTheExport(): void
    {
        $this->bundledProject('nemesis', ['results' => ['tally' => ['end'], 'splits' => ['Late' => 'round == 9']]]);
        // array_replace_recursive keeps the base's second key
        $this->store->execute("UPDATE projects SET manifest = json_set(manifest, '$.results.tally', json('[\"end\"]'))");
        $laptop = $this->agent('attic-laptop');
        $id = $this->makeRun('nemesis', 3);
        $jobs = $this->leaseIds($laptop, 3);
        $entry = static fn(int $seed, string $end, int $round): array => ['entry' => ['seed' => $seed, 'result' => 'pass', 'round' => $round, 'end' => $end]];
        $this->send($laptop, $this->wire($jobs[0], 'pass', $entry(1, 'a', 1)), $this->wire($jobs[1], 'pass', $entry(2, 'b', 9)), $this->wire($jobs[2], 'pass', $entry(3, 'c', 1)));
        // runs.jsonl got the third game first, then the second; the first is still to be exported
        $this->results->markExported([$jobs[2]], $this->clock->now());
        $this->results->markExported([$jobs[1]], $this->clock->now()->modify('+1 minute'));

        self::assertSame(['keys' => ['end'], 'seeds' => '1-3', 'groups' => [
            ['label' => null, 'games' => 3, 'failed' => 0, 'counts' => [[['c', 1], ['b', 1], ['a', 1]]]],
            ['label' => 'Late', 'games' => 1, 'failed' => 0, 'counts' => [[['b', 1]]]],
        ]], $this->read($id)['tallies']);
    }

    public function testFailuresAreGroupedByClusterOrElseBySignature(): void
    {
        $laptop = $this->agent('attic-laptop');
        $id = $this->makeRun('nemesis', 6);
        $jobs = $this->leaseIds($laptop, 6);
        $hits = ['message' => 'Hits left: 1', 'class' => null, 'frame' => null, 'check' => 'B2'];
        $this->send(
            $laptop,
            $this->failed($jobs[0]),
            $this->failed($jobs[1], $hits),
            $this->failed($jobs[2], ['message' => 'Hits left: 22'] + $hits),
            $this->failed($jobs[3], ['message' => 'Other']),
            $this->failed($jobs[4], ['message' => 'Another']),
            $this->failed($jobs[5], ['message' => 'A third']),
        );
        $this->store->execute('UPDATE failures SET cluster_id = NULL'); // stored before G1
        $this->store->execute("INSERT INTO clusters (id, project_id, title, status) SELECT 77, project_id, 'Nobody to pick', 'new' FROM runs");
        $this->store->execute('UPDATE failures SET cluster_id = 77 WHERE job_id IN (?, ?, ?)', [$jobs[3], $jobs[4], $jobs[5]]);

        $groups = $this->read($id)['failures'];

        self::assertIsArray($groups);
        self::assertSame([
            ['Nobody to pick', 3, ['id' => 77, 'status' => 'new']],
            ['Hits left: 1, check B2', 2, null],
            ['LogicException: Nothing to pick from, at modules/php/Actions/RevealPlayerObjectives.php:88', 1, null],
        ], array_map(static fn(array $g): array => [$g['title'], $g['count'], $g['cluster']], $groups));
        self::assertSame('cluster-77', $groups[0]['key']);
        self::assertStringStartsWith('signature-', $groups[1]['key']);
        // A game's message only where it says something the first one's doesn't
        self::assertSame([null, 'Another', 'A third'], array_column($groups[0]['games'], 'message'));
        self::assertSame([
            ['id' => 2, 'name' => '2p, seed 2', 'message' => null, 'client' => 'attic-laptop'],
            ['id' => 3, 'name' => '2p, seed 3', 'message' => 'Hits left: 22', 'client' => 'attic-laptop'],
        ], $groups[1]['games']);
    }

    public function testLongListsAreCutButCounted(): void
    {
        $laptop = $this->agent('attic-laptop');
        $games = RunDetails::FAILURES_PER_GROUP + 1;
        $id = $this->makeRun('nemesis', $games);
        $jobs = $this->leaseIds($laptop, $games);
        $this->send($laptop, ...array_map($this->failed(...), $jobs));
        for ($i = 0; $i <= RunDetails::ERRORS; $i++) {
            $this->results->addError($jobs[0], $laptop->id, $i, ErrorKind::Timeout, null, $this->clock->now());
        }

        $page = $this->read($id);

        self::assertIsArray($page['failures']);
        self::assertSame([$games, RunDetails::FAILURES_PER_GROUP], [$page['failures'][0]['count'], count($page['failures'][0]['games'])]);
        self::assertIsArray($page['errors']);
        self::assertSame([RunDetails::ERRORS + 1, RunDetails::ERRORS], [$page['errors']['total'], count($page['errors']['latest'])]);
    }

    public function testJobErrorsNewestFirst(): void
    {
        $laptop = $this->agent('attic-laptop');
        $id = $this->makeRun('nemesis', 2);
        $jobs = $this->leaseIds($laptop, 2);
        $this->results->addError($jobs[0], $laptop->id, 1, ErrorKind::Crash, 'Segfault', $this->clock->now());
        $this->results->addError($jobs[1], $laptop->id, null, ErrorKind::Memory, null, $this->clock->now());

        self::assertSame(['total' => 2, 'latest' => [
            ['id' => 2, 'name' => '2p, seed 2', 'client' => 'attic-laptop', 'attempt' => null, 'kind' => 'memory', 'at' => '2026-12-05T12:00:00Z', 'text' => null],
            ['id' => 1, 'name' => '2p, seed 1', 'client' => 'attic-laptop', 'attempt' => 1, 'kind' => 'crash', 'at' => '2026-12-05T12:00:00Z', 'text' => 'Segfault'],
        ]], $this->read($id)['errors']);
    }

    public function testTheCommandHasEverySettingAndIsSafeToPaste(): void
    {
        $id = $this->makeRun('nemesis', 2, [
            'env' => ['BOT_BRANCH' => '0.5', 'X' => ''], 'onlyFilter' => '^5p (coop|solo)', 'clients' => ['attic-laptop', 'mac'],
            'priority' => -5, 'weight' => 2.5, 'offlineHours' => 8.0, 'note' => "Pavel's \$HOME; night",
        ]);
        $command = $this->read($id)['command'];

        self::assertSame(
            "bin/farm run nemesis --seeds 1-2 --env BOT_BRANCH=0.5 --env X= --only '^5p (coop|solo)' --clients attic-laptop,mac"
            . " --priority -5 --weight 2.5 --offline-hours 8 --note 'Pavel'\\''s \$HOME; night'",
            $command,
        );
        exec('printf "%s\n" ' . $command, $words);
        self::assertSame(["Pavel's \$HOME; night", '--note'], [array_pop($words), array_pop($words)], 'a shell reads it back');
    }

    public function testAReplayHasNoCommand(): void
    {
        self::assertNull($this->read($this->makeRun('nemesis', 1, ['origin' => 'replay:3']))['command']);
    }

    public function testTheEtagChangesWithThisRunOnly(): void
    {
        $laptop = $this->agent('attic-laptop');
        $id = $this->makeRun('nemesis', 5);
        $etag = fn(): string => $this->details->etag($this->getRun($id));
        $last = $etag();
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $last);
        $this->bundledProject('robinson');
        self::assertSame($last, $etag(), 'nothing of this run');

        $jobs = [];
        $changes = [
            'a client that could join' => fn() => $this->agent('mac'),
            'a lease' => function () use ($laptop, &$jobs): void {
                $jobs = $this->leaseIds($laptop, 5);
            },
            'a result' => function () use ($laptop, &$jobs): void {
                $this->send($laptop, $this->failed($jobs[0]));
            },
            'an error' => function () use ($laptop, &$jobs): void {
                $this->results->addError($jobs[1], $laptop->id, 1, ErrorKind::Memory, null, $this->clock->now());
            },
            'a cluster' => function (): void {
                $this->store->execute("INSERT INTO clusters (id, project_id, title) VALUES (77, 1, 'c')");
                $this->store->execute('UPDATE failures SET cluster_id = 77');
            },
            'another run to stop on a restart' => fn() => $this->makeRun('nemesis', 1),
            'new splits' => fn() => $this->store->execute("UPDATE projects SET manifest = json_set(manifest, '$.results.splits', json('{\"A\":\"round == 1\"}'))"),
            'another minute' => fn() => $this->clock->advance(60),
            'its end' => fn() => $this->runs->markFinished($id, $this->clock->now()),
        ];
        foreach ($changes as $what => $change) {
            $change();
            self::assertNotSame($last, $etag(), $what);
            $last = $etag();
        }
        $this->clock->advance(3600);
        self::assertSame($last, $etag(), 'time changes nothing in a run that ended');
    }
}
