<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Notify;

use Botfarm\Common\Log;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Server\Notify\AlertKind;
use Botfarm\Server\Notify\Alerts;
use Botfarm\Server\Notify\AlertSettings;
use Botfarm\Server\Notify\Channel;
use Botfarm\Server\Service\Caffeinate;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Tests\Server\Scheduler\SchedulerTestCase;
use Botfarm\Tests\Server\Service\FakeOs;

/** The alerts as the real ticker triggers them. */
final class AlertsTest extends SchedulerTestCase
{
    /** @var list<string> */
    private array $sent = [];
    private ?string $why = null;
    /** @var list<string> */
    private array $logged = [];
    private Events $events;
    private Clients $clients;
    private Meta $meta;
    private AlertSettings $settings;
    private Ticker $ticker;

    protected function setUp(): void
    {
        parent::setUp();
        $this->events = new Events($this->store);
        $this->clients = new Clients($this->store);
        $this->meta = new Meta($this->store);
        $this->settings = new AlertSettings($this->meta);
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
        $this->ticker = $this->newTicker();
    }

    private function newTicker(): Ticker
    {
        $log = new Log(null, $this->clock);
        $log->onRecord(function (array $record): void {
            if (str_starts_with($record['kind'], 'alert')) {
                $this->logged[] = "{$record['level']} {$record['kind']}: {$record['text']}";
            }
        });

        $channel = new class ($this->deliver(...)) implements Channel {
            /** @param \Closure(string, string): ?string $deliver */
            public function __construct(private readonly \Closure $deliver)
            {
            }

            public function send(string $title, string $message): ?string
            {
                return ($this->deliver)($title, $message);
            }
        };

        return new Ticker($this->store, $this->clock, $log, new Caffeinate(new FakeOs($this->clock), $log, '/dev/null'), new Alerts($this->store, $channel, $log));
    }

    private function deliver(string $title, string $message): ?string
    {
        $this->sent[] = "{$title} | {$message}";

        return $this->why;
    }

    /** @return list<string> what was sent since the last call */
    private function sent(): array
    {
        $sent = $this->sent;
        $this->sent = [];

        return $sent;
    }

    private function tickFor(int $seconds): void
    {
        for ($t = 0; $t < $seconds; $t += 5) {
            $this->clock->advance(5);
            $this->ticker->tick();
        }
    }

    /** @param array<string, mixed> $body */
    private function heartbeat(Client $client, array $body = ['state' => 'working']): void
    {
        $this->clients->recordHeartbeat($client->id, $this->clock->now(), $body, '0.1.0');
    }

    private function event(?Client $client, string $kind, string $text): void
    {
        $this->events->add($client?->id, null, EventLevel::Error, $kind, $text, $this->clock->now());
    }

    private function cluster(string $title): void
    {
        $this->store->execute("INSERT INTO clusters (project_id, title) SELECT id, ? FROM projects WHERE name = 'nemesis'", [$title]);
    }

    public function testLostAfterTwoMinutesAndBackOnceEach(): void
    {
        $client = $this->agent('attic-laptop');
        $this->heartbeat($client);
        $this->ticker->tick();

        $this->tickFor(115);
        self::assertNotNull($this->events->lastOfKinds($client->id, ['client_lost']), 'the event comes after 60 s');
        self::assertSame([], $this->sent(), 'the alert waits for 2 min');
        $this->tickFor(5);
        self::assertSame(['Client lost | No heartbeat from attic-laptop for 2 min'], $this->sent());

        // Not again, nor by a restarted ticker
        $this->tickFor(900);
        $this->ticker = $this->newTicker();
        $this->tickFor(60);
        self::assertSame([], $this->sent());

        $this->heartbeat($client);
        $this->tickFor(10);
        self::assertSame(['Client back | attic-laptop is back after 17 min'], $this->sent());
    }

    public function testAShortAbsenceAndAShutdownAreNoAlerts(): void
    {
        $short = $this->agent('short');
        $stopped = $this->agent('stopped');
        $this->heartbeat($short);
        $this->heartbeat($stopped, ['state' => 'stopping', 'goodbye' => ['reason' => 'shutdown']]);
        $this->ticker->tick();

        $this->tickFor(100);
        $this->heartbeat($short);
        $this->tickFor(10);

        self::assertNotNull($this->events->lastOfKinds($short->id, ['client_back']));
        self::assertSame([], $this->sent());
        for ($i = 0; $i < 40; $i++) {
            $this->heartbeat($short);
            $this->tickFor(60);
        }
        self::assertSame([], $this->sent());
    }

    public function testOffUntilATimeAlertsOnceWhenItDoesNotComeBack(): void
    {
        $client = $this->agent('attic-laptop');
        $this->heartbeat($client, ['state' => 'stopping', 'goodbye' => ['reason' => 'power_off', 'until' => '2026-12-05T12:30:00Z']]);
        $this->ticker->tick();

        $this->tickFor(2400);
        self::assertSame([], $this->sent());
        $this->tickFor(900);
        self::assertSame(['Client lost | attic-laptop did not come back: it was off until 2026-12-05T12:30:00Z'], $this->sent());
    }

    public function testAFlappingClientIsReportedOnceIn10MinAndTheLastWordIsRight(): void
    {
        $client = $this->agent('attic-laptop');
        $this->heartbeat($client);
        $this->ticker->tick();
        $this->tickFor(120);
        $this->heartbeat($client);
        $this->tickFor(5);
        self::assertCount(2, $this->sent(), 'lost at 2:00, back at 2:05');

        // Lost again: its alert is due at 4:05, but waits until 12:00
        $this->tickFor(590);
        self::assertSame([], $this->sent());
        $this->tickFor(5);
        self::assertSame(['Client lost | No heartbeat from attic-laptop for 10 min'], $this->sent());

        // Back at once, within 10 min of the last "back": it waits too, and is not lost
        $this->heartbeat($client);
        $this->clock->advance(4);
        $this->ticker->tick();
        self::assertSame([], $this->sent());
        $this->heartbeat($client);
        $this->tickFor(5);
        self::assertCount(1, $this->sent());
    }

    public function testAClientRetiredWhileLostIsForgotten(): void
    {
        $client = $this->agent('attic-laptop');
        $this->heartbeat($client);
        $this->ticker->tick();
        $this->tickFor(120);
        self::assertCount(1, $this->sent());

        $this->clients->retire($client->id, $this->clock->now());
        $this->tickFor(5);
        self::assertStringContainsString('"lost":[]', (string) $this->meta->get(Alerts::STATE_KEY));
        self::assertSame([], $this->sent());
    }

    public function testAgentEventsOncePerKindAndClientIn10Min(): void
    {
        $laptop = $this->agent('attic-laptop', ['paused' => false]);
        $abroad = $this->agent('abroad');
        $this->event($laptop, 'memory_kill', 'before the first tick: not news');
        $this->ticker->tick();
        self::assertSame([], $this->sent());

        $this->event($laptop, 'memory_kill', 'killed pid 1');
        $this->event($laptop, 'memory_kill', 'killed pid 2');
        $this->event($abroad, 'memory_kill', 'killed pid 3');
        $this->event($laptop, 'mem_low', 'not a kind alerted about');
        $this->event($laptop, 'memory_paused', 'paused itself');
        $this->event($laptop, 'rollback', 'went back to 0.1.0');
        $this->event($laptop, 'previous_boot_oom', "OOM failures:\nline 1\nline 2");
        $this->event(null, 'memory_kill', str_repeat('é', 201));
        $this->tickFor(5);

        self::assertSame([
            'Worker killed: out of memory | attic-laptop: killed pid 1',
            'Worker killed: out of memory | abroad: killed pid 3',
            'Agent paused itself | attic-laptop: paused itself',
            'Agent update rolled back | attic-laptop: went back to 0.1.0',
            'Out of memory before the last boot | attic-laptop: OOM failures:',
            'Worker killed: out of memory | ' . str_repeat('é', 199) . '…',
        ], $this->sent());
        self::assertContains('info alert_limited: Not sent, there was one within 10 min: killed pid 2', $this->logged);

        // A restarted ticker remembers the limit, which ends after 10 min
        $this->ticker = $this->newTicker();
        $this->heartbeat($laptop);
        $this->heartbeat($abroad);
        $this->clock->advance(595);
        $this->heartbeat($laptop);
        $this->heartbeat($abroad);
        $this->event($laptop, 'memory_kill', 'killed pid 4');
        $this->ticker->tick();
        self::assertSame([], $this->sent());
        $this->event($laptop, 'memory_kill', 'killed pid 5');
        $this->tickFor(5);
        self::assertSame(['Worker killed: out of memory | attic-laptop: killed pid 5'], $this->sent());
    }

    public function testEachFinishedRunAlertsAndAStoppedOneDoesNot(): void
    {
        $this->ticker->tick();
        $first = $this->makeRun('nemesis', 0);
        $second = $this->makeRun('robinson', 0);
        $this->lifecycle->stop($this->makeRun('nemesis', 3), $this->clock->now());

        $this->tickFor(10);

        self::assertEqualsCanonicalizing(["Run finished | {$first}: 0 passed, 0 failed", "Run finished | {$second}: 0 passed, 0 failed"], $this->sent());
    }

    public function testNewClustersComeInOneAlertAndWaitForTheLimit(): void
    {
        $this->bundledProject('nemesis');
        $this->cluster('old');
        $this->ticker->tick();

        $this->cluster('TypeError: a');
        $this->tickFor(10);
        self::assertSame(['New failure cluster | nemesis: TypeError: a'], $this->sent());

        $this->cluster('TypeError: b');
        $this->tickFor(5);
        $this->cluster('TypeError: c');
        $this->tickFor(580);
        self::assertSame([], $this->sent());
        $this->tickFor(10);
        self::assertSame(['New failure cluster | 2 new clusters: nemesis: TypeError: b; nemesis: TypeError: c'], $this->sent());
    }

    public function testAnIdGivenAgainAfterAProjectWasRemovedStillAlerts(): void
    {
        $this->bundledProject('nemesis');
        $this->cluster('kept');
        $this->cluster('removed');
        $this->ticker->tick();

        $this->store->execute("DELETE FROM clusters WHERE title = 'removed'");
        $this->tickFor(5);
        $this->cluster('TypeError: a'); // gets the removed one's id
        $this->tickFor(5);

        self::assertSame(['New failure cluster | nemesis: TypeError: a'], $this->sent());
    }

    public function testEveryRegressedClusterAlerts(): void
    {
        $this->ticker->tick();
        $run = $this->makeRun('nemesis', 1);
        foreach (['cluster 1', 'cluster 2'] as $text) {
            $this->events->add(null, $run, EventLevel::Warn, 'cluster_regressed', $text, $this->clock->now());
        }
        $this->tickFor(10);

        self::assertSame(['A fixed failure is back | cluster 1', 'A fixed failure is back | cluster 2'], $this->sent(), 'two of one run are not limited');
    }

    public function testAKindTurnedOffIsHandledSilently(): void
    {
        $client = $this->agent('attic-laptop');
        $this->bundledProject('nemesis');
        $this->heartbeat($client);
        $this->ticker->tick();
        foreach ([AlertKind::ClientLost, AlertKind::MemoryKill, AlertKind::NewCluster] as $kind) {
            $this->settings->set($kind, false);
            $this->settings->set($kind, false);
        }
        self::assertSame('["client_lost","memory_kill","new_cluster"]', $this->meta->get(AlertSettings::OFF_KEY));

        $this->event($client, 'memory_kill', 'killed');
        $this->cluster('TypeError: a');
        $this->tickFor(120);
        foreach ([AlertKind::ClientLost, AlertKind::MemoryKill, AlertKind::NewCluster] as $kind) {
            $this->settings->set($kind, true);
        }
        $this->tickFor(5);
        self::assertSame([], $this->sent(), 'turned on again: what happened meanwhile is not sent');

        $this->heartbeat($client);
        $this->tickFor(5);
        self::assertSame(['Client back | attic-laptop is back after 1 min'], $this->sent(), 'each kind has its own switch');
    }

    public function testAnAlertThatCannotBeSentIsLoggedAndNotRepeated(): void
    {
        $this->ticker->tick();
        $this->why = 'no osascript on this machine';
        $this->event(null, 'rollback', 'went back');
        $this->tickFor(10);

        self::assertCount(1, $this->sent());
        self::assertSame(['warn alert_failed: Could not send an alert: no osascript on this machine'], $this->logged);
    }

    public function testEventIdsStartingAgainAfterAPruneAreNotMissed(): void
    {
        $this->event(null, 'old', 'x');
        $this->event(null, 'old', 'x');
        $this->ticker->tick();
        $this->store->execute('DELETE FROM events');
        $this->tickFor(5);

        $this->event(null, 'rollback', 'went back');
        $this->tickFor(5);

        self::assertSame(['Agent update rolled back | went back'], $this->sent());
    }

    public function testAnOddOffListMeansOn(): void
    {
        $this->meta->set(AlertSettings::OFF_KEY, 'null');

        self::assertTrue($this->settings->isOn(AlertKind::Rollback));
    }
}
