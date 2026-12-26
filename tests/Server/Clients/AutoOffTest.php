<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Clients;

use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\PowerMode;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\AutoOff;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Notify\Notify;
use Botfarm\Server\Service\Caffeinate;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\ClientPower;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Meta;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Scheduler\SchedulerTestCase;
use Botfarm\Tests\Server\Service\FakeOs;
use PHPUnit\Framework\Attributes\DataProvider;

/** H7 through real heartbeats and the real ticker. It is 12:00 UTC; the client is to be on again at 22:00. */
final class AutoOffTest extends SchedulerTestCase
{
    private const array SETTINGS = ['power_off' => 'off', 'off_after_min' => 15, 'starts' => '08:00, 22:00', 'starts_zone' => 'UTC'];

    private int $id;
    private Ticker $ticker;
    private Heartbeats $heartbeats;
    private Commands $commands;
    private ClientPower $power;
    private Clients $clients;

    protected function setUp(): void
    {
        parent::setUp();
        $log = new Log(null, $this->clock);
        $quiet = new class () implements Notify {
            public function afterTick(\DateTimeImmutable $now): void
            {
            }
        };
        $this->ticker = new Ticker($this->store, $this->clock, $log, new Caffeinate(new FakeOs($this->clock), $log, '/dev/null'), $quiet);
        $this->heartbeats = new Heartbeats($this->store, $this->clock);
        $this->commands = new Commands($this->store);
        $this->power = new ClientPower($this->store);
        $this->clients = new Clients($this->store);
        (new Meta($this->store))->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
        $this->id = $this->agent('dell', self::SETTINGS, ['power' => 'ready'])->id;
        $this->beat();
        $this->power->setCameBack($this->id, PowerMode::Off, true);
    }

    /** @param array<string, mixed> $change */
    private function beat(array $change = []): void
    {
        $idle = ['held' => [], 'running' => [], 'events' => [], 'spooled' => 0, 'state' => 'idle', 'logins' => 0];
        $body = array_replace(Fixtures::heartbeat(), $idle, $change);
        $this->heartbeats->receive($this->getClient($this->id), HeartbeatRequest::fromArray(array_filter($body, static fn(mixed $v): bool => $v !== null)));
    }

    /** @param array<string, mixed> $change in each heartbeat */
    private function minutes(int $minutes, array $change = []): void
    {
        for ($i = 0; $i < $minutes * 6; $i++) {
            $this->clock->advance(10);
            $this->beat($change);
            $this->ticker->tick();
        }
    }

    /** @param array<string, mixed> $change */
    private function set(array $change): void
    {
        $this->clients->setSettings($this->id, array_replace($this->getClient($this->id)->settings, $change));
    }

    /** @return list<array<string, mixed>|null> the args of each power_off */
    private function told(): array
    {
        return array_values(array_map(static fn($c): ?array => $c->args, array_filter($this->commands->recent($this->id, 50), static fn($c): bool => $c->kind === 'power_off')));
    }

    /** @return array{?string, ?string, ?string} off at, next start, why it stays on */
    private function plan(): array
    {
        $plan = (new AutoOff($this->store, $this->clock))->plan($this->getClient($this->id), Time::parse('2026-12-05T11:00:00Z')) ?? self::fail('no plan');
        $time = static fn(?\DateTimeImmutable $t): ?string => $t === null ? null : substr(Time::format($t), 5, 11);

        return [$time($plan['off_at']), $time($plan['next_start']), $plan['stays_on']];
    }

    public function testNothingToDoSwitchesItOffOnceItHasBeenOnForHalfAnHour(): void
    {
        self::assertSame(['12-05T12:30', '12-05T22:00', null], $this->plan());
        $this->minutes(29);
        self::assertSame([], $this->told(), 'idle for longer than 15 min, but on for less than 30');
        $this->minutes(2);
        self::assertSame([['until' => '2026-12-05T22:00:00Z', 'mode' => 'off']], $this->told());
        $texts = array_map(static fn($e): string => $e->text, (new Events($this->store))->recent(5, $this->id));
        self::assertContains('dell has had nothing to do for 15 min: told to go off until 2026-12-05T22:00:00Z', $texts);
    }

    /** The real clock has moved on each time it is read; a frozen one hides a time compared with a later reading. */
    public function testAClockThatMovesBetweenReadingsStillSwitchesItOff(): void
    {
        $this->minutes(29);
        $this->clock->advance(120);
        $this->beat();
        $running = new class ($this->clock) implements Clock {
            private int $reads = 0;

            public function __construct(private readonly Clock $frozen)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return $this->frozen->now()->modify('+' . ++$this->reads . ' microseconds');
            }
        };
        (new AutoOff($this->store, $running))->tick($this->getClient($this->id), Time::parse('2026-12-05T11:00:00Z'));
        self::assertCount(1, $this->told());
    }

    public function testAGameStartsTheCountAnew(): void
    {
        $this->minutes(29);
        $this->minutes(1, ['state' => 'working', 'held' => [1]]);
        $this->minutes(14);
        self::assertSame([], $this->told());
        $this->minutes(2);
        self::assertCount(1, $this->told());
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function busy(): iterable
    {
        yield 'a person' => [['logins' => 1], 'someone is logged in there'];
        yield 'an old agent' => [['logins' => null], 'its agent doesn’t say whether someone is logged in there: update it'];
        yield 'an update' => [['state' => 'updating'], 'it is busy'];
        yield 'results to send' => [['spooled' => 2], 'it has games to finish or upload'];
    }

    /** @param array<string, mixed> $change */
    #[DataProvider('busy')]
    public function testWhatKeepsItOn(array $change, string $why): void
    {
        $this->minutes(50, $change);
        self::assertSame([[], $why], [$this->told(), $this->plan()[2]]);
    }

    public function testGamesItCouldPlayKeepItOnAndOthersDoNot(): void
    {
        $run = $this->makeRun('nemesis', 3);
        $this->minutes(1);
        self::assertSame('there are games for it', $this->plan()[2]);
        $ids = $this->leaseIds($this->getClient($this->id), 3);
        self::assertSame('it has games to finish or upload', $this->plan()[2]);
        $this->jobs->setState($ids, \Botfarm\Server\Store\JobState::Pending);

        $this->runs->setClients($run, ['oracle']);
        self::assertNull($this->plan()[2]);
        $this->runs->setClients($run, null);
        $this->set(['max_workers' => 0]);
        self::assertNull($this->plan()[2]);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function notSetUp(): iterable
    {
        yield 'how' => [['power_off' => null], 'its settings don’t say how it goes off'];
        yield 'until when' => [['starts' => null], 'no start time is set'];
        yield 'another way than it was tried' => [['power_off' => 'sleep'], 'it hasn’t come back by its clock yet, from sleep. Try it once: switch it off from here for a few minutes'];
        yield 'paused' => [['paused' => true], 'it is paused'];
    }

    /** @param array<string, mixed> $settings */
    #[DataProvider('notSetUp')]
    public function testWhatHasToBeSetFirst(array $settings, string $why): void
    {
        $this->set($settings);
        $this->minutes(50);
        self::assertSame([[], $why], [$this->told(), $this->plan()[2]]);
    }

    public function testAClockThatIsNotReady(): void
    {
        $this->clients->setInfo($this->id, ['power' => 'its built-in clock is wrong'], '0.1.0');
        self::assertSame('it can’t start itself again: its built-in clock is wrong', $this->plan()[2]);
        $this->clients->setInfo($this->id, [], '0.1.0');
        self::assertSame('it can’t start itself again: run the installer on it once more', $this->plan()[2]);
    }

    public function testNotSetToSwitchItselfOffOrNotThere(): void
    {
        $this->set(['off_after_min' => null]);
        $this->minutes(50);
        self::assertSame([], $this->told());
        self::assertFalse((new AutoOff($this->store, $this->clock))->tick($this->getClient($this->id), $this->clock->now()));
        self::assertNull((new AutoOff($this->store, $this->clock))->plan($this->getClient($this->id), $this->clock->now()));

        $this->set(['off_after_min' => 15]);
        $this->clock->advance(3600);
        $this->ticker->tick();
        self::assertSame('it is offline', $this->plan()[2]);
    }

    public function testBeforeItsNextStartItStaysOnAndForHalfAnHourAfterIt(): void
    {
        $this->set(['starts' => '12:50']);
        $this->minutes(45);
        self::assertStringStartsWith('its next start is less than 30 minutes', (string) $this->plan()[2]);
        $this->minutes(30); // 13:15: 12:50 found it on, which counts as a start
        self::assertSame([[], ['12-05T13:20', '12-06T12:50', null]], [$this->told(), $this->plan()]);
        $this->minutes(6);
        self::assertSame('2026-12-06T12:50:00Z', $this->told()[0]['until'] ?? null);
    }

    public function testEveryFewHoursCountsFromWhenItGoesOff(): void
    {
        $this->set(['starts' => 'every 1 h', 'off_after_min' => 40]);
        $this->minutes(41);
        self::assertSame('2026-12-05T13:40:10Z', $this->told()[0]['until'] ?? null);
    }

    public function testACommandThatCameToNothingIsTriedAgainAfterHalfAnHour(): void
    {
        $this->minutes(31);
        self::assertSame('it has a command to answer', $this->plan()[2]);
        $this->commands->ack($this->id, $this->commands->recent($this->id, 1)[0]->id, 'failed: no', $this->clock->now());
        $this->minutes(28);
        self::assertCount(1, $this->told());
        $this->minutes(3);
        self::assertCount(2, $this->told());
    }

    private function goodbye(string $until, string $mode = 'off'): void
    {
        $id = $this->commands->add($this->id, 'power_off', ['until' => $until, 'mode' => $mode], $this->clock->now());
        $this->commands->ack($this->id, $id, 'done', $this->clock->now());
        $this->beat(['state' => 'stopping', 'goodbye' => ['reason' => 'power_off', 'until' => $until]]);
    }

    /** @return iterable<string, array{int, list<string>}> seconds after the goodbye; how it is known to come back */
    public static function comingBack(): iterable
    {
        yield 'by hand, before its time' => [1800, ['off']];
        yield 'by its clock' => [3595, ['off', 'sleep']];
        yield 'by its clock, slowly' => [4200, ['off', 'sleep']];
        yield 'too late' => [4201, ['off']];
    }

    /** @param list<string> $modes */
    #[DataProvider('comingBack')]
    public function testComingBackByItsClockIsRemembered(int $seconds, array $modes): void
    {
        $this->goodbye('2026-12-05T13:00:00Z', 'sleep');
        $this->clock->advance($seconds);
        $this->beat();
        self::assertSame($modes, $this->power->get($this->id)['came_back']);
        self::assertEquals($this->clock->now(), $this->power->get($this->id)['on_since']);
    }

    public function testNotComingBackIsRememberedToo(): void
    {
        $this->goodbye('2026-12-05T13:00:00Z');
        $this->clock->advance(3 * 3600);
        (new Meta($this->store))->set(Ticker::STARTED_KEY, '2026-12-05T14:30:00Z');
        $this->beat();
        self::assertSame(['off'], $this->power->get($this->id)['came_back'], 'the Mac slept at that time: it may have been on');

        (new Meta($this->store))->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
        $this->goodbye('2026-12-05T16:00:00Z');
        $this->clock->advance(3 * 3600);
        $this->beat();
        self::assertSame([], $this->power->get($this->id)['came_back']);
        self::assertStringContainsString('from being switched off', (string) $this->plan()[2]);
    }

    public function testWhatCountsAsAStart(): void
    {
        $first = $this->power->get($this->id)['on_since'];
        $this->clock->advance(60);
        $this->beat();
        $this->beat(['state' => 'stopping', 'goodbye' => ['reason' => 'restart']]);
        $this->beat(['info' => Fixtures::info()]);
        self::assertEquals($first, $this->power->get($this->id)['on_since'], 'an agent that updates itself is not a computer that starts');

        $this->beat(['info' => Fixtures::info()]);
        self::assertEquals($this->clock->now(), $this->power->get($this->id)['on_since'], 'no goodbye: a power cut');
        $this->beat(['state' => 'stopping', 'goodbye' => ['reason' => 'shutdown']]);
        $this->clock->advance(60);
        $this->beat();
        self::assertEquals($this->clock->now(), $this->power->get($this->id)['on_since']);
    }
}
