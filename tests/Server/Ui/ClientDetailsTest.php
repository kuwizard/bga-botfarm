<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Ui;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Server\Clients\ClientService;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Ui\ClientDetails;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Scheduler\SchedulerTestCase;

/** `GET /api/ui/clients/<id>` and its `/metrics`: their content and their ETags. */
final class ClientDetailsTest extends SchedulerTestCase
{
    private ClientDetails $details;
    private ClientService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->details = new ClientDetails($this->store, $this->clock);
        $this->service = new ClientService($this->store, $this->clock);
        (new Meta($this->store))->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
    }

    /** @param array<string, mixed> $change */
    private function beat(Client $client, array $change = []): void
    {
        (new Heartbeats($this->store, $this->clock))->receive(
            $this->getClient($client->id),
            HeartbeatRequest::fromArray(array_replace(Fixtures::heartbeat(), ['events' => [], 'held' => [], 'running' => []], $change)),
        );
    }

    /** @return array<string, mixed> as the page gets it: through JSON */
    private function read(Client $client, EventLevel $level = EventLevel::Info): array
    {
        return Json::decodeObject(Json::encode($this->details->toArray($this->getClient($client->id), $level)));
    }

    public function testTheTargetHasItsNumber(): void
    {
        $laptop = $this->agent('attic-laptop');
        $releases = new \Botfarm\Server\Store\Releases($this->store);
        $releases->add('bbbbbbbbbb', str_repeat('b', 64), 10, $this->clock->now());
        $releases->add('aaaaaaaaaa', str_repeat('a', 64), 10, $this->clock->now());
        (new \Botfarm\Server\Releases\TargetVersion($this->store, $this->clock))->set($releases->get('aaaaaaaaaa'));

        self::assertSame('v2 (aaaaaaaaaa)', $this->read($laptop)['agent_target_label']);
    }

    public function testAClientThatNeverCalled(): void
    {
        $laptop = $this->agent('attic-laptop');

        $page = $this->read($laptop);

        self::assertSame(['server', 'client', 'agent_target', 'agent_target_label', 'auto', 'projects', 'info', 'running', 'events', 'commands', 'auto_off'], array_keys($page));
        self::assertIsArray($page['client']);
        self::assertSame(['attic-laptop', null], [$page['client']['name'], $page['client']['metrics']]);
        self::assertIsArray($page['info']);
        self::assertSame(['2026-12-05T12:00:00Z', 'DESKTOP-1'], [$page['info']['enrolled_at'], $page['info']['hostname']]);
        self::assertSame([null, [], [], [], []], [$page['agent_target'], $page['projects'], $page['running'], $page['events'], $page['commands']]);
        self::assertSame(['workers' => 19, 'worker_budget_mb' => 300], $page['auto'], 'from what enroll said: 7900 MB, 16 threads');
    }

    public function testTheAutomaticWorkersFollowTheMemoryAndTheAllowedProjects(): void
    {
        $this->bundledProject('nemesis', ['bot' => ['worker_budget_mb' => 600]]);
        $this->bundledProject('robinson', ['bot' => ['worker_budget_mb' => 200]]);
        $laptop = $this->agent('attic-laptop');
        self::assertSame(['workers' => 9, 'worker_budget_mb' => 600], $this->read($laptop)['auto']);
        self::assertSame([['name' => 'nemesis', 'title' => 'Nemesis'], ['name' => 'robinson', 'title' => 'Robinson']], $this->read($laptop)['projects']);

        $this->service->change($laptop->id, ['projects' => ['robinson']]);
        self::assertSame(['workers' => 29, 'worker_budget_mb' => 200], $this->read($laptop)['auto']);

        // WSL was given less; then a reading that failed
        $this->beat($laptop, ['metrics' => array_replace(Fixtures::metrics(), ['mem_total_mb' => 4048])]);
        self::assertSame(['workers' => 10, 'worker_budget_mb' => 200], $this->read($laptop)['auto']);
        $this->beat($laptop, ['metrics' => array_replace(Fixtures::metrics(), ['mem_total_mb' => 0])]);
        self::assertSame(['workers' => 29, 'worker_budget_mb' => 200], $this->read($laptop)['auto']);

        $unknown = $this->agent('old', [], ['threads' => null, 'mem_total_mb' => null]);
        self::assertSame(['workers' => 0, 'worker_budget_mb' => 600], $this->read($unknown)['auto']);
    }

    public function testRunningGamesHaveTheirNamesAndTheOldestIsFirst(): void
    {
        $laptop = $this->agent('attic-laptop');
        $id = $this->makeRun('nemesis', 2);
        $jobs = $this->leaseIds($laptop, 2);
        $running = static fn(int $job, int $pid, string $at): array => ['job' => $job, 'pid' => $pid, 'rss_mb' => 143.5, 'started_at' => $at];
        $this->beat($laptop, ['running' => [
            $running($jobs[1], 12, '2026-12-05T11:59:50Z'), $running(9999, 13, '2026-12-05T11:59:55Z'), $running($jobs[0], 11, '2026-12-05T11:59:00Z'),
        ]]);

        self::assertSame([
            ['job' => $jobs[0], 'run' => $id, 'name' => '2p, seed 1', 'pid' => 11, 'rss_mb' => 143.5, 'started_at' => '2026-12-05T11:59:00Z'],
            ['job' => $jobs[1], 'run' => $id, 'name' => '2p, seed 2', 'pid' => 12, 'rss_mb' => 143.5, 'started_at' => '2026-12-05T11:59:50Z'],
            ['job' => 9999, 'run' => null, 'name' => null, 'pid' => 13, 'rss_mb' => 143.5, 'started_at' => '2026-12-05T11:59:55Z'],
        ], $this->read($laptop)['running']);

        $this->clock->advance(61);
        self::assertSame([], $this->read($laptop)['running'], 'lost: what it plays now is not known');
    }

    public function testEventsFromALevelUp(): void
    {
        $laptop = $this->agent('attic-laptop');
        $mac = $this->agent('mac');
        $events = new Events($this->store);
        foreach (EventLevel::cases() as $level) {
            $events->add($laptop->id, null, $level, "a_{$level->value}", 'text', $this->clock->now());
        }
        $events->add($mac->id, null, EventLevel::Error, 'not_mine', 'text', $this->clock->now());
        $kinds = fn(EventLevel $level): array => array_column((array) $this->read($laptop, $level)['events'], 'kind');

        self::assertSame(['a_error', 'a_warn', 'a_info'], $kinds(EventLevel::Info));
        self::assertSame(['a_error', 'a_warn'], $kinds(EventLevel::Warn));
        self::assertSame(['a_error'], $kinds(EventLevel::Error));
        self::assertSame(
            [['id' => 3, 'at' => '2026-12-05T12:00:00Z', 'level' => 'error', 'kind' => 'a_error', 'text' => 'text']],
            $this->read($laptop, EventLevel::Error)['events'],
        );
    }

    public function testCommandsAndWhatBecameOfThem(): void
    {
        $laptop = $this->agent('attic-laptop');
        $drain = $this->service->command($laptop->id, CommandKind::Drain);
        $commands = new Commands($this->store);
        $commands->markSent([$drain], $this->clock->now());
        $commands->ack($laptop->id, $drain, 'failed: no', $this->clock->now());
        $this->clock->advance(5);
        $this->service->command($laptop->id, CommandKind::Undrain);

        self::assertSame([
            ['id' => 2, 'kind' => 'undrain', 'created_at' => '2026-12-05T12:00:05Z', 'sent_at' => null, 'acked_at' => null, 'outcome' => null],
            ['id' => 1, 'kind' => 'drain', 'created_at' => '2026-12-05T12:00:00Z', 'sent_at' => '2026-12-05T12:00:00Z', 'acked_at' => '2026-12-05T12:00:00Z', 'outcome' => 'failed: no'],
        ], $this->read($laptop)['commands']);
    }

    public function testTheEtagChangesWithWhatThePageShows(): void
    {
        $laptop = $this->agent('attic-laptop');
        $mac = $this->agent('mac');
        $etag = fn(EventLevel $level = EventLevel::Info): string => $this->details->etag($this->getClient($laptop->id), $level);
        $last = $etag();
        self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $last);
        self::assertNotSame($last, $etag(EventLevel::Warn));
        $this->beat($mac);
        self::assertSame($last, $etag(), 'nothing of this client');

        $changes = [
            'a heartbeat' => fn() => $this->beat($laptop),
            'settings' => fn() => $this->service->change($laptop->id, ['paused' => true]),
            'an event' => fn() => (new Events($this->store))->add($laptop->id, null, EventLevel::Info, 'x', 'x', $this->clock->now()),
            'a command' => fn() => $this->service->command($laptop->id, CommandKind::Drain),
            'its answer' => fn() => (new Commands($this->store))->ack($laptop->id, 1, 'done', $this->clock->now()),
            'a project' => fn() => $this->bundledProject('robinson'),
            'the target' => fn() => (new Meta($this->store))->set(Heartbeats::TARGET_KEY, 'aaaaaaaaaa'),
            'its silence' => fn() => $this->clock->advance(20),
        ];
        foreach ($changes as $what => $change) {
            $change();
            self::assertNotSame($last, $etag(), $what);
            $last = $etag();
        }
    }

    public function testMetricsAreColumnsOfTheMinutesThatAreOver(): void
    {
        $laptop = $this->agent('attic-laptop');
        $metrics = new Metrics($this->store);
        $now = $this->clock->now();
        $metrics->record($laptop->id, $now->modify('-1441 minutes'), 1.0, 1, 1, 1, 1, 1);
        $metrics->record($laptop->id, $now->modify('-2 minutes'), 87.54, 2100, 0, 2870, null, 16);
        $metrics->addGames($laptop->id, $now->modify('-2 minutes'), 3);
        $metrics->record($laptop->id, $now->modify('-1 minute'), null, 2000, 5, 2900, 1650, 15);
        $metrics->record($laptop->id, $now, 1.0, 1, 1, 1, 1, 1);
        $minute = intdiv($now->getTimestamp(), 60);

        self::assertSame([
            'server' => ['time' => '2026-12-05T12:00:00Z'], 'hours' => 24, 'minutes' => [$minute - 2, $minute - 1],
            'mem_avail_mb' => [2100, 2000], 'swap_used_mb' => [0, 5], 'php_rss_mb' => [2870, 2900], 'mysql_rss_mb' => [null, 1650],
            'workers' => [16, 15], 'games' => [3, 0], 'cpu_pct' => [87.5, null],
        ], $this->details->metrics($laptop));

        $etag = $this->details->metricsEtag($laptop);
        $this->clock->advance(59);
        self::assertSame($etag, $this->details->metricsEtag($laptop));
        $this->clock->advance(1);
        self::assertNotSame($etag, $this->details->metricsEtag($laptop));
    }
}
