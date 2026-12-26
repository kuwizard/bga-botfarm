<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Ui;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Releases\TargetVersion;
use Botfarm\Server\Scheduler\Away;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Ui\State;
use Botfarm\Server\Ui\Sync;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Scheduler\SchedulerTestCase;

/** `GET /api/ui/state`'s content and its ETag, on a database seeded through the real scheduler and ingest. */
final class StateTest extends SchedulerTestCase
{
    private State $state;
    private \DateTimeZone $utc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->state = new State($this->store, $this->clock);
        $this->utc = new \DateTimeZone('UTC');
        (new Meta($this->store))->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
    }

    /** @param array<string, mixed> $change */
    private function beat(Client $client, array $change = []): void
    {
        (new Heartbeats($this->store, $this->clock))->receive(
            $this->getClient($client->id),
            HeartbeatRequest::fromArray(array_replace(Fixtures::heartbeat(), ['events' => [], 'held' => []], $change)),
        );
    }

    /** @return array<string, mixed> as the page gets it: through JSON */
    private function read(string $zone = 'UTC'): array
    {
        return Json::decodeObject(Json::encode($this->state->toArray(new \DateTimeZone($zone))));
    }

    /** @return array<string, mixed> */
    private function item(string $list, int $index = 0): array
    {
        $items = $this->read()[$list];
        self::assertIsArray($items);
        self::assertIsArray($items[$index] ?? null);

        /** @var array<string, mixed> */
        return $items[$index];
    }

    /** @return array<string, mixed> */
    private function totals(string $zone = 'UTC'): array
    {
        $totals = $this->read($zone)['totals'];
        self::assertIsArray($totals);

        /** @var array<string, mixed> */
        return $totals;
    }

    public function testAnEmptyFarm(): void
    {
        self::assertSame([
            'server' => ['time' => '2026-12-05T12:00:00Z', 'started_at' => '2026-12-05T11:00:00Z', 'last_tick' => null],
            'agent_target' => null,
            'agent_target_label' => null,
            'totals' => ['games_today' => 0, 'active_runs' => 0, 'clients_online' => 0, 'clients' => 0],
            'projects' => [], 'clients' => [], 'runs' => [], 'new_clusters' => [], 'away' => null, 'last_sync' => null,
        ], array_replace($this->read(), ['totals' => array_map(intval(...), $this->totals())]));
    }

    public function testARunInProgress(): void
    {
        $laptop = $this->agent('attic-laptop');
        $mac = $this->agent('mac');
        $id = $this->makeRun('nemesis', 20, ['env' => ['BOT_BRANCH' => '1'], 'note' => 'night', 'clients' => ['attic-laptop', 'mac'], 'origin' => 'ui']);
        $mine = $this->leaseIds($laptop, 10);
        $theirs = $this->leaseIds($mac, 5);
        $this->clock->advance(120);
        $this->send($laptop, $this->wire($mine[0]), $this->wire($mine[1]), $this->wire($mine[2], 'fail'));
        $this->send($mac, $this->wire($theirs[0]));

        $run = $this->item('runs');

        self::assertEquals([
            'id' => $id, 'project' => 'nemesis', 'code' => '0123456789', 'status' => 'running', 'priority' => 0, 'weight' => 1.0,
            'seeds' => '1-20', 'env' => ['BOT_BRANCH' => '1'], 'only' => null, 'clients' => ['attic-laptop', 'mac'], 'offline_hours' => null,
            'origin' => 'ui', 'note' => 'night', 'created_at' => '2026-12-05T12:00:00Z', 'started_at' => '2026-12-05T12:00:00Z', 'finished_at' => null,
            'total' => 20,
            'counts' => ['pass' => 3, 'fail' => 1, 'error' => 0, 'leased' => 11, 'pending' => 5, 'cancelled' => 0],
            'by_client' => [['client' => 'attic-laptop', 'pass' => 2, 'fail' => 1], ['client' => 'mac', 'pass' => 1, 'fail' => 0]],
            'eta' => '2026-12-05T12:10:00Z', // 16 left at 2 a minute
            'clusters' => [['id' => 1, 'title' => 'LogicException: nothing to pick from @ modules/php/Actions/RevealPlayerObjectives.php', 'status' => 'new', 'count' => 1]],
        ], $run);
        self::assertEquals(['games_today' => 4, 'active_runs' => 1, 'clients_online' => 0, 'clients' => 2], $this->totals());
    }

    public function testTheRateCountsTheLastTenMinutesOnly(): void
    {
        $laptop = $this->agent('attic-laptop');
        $this->makeRun('nemesis', 20);
        $jobs = $this->leaseIds($laptop, 10);
        $this->send($laptop, $this->wire($jobs[0]), $this->wire($jobs[1]));
        $this->clock->advance(1200);
        $this->send($laptop, $this->wire($jobs[2]));


        $this->clock->advance(700);
        self::assertNull($this->item('runs')['eta']);
    }

    public function testActiveRunsComeFirstThenTheLastFinishedOnes(): void
    {
        $finished = [];
        for ($i = 0; $i <= State::FINISHED_RUNS; $i++) {
            $finished[] = $id = $this->makeRun('nemesis', 1);
            $this->clock->advance(1);
            $this->lifecycle->stop($id, $this->clock->now());
        }
        $queued = $this->makeRun('nemesis', 0);
        $runs = $this->read()['runs'];
        self::assertIsArray($runs);

        // The oldest finished one is left out
        self::assertSame([$queued, ...array_reverse(array_slice($finished, 1))], array_column($runs, 'id'));
        self::assertSame('stopped', $runs[1]['status']);
        self::assertSame(1, $runs[1]['counts']['cancelled']);
        self::assertSame(1, $this->totals()['active_runs']);
    }

    public function testImportedGamesAreNobodysAndNotTodays(): void
    {
        $id = $this->makeRun('nemesis', 0);
        $job = $this->jobs->addDone($id, 'old game', [], 5, $this->clock->now());
        (new Results($this->store))->add($job, Results::IMPORTED_CLIENT, \Botfarm\Common\Protocol\ResultStatus::Pass, ['seed' => 5], $this->clock->now());

        self::assertSame([['client' => null, 'pass' => 1, 'fail' => 0]], $this->item('runs')['by_client']);
        self::assertSame(0, $this->totals()['games_today']);
    }

    public function testTodayStartsAtTheViewersMidnight(): void
    {
        $laptop = $this->agent('attic-laptop');
        $this->makeRun('nemesis', 3);
        $jobs = $this->leaseIds($laptop, 3);
        $this->send($laptop, $this->wire($jobs[0])); // 12:00 UTC on the 5th
        $this->clock->advance(11 * 3600);            // 23:00 UTC: already the 6th in Moscow
        $this->send($laptop, $this->wire($jobs[1]));

        self::assertSame(2, $this->totals()['games_today']);
        self::assertSame(1, $this->totals('Europe/Moscow')['games_today']);
    }

    public function testAnOnlineClient(): void
    {
        $laptop = $this->agent('attic-laptop', ['paused' => true, 'batch_size_override' => 5]);
        $this->makeRun('nemesis', 5);
        (new Clients($this->store))->setSettings($laptop->id, ['paused' => false] + $laptop->settings);
        $this->leaseIds($this->getClient($laptop->id), 3);
        (new Clients($this->store))->setSettings($laptop->id, $laptop->settings);
        $this->beat($laptop, ['state' => 'draining', 'spooled' => 2, 'events' => [
            ['time' => '2026-12-05T11:59:00Z', 'level' => 'warn', 'kind' => 'disk_low', 'text' => 'Only 900 MB free'],
            ['time' => '2026-12-05T11:59:10Z', 'level' => 'warn', 'kind' => 'heartbeat_failed', 'text' => 'Heartbeat failed: unreachable'],
            ['time' => '2026-12-05T11:59:30Z', 'level' => 'info', 'kind' => 'recovered', 'text' => 'Fine again'],
        ]]);

        $client = $this->item('clients');

        self::assertSame(
            ['id', 'name', 'location', 'state', 'off_until', 'restarting', 'paused', 'draining', 'updating', 'memory_paused', 'last_seen', 'agent_version', 'agent_label', 'on_target',
                'settings', 'metrics', 'relative_speed', 'held', 'running', 'spooled', 'sparkline', 'last_event', 'last_warning'],
            array_keys($client),
        );
        self::assertSame(['attic-laptop', 'online', true, true, false, false, false], array_map(
            static fn(string $k): mixed => $client[$k],
            ['name', 'state', 'paused', 'draining', 'updating', 'restarting', 'memory_paused'],
        ));
        self::assertEquals([null, 3, 1, 2, true, '2026-12-05T12:00:00Z'], [
            $client['relative_speed'], $client['held'], $client['running'], $client['spooled'], $client['on_target'], $client['last_seen'],
        ]);
        self::assertEquals([
            'max_workers' => null, 'projects' => ['*'], 'paused' => true, 'mem_floor_pct' => 12, 'offline_buffer_min' => 10,
            'batch_size_override' => 5, 'auto_update' => true, 'power_off' => null, 'off_after_min' => null, 'starts' => null, 'starts_zone' => 'UTC',
        ], $client['settings']);
        $metrics = Fixtures::heartbeat()['metrics'];
        self::assertIsArray($metrics);
        self::assertEquals($metrics, $client['metrics']);
        self::assertEquals([[
            'minute' => '2026-12-05T12:00:00Z', 'mem_avail_mb' => $metrics['mem_avail_mb'], 'swap_used_mb' => $metrics['swap_used_mb'],
            'workers' => $metrics['workers'], 'games' => 0,
        ]], $client['sparkline']);
        self::assertSame(['at' => '2026-12-05T11:59:30Z', 'level' => 'info', 'kind' => 'recovered', 'text' => 'Fine again'], $client['last_event']);
        self::assertIsArray($client['last_warning']);
        // Not the later heartbeat_failed: the agent got over that by itself
        self::assertSame('disk_low', $client['last_warning']['kind']);
    }

    public function testAClientsSpeedIsAgainstTheOthersAtTheGamesItHolds(): void
    {
        $laptop = $this->agent('attic-laptop', ['max_workers' => 2]);
        $mac = $this->agent('mac', ['max_workers' => 2]);
        $this->agent('new', ['max_workers' => 2]); // no game of it yet: not in the average
        $this->makeRun('nemesis', 5);
        $this->leaseIds($laptop, 3);
        $this->beat($laptop);
        $this->timed($laptop, 'nemesis', 30);
        self::assertNull($this->item('clients')['relative_speed'], 'nobody to compare with');

        $this->timed($mac, 'nemesis', 90);

        self::assertSame(1.5, $this->item('clients')['relative_speed']);
    }

    public function testAClientThatIsGonePlaysNothingAndItsSparklineCoversAnHour(): void
    {
        $laptop = $this->agent('attic-laptop');
        $this->beat($laptop);
        $this->clock->advance(3600 + 60);

        $client = $this->item('clients');

        self::assertEquals(['offline', null, 0, []], [$client['state'], $client['relative_speed'], $client['running'], $client['sparkline']]);
        self::assertIsArray($client['metrics'], 'the last known ones');
    }

    public function testAClientNeverHeardFromAndARetiredOne(): void
    {
        $this->agent('abroad');
        $gone = $this->agent('gone');
        (new Clients($this->store))->retire($gone->id, $this->clock->now());

        self::assertSame(1, $this->totals()['clients']);
        $client = $this->item('clients');
        self::assertSame(['abroad', null, null, null, null, 0], [
            $client['name'], $client['last_seen'], $client['metrics'], $client['last_event'], $client['last_warning'], $client['running'],
        ]);
    }

    public function testTheTargetVersion(): void
    {
        $this->agent('attic-laptop');
        $releases = new Releases($this->store);
        $releases->add('aaaaaaaaaa', Fixtures::SHA, 10, $this->clock->now());
        (new TargetVersion($this->store, $this->clock))->set($releases->get('aaaaaaaaaa'));

        self::assertSame('aaaaaaaaaa', $this->read()['agent_target']);
        self::assertSame('v1 (aaaaaaaaaa)', $this->read()['agent_target_label']);
        self::assertSame($this->item('clients')['agent_version'], $this->item('clients')['agent_label'], 'never published: no number');
        self::assertFalse($this->item('clients')['on_target']);
    }

    public function testClustersOfARunAndNewOnes(): void
    {
        $laptop = $this->agent('attic-laptop');
        $id = $this->makeRun('nemesis', 6);
        $jobs = $this->leaseIds($laptop, 6);
        $this->send($laptop, ...array_map(fn(int $job): array => $this->wire($job, 'fail'), $jobs));
        $this->store->execute('UPDATE failures SET cluster_id = NULL');
        $this->store->execute('DELETE FROM signatures');
        $this->store->execute('DELETE FROM clusters');
        // Clusters of 1, 2, 1 and 1 failures; the last job's failure stays without one
        foreach ([[1, 0], [2, 1], [2, 2], [3, 3], [4, 4]] as [$cluster, $index]) {
            $this->store->execute(
                "INSERT OR IGNORE INTO clusters (id, project_id, title, count) SELECT ?, project_id, ?, 7 FROM runs WHERE id = ?",
                [$cluster, "cluster {$cluster}", $id],
            );
            $this->store->execute('UPDATE failures SET cluster_id = ? WHERE job_id = ?', [$cluster, $jobs[$index]]);
        }

        self::assertSame([
            ['id' => 2, 'title' => 'cluster 2', 'status' => 'new', 'count' => 2],
            ['id' => 1, 'title' => 'cluster 1', 'status' => 'new', 'count' => 1],
            ['id' => 3, 'title' => 'cluster 3', 'status' => 'new', 'count' => 1],
        ], $this->item('runs')['clusters']);
        self::assertSame(
            ['id' => 2, 'project' => 'nemesis', 'title' => 'cluster 2', 'status' => 'new', 'count' => 7, 'new' => 2, 'last_seen' => '2026-12-05T12:00:00Z'],
            $this->item('new_clusters'),
        );
        $this->clock->advance(86401);
        self::assertSame([], $this->read()['new_clusters']);
        self::assertSame([], (new Clusters($this->store))->ofRuns([]));
        self::assertSame([], (new Results($this->store))->tallies([]));
    }

    public function testProjectsForTheNewRunForm(): void
    {
        $this->bundledProject('nemesis', ['bot' => ['env_allowed' => ['BOT_BRANCH']]]);
        $this->bundledProject('robinson');

        self::assertSame([
            ['name' => 'nemesis', 'title' => 'Nemesis', 'env_allowed' => ['BOT_BRANCH']],
            ['name' => 'robinson', 'title' => 'Robinson', 'env_allowed' => []],
        ], $this->read()['projects']);
    }

    public function testTheEtagIsStableUntilSomethingShownChanges(): void
    {
        $laptop = $this->agent('attic-laptop');
        $run = $this->makeRun('nemesis', 5);
        $this->beat($laptop);
        $etag = fn(): string => $this->state->etag($this->utc);
        $last = $etag();
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $last);
        $this->clock->advance(5);
        self::assertSame($last, $etag(), 'nothing happened');
        self::assertNotSame($last, $this->state->etag(new \DateTimeZone('Europe/Moscow')));

        $meta = new Meta($this->store);
        $changes = [
            'a heartbeat' => fn() => $this->beat($laptop),
            'a lease' => fn() => $this->leaseIds($laptop, 2),
            'a result' => fn() => $this->send($laptop, $this->wire($this->jobs->idsInState($run, \Botfarm\Server\Store\JobState::Leased)[0])),
            'a pause' => fn() => $this->lifecycle->pause($run),
            'an event' => fn() => (new Events($this->store))->add(null, null, EventLevel::Info, 'x', 'x', $this->clock->now()),
            'a new run' => fn() => $this->makeRun('nemesis', 1),
            'a new project' => fn() => $this->bundledProject('robinson'),
            'a changed project' => fn() => $this->store->execute("UPDATE projects SET title = 'R' WHERE name = 'robinson'"),
            'a new client' => fn() => $this->agent('mac'),
            'a new cluster' => fn() => $this->store->execute("INSERT INTO clusters (project_id, title) VALUES (1, 'c')"),
            'a triaged cluster' => fn() => $this->store->execute("UPDATE clusters SET status = 'fixed'"),
            'going offline' => fn() => (new Away($this->store, $this->clock))->start(),
            'a sync' => fn() => $meta->set(Sync::LAST_KEY, '{}'),
            'a target' => fn() => $meta->set(Heartbeats::TARGET_KEY, 'aaaaaaaaaa'),
            'a server start' => fn() => $meta->set(Ticker::STARTED_KEY, Time::format($this->clock->now())),
            'a client gone quiet' => fn() => $this->clock->advance(20),
            'another minute' => fn() => $this->clock->advance(60),
        ];
        foreach ($changes as $what => $change) {
            $change();
            self::assertNotSame($last, $etag(), $what);
            $last = $etag();
            self::assertSame($last, $etag(), "stable after {$what}");
        }
    }

    public function testExtendingALeaseAloneIsNotAChange(): void
    {
        $laptop = $this->agent('attic-laptop');
        $this->makeRun('nemesis', 2);
        $ids = $this->leaseIds($laptop, 2);
        $etag = $this->state->etag($this->utc);

        $this->jobs->extendLeases($laptop->id, $ids, $this->clock->now()->modify('+9 minutes'));

        self::assertSame($etag, $this->state->etag($this->utc));
    }
}
