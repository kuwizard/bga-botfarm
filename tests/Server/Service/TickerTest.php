<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Service;

use Botfarm\Common\Log;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;
use Botfarm\Server\Notify\Notify;
use Botfarm\Server\Scheduler\Away;
use Botfarm\Server\Service\Caffeinate;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Service\TickReport;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Record\Event;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Tests\Server\Scheduler\SchedulerTestCase;

final class TickerTest extends SchedulerTestCase
{
    private FakeOs $os;
    private Log $log;
    /** @var list<array{time: string, level: string, kind: string, text: string, context?: array<string, mixed>}> */
    private array $records = [];
    /** @var list<string> */
    private array $notified = [];
    private bool $notifyThrowsOnce = false;
    private Meta $meta;
    private Ticker $ticker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->os = new FakeOs($this->clock);
        $this->os->programs['caffeinate'] = '/usr/bin/caffeinate';
        $this->log = new Log(null, $this->clock);
        $this->log->onRecord(function (array $record): void {
            $this->records[] = $record;
        });
        $this->meta = new Meta($this->store);
        $this->ticker = $this->newTicker();
    }

    private function newTicker(): Ticker
    {
        $notify = new class ($this) implements Notify {
            public function __construct(private readonly TickerTest $test)
            {
            }

            public function afterTick(\DateTimeImmutable $now): void
            {
                $this->test->notified($now);
            }
        };

        return new Ticker($this->store, $this->clock, $this->log, new Caffeinate($this->os, $this->log, '/tmp/caffeinate.out'), $notify);
    }

    public function notified(\DateTimeImmutable $now): void
    {
        $this->notified[] = Time::format($now);
        if ($this->notifyThrowsOnce) {
            $this->notifyThrowsOnce = false;
            throw new \RuntimeException('database is locked');
        }
    }

    /** @return list<string> */
    private function kinds(): array
    {
        return array_map(static fn(array $r): string => $r['kind'], $this->records);
    }

    /** @return list<Event> oldest first, of these kinds */
    private function events(string ...$kinds): array
    {
        $events = array_filter((new Events($this->store))->recent(100), static fn(Event $e): bool => in_array($e->kind, $kinds, true));

        return array_reverse(array_values($events));
    }

    /**
     * Ticks every `$step` seconds for `$seconds`.
     *
     * @return list<TickReport>
     */
    private function tickFor(int $seconds, int $step = 30): array
    {
        $reports = [];
        for ($t = 0; $t < $seconds; $t += $step) {
            $this->clock->advance($step);
            $reports[] = $this->ticker->tick();
        }

        return $reports;
    }

    /**
     * @param list<TickReport> $reports
     * @return list<int>
     */
    private static function expired(array $reports): array
    {
        return array_merge(...array_map(static fn(TickReport $r): array => $r->expired, $reports));
    }

    public function testTheFirstTickRecordsTheStartWhenServeHasNot(): void
    {
        $report = $this->ticker->tick();

        self::assertSame('2026-12-05T12:00:00Z', $this->meta->get(Ticker::STARTED_KEY));
        self::assertSame('2026-12-05T12:00:00Z', $this->meta->get(Ticker::LAST_TICK_KEY));
        self::assertNull($this->meta->get(Ticker::CAFFEINATE_KEY));
        self::assertSame(['2026-12-05T12:00:00Z'], $this->notified);
        self::assertFalse($report->woke);
        self::assertSame(['metrics' => 0, 'events' => 0], $report->pruned);
        self::assertTrue($report->isEmpty());

        // A start written by serve is kept
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
        $this->clock->advance(5);
        $this->ticker->tick();
        self::assertSame('2026-12-05T11:00:00Z', $this->meta->get(Ticker::STARTED_KEY));
    }

    public function testLeasesExpireOnceTheServerHasBeenUpForTwoMinutes(): void
    {
        $client = $this->agent('attic-laptop');
        $run = $this->makeRun('nemesis', 10);
        $ids = $this->leaseIds($client, 10);
        // The server (re)started 4 min after the lease: the lease runs out at 12:05, the grace at 12:06
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T12:04:00Z');
        $this->clock->set('2026-12-05T12:04:00Z');

        $reports = $this->tickFor(90);
        self::assertSame([], self::expired($reports), 'nothing expires in the grace');
        self::assertSame(JobState::Leased, $this->job($ids[0])->state);

        $reports = $this->tickFor(30); // 12:06:00, the grace's end
        self::assertSame($ids, self::expired($reports));
        self::assertSame(JobState::Pending, $this->job($ids[0])->state);
        self::assertSame(1, $this->job($ids[0])->attempt, 'an expiry is not an attempt more');
        self::assertSame(RunStatus::Running, $this->runStatus($run));
    }

    public function testAMacThatSleptGivesClientsTwoMinutesAgain(): void
    {
        $client = $this->agent('attic-laptop');
        (new Clients($this->store))->recordHeartbeat($client->id, $this->clock->now(), ['state' => 'working'], '0.1.0');
        $this->makeRun('nemesis', 10);
        $ids = $this->leaseIds($client, 10);
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
        $this->ticker->tick();

        // The lid was closed for 10 min: the leases ran out at 12:05, and the client looks lost
        $this->clock->advance(600);
        $report = $this->ticker->tick();
        self::assertTrue($report->woke);
        self::assertFalse($report->isEmpty());
        self::assertSame('2026-12-05T12:10:00Z', $this->meta->get(Ticker::STARTED_KEY));
        self::assertSame([], $report->expired);
        self::assertSame([], $report->lost);
        self::assertContains('server_woke', $this->kinds());

        // The client doesn't call in within 2 min: now it is lost, and its leases go back
        $reports = $this->tickFor(150);
        self::assertSame($ids, self::expired($reports));
        self::assertSame([['attic-laptop']], array_values(array_filter(array_map(static fn(TickReport $r): array => $r->lost, $reports))));
        self::assertFalse(array_any($reports, static fn(TickReport $r): bool => $r->woke), 'ticks 30 s apart are no wake');
    }

    public function testComingBackOnlineEndsAway(): void
    {
        $client = $this->agent('attic-laptop');
        $beat = fn() => (new Clients($this->store))->recordHeartbeat($client->id, $this->clock->now(), ['state' => 'working'], '0.1.0');
        $this->makeRun('nemesis', 10);
        $away = new Away($this->store, $this->clock);
        $away->start();
        $this->leaseIds($client, 0);
        $beat();
        $this->ticker->tick();
        $this->clock->advance(3600);

        for ($s = 0; $s <= Away::BACK_AFTER_S; $s += 10) {
            self::assertTrue($away->isOn());
            $beat();
            self::assertSame([], $this->ticker->tick()->expired);
            $this->clock->advance(10);
        }

        self::assertFalse($away->isOn());
        self::assertContains('away_ended', $this->kinds());
    }

    public function testFinishesRunsThatResultsDidNot(): void
    {
        $paused = $this->makeRun('nemesis', 2);
        $this->jobs->setState($this->jobs->idsInState($paused, JobState::Pending), JobState::Done, $this->clock->now());
        $this->runs->setStatus($paused, RunStatus::Paused);
        $stopping = $this->makeRun('robinson', 2);
        $this->jobs->setState($this->jobs->idsInState($stopping, JobState::Pending), JobState::Cancelled, $this->clock->now());
        $this->runs->setStatus($stopping, RunStatus::Stopping);
        $playing = $this->makeRun('nemesis', 2);

        $report = $this->ticker->tick();

        self::assertEquals([$paused => 'done', $stopping => 'stopped'], $report->finished);
        self::assertSame(RunStatus::Queued, $this->runStatus($playing));
        self::assertSame([], $this->ticker->tick()->finished);
    }

    public function testWritesClientLostOnceAndClientBackOnce(): void
    {
        $clients = new Clients($this->store);
        $client = $this->agent('attic-laptop');
        $clients->recordHeartbeat($client->id, $this->clock->now(), ['state' => 'working'], '0.1.0');
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');

        $this->ticker->tick();
        $reports = $this->tickFor(65, 5); // lagging, then over 60 s
        self::assertSame(['attic-laptop'], array_merge(...array_map(static fn(TickReport $r): array => $r->lost, $reports)));
        $lost = $this->events('client_lost', 'client_back');
        self::assertCount(1, $lost);
        self::assertSame([EventLevel::Warn, 'attic-laptop is lost: last seen 2026-12-05T12:00:00Z', '2026-12-05T12:01:05Z', $client->id],
            [$lost[0]->level, $lost[0]->text, Time::format($lost[0]->at), $lost[0]->clientId]);

        // Lost for 3 min, then a heartbeat
        $this->tickFor(180);
        self::assertCount(1, $this->events('client_lost', 'client_back'));
        $clients->recordHeartbeat($client->id, $this->clock->now(), ['state' => 'working'], '0.1.0');
        $report = $this->ticker->tick();
        self::assertSame(['attic-laptop'], $report->back);
        $events = $this->events('client_lost', 'client_back');
        self::assertSame([EventLevel::Info, 'client_back', 'attic-laptop is back after 3 min'], [$events[1]->level, $events[1]->kind, $events[1]->text]);

        // A new ticker reads the last word from the events: nothing repeated
        $this->ticker = $this->newTicker();
        self::assertSame([[], []], [$this->ticker->tick()->lost, $this->ticker->tick()->back]);
        self::assertCount(2, $this->events('client_lost', 'client_back'));
    }

    public function testShutdownGoodbyesNeverHeardFromAndRetiredClients(): void
    {
        $clients = new Clients($this->store);
        $stopped = $this->agent('stopped');
        $clients->recordHeartbeat($stopped->id, $this->clock->now(), ['state' => 'stopping', 'goodbye' => ['reason' => 'shutdown']], '0.1.0');
        $this->agent('silent');
        $retired = $this->agent('retired');
        $clients->retire($retired->id, $this->clock->now());
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');

        $this->clock->advance(3600);
        $report = $this->ticker->tick();

        // `stopped` said goodbye: offline, but not lost (its client_stopped needs no alert)
        self::assertSame(['silent'], $report->lost);
        self::assertSame('silent is lost: never heard from', $this->events('client_lost')[0]->text);
    }

    public function testAClientThatDoesNotComeBackFromOffIsLostOnce(): void
    {
        $client = $this->agent('attic-laptop');
        (new Clients($this->store))->recordHeartbeat($client->id, $this->clock->now(), ['state' => 'stopping', 'goodbye' => ['reason' => 'power_off', 'until' => '2026-12-05T12:30:00Z']], '0.1.0');
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');

        $this->tickFor(2400);
        self::assertSame([], $this->events('client_lost'));
        $this->tickFor(120);
        self::assertSame(['attic-laptop did not come back: it was off until 2026-12-05T12:30:00Z'], array_map(static fn($e): string => $e->text, $this->events('client_lost')));
    }

    public function testPrunesOldMetricsAndEventsHourly(): void
    {
        $client = $this->agent('attic-laptop');
        $metrics = new Metrics($this->store);
        $events = new Events($this->store);
        $now = $this->clock->now();
        $metrics->record($client->id, $now->modify('-15 days'), 1.0, 1, 0, 1, 1, 1);
        $metrics->record($client->id, $now->modify('-13 days'), 1.0, 1, 0, 1, 1, 1);
        $events->add($client->id, null, EventLevel::Info, 'old', 'old', $now->modify('-31 days'));
        $events->add($client->id, null, EventLevel::Info, 'kept', 'kept', $now->modify('-29 days'));
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T12:00:00Z');
        $clients = new Clients($this->store);

        $report = $this->ticker->tick();
        self::assertSame(['metrics' => 1, 'events' => 1], $report->pruned);
        self::assertFalse($report->isEmpty());
        self::assertCount(1, $metrics->forClient($client->id, $now->modify('-20 days')));
        self::assertSame(['kept'], array_map(static fn(Event $e): string => $e->kind, $events->recent(10)));

        // Not again within the hour (the client keeps calling in, so nothing else happens)
        $events->add($client->id, null, EventLevel::Info, 'old', 'old', $now->modify('-31 days'));
        $pruned = [];
        for ($i = 0; $i < 60; $i++) {
            $this->clock->advance(60);
            $clients->recordHeartbeat($client->id, $this->clock->now(), ['state' => 'idle'], '0.1.0');
            $pruned[] = $this->ticker->tick()->pruned;
        }
        self::assertSame(array_fill(0, 59, null), array_slice($pruned, 0, 59));
        self::assertSame(['metrics' => 0, 'events' => 1], $pruned[59]);
    }

    public function testHoldsCaffeinateWhileARunIsRunning(): void
    {
        $run = $this->makeRun('nemesis', 10);
        $this->ticker->tick();
        self::assertCount(0, $this->os->spawned, 'a queued run is no reason to stay awake');

        $this->runs->setStatus($run, RunStatus::Running);
        $report = $this->ticker->tick();
        self::assertSame(1000, $report->caffeinatePid);
        self::assertSame(['/usr/bin/caffeinate', '-is', '-w', '4242'], $this->os->spawned[0]['command']);
        self::assertSame('/tmp/caffeinate.out', $this->os->spawned[0]['log']);
        self::assertSame('1000', $this->meta->get(Ticker::CAFFEINATE_KEY));
        self::assertTrue($report->isEmpty(), 'holding is a state, not news');

        $this->ticker->tick();
        self::assertCount(1, $this->os->spawned, 'held already');

        $this->os->exit(1000);
        self::assertSame(1001, $this->ticker->tick()->caffeinatePid, 'started again when it died');

        $this->runs->setStatus($run, RunStatus::Done);
        self::assertNull($this->ticker->tick()->caffeinatePid);
        self::assertSame([[1001, SIGTERM, false]], $this->os->signalsTo(1001));
        self::assertNull($this->meta->get(Ticker::CAFFEINATE_KEY));
        $this->ticker->tick();
        self::assertCount(1, $this->os->signals, 'released once');
        self::assertSame(['caffeinate_held', 'caffeinate_held', 'caffeinate_released'], array_values(array_filter($this->kinds(), static fn(string $k): bool => str_starts_with($k, 'caffeinate'))));
    }

    public function testNoCaffeinateIsLoggedOnce(): void
    {
        $this->os->programs = [];
        $this->runs->setStatus($this->makeRun('nemesis', 10), RunStatus::Running);

        self::assertNull($this->ticker->tick()->caffeinatePid);
        self::assertNull($this->ticker->tick()->caffeinatePid);
        self::assertSame(['caffeinate_missing'], array_values(array_filter($this->kinds(), static fn(string $k): bool => str_starts_with($k, 'caffeinate'))));
    }

    public function testTheLoopTicksEveryFiveSecondsAndSurvivesAFailedTick(): void
    {
        $this->notifyThrowsOnce = true;
        $this->ticker->run($this->os, 3);

        self::assertSame(['2026-12-05T12:00:00Z', '2026-12-05T12:00:05Z', '2026-12-05T12:00:10Z'], $this->notified);
        self::assertSame(10.0, $this->os->slept, 'no sleep after the last tick');
        self::assertSame(['ticker_started', 'tick_failed', 'ticker_stopped'], $this->kinds());
        self::assertSame('database is locked', $this->records[1]['context']['exception']['message'] ?? null);
    }

    public function testAStopSignalEndsTheLoopAndReleasesCaffeinate(): void
    {
        $this->runs->setStatus($this->makeRun('nemesis', 10), RunStatus::Running);
        $this->runs->setStatus($finished = $this->makeRun('robinson', 0), RunStatus::Paused);
        $this->os->stopOnSleep = 3;

        $this->ticker->run($this->os);

        self::assertCount(1, $this->notified);
        self::assertSame(1.5, $this->os->slept, 'acted on within half a second');
        self::assertSame([[1000, SIGTERM, false]], $this->os->signalsTo(1000));
        self::assertNull($this->meta->get(Ticker::CAFFEINATE_KEY));
        self::assertSame(['ticker_started', 'caffeinate_held', 'tick', 'caffeinate_released', 'ticker_stopped'], $this->kinds());
        self::assertSame([$finished => 'done'], $this->records[2]['context']['finished'] ?? null, 'a tick that did something is logged');
    }

    public function testATickExportsTheNewResultsToTheGameRepo(): void
    {
        $repo = (string) realpath(sys_get_temp_dir()) . '/botfarm-tick-' . bin2hex(random_bytes(6));
        mkdir($repo);
        try {
            $this->makeRun('nemesis', 2);
            $project = (new \Botfarm\Server\Store\Projects($this->store))->byName('nemesis') ?? throw new \LogicException('no project');
            (new \Botfarm\Server\Store\Projects($this->store))->update($project->id, null, $repo, array_replace_recursive($project->manifest, ['results' => ['export_dir' => 'tools/bot-runs']]));
            $laptop = $this->agent('attic-laptop');
            $this->leaseIds($laptop, 2);
            $this->send($laptop, $this->wire(1, 'pass'));

            $report = $this->ticker->tick();

            self::assertSame(1, $report->exported);
            self::assertFalse($report->isEmpty());
            $line = (string) file_get_contents("{$repo}/tools/bot-runs/runs.jsonl");
            self::assertStringEndsWith(',"client":"attic-laptop","job":1}' . "\n", $line);
            self::assertSame(0, $this->ticker->tick()->exported);
        } finally {
            \Botfarm\Server\Bundles\Command::run(['rm', '-rf', $repo]);
        }
    }

    public function testReport(): void
    {
        $report = new TickReport(false, [], [], [], [], null, 12);
        self::assertTrue($report->isEmpty());
        self::assertSame(
            ['woke' => false, 'expired' => [], 'finished' => [], 'lost' => [], 'back' => [], 'pruned' => null, 'caffeinate_pid' => 12, 'exported' => 0],
            $report->toArray(),
        );
        foreach ([
            new TickReport(true, [], [], [], [], null, null),
            new TickReport(false, [], [], [], [], null, null, 2),
            new TickReport(false, [1], [], [], [], null, null),
            new TickReport(false, [], ['r' => 'done'], [], [], null, null),
            new TickReport(false, [], [], ['a'], [], null, null),
            new TickReport(false, [], [], [], ['a'], null, null),
            new TickReport(false, [], [], [], [], ['metrics' => 0, 'events' => 2], null),
        ] as $i => $notEmpty) {
            self::assertFalse($notEmpty->isEmpty(), "report {$i}");
        }
    }
}
