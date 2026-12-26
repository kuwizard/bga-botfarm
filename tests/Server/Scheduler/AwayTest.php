<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Scheduler;

use Botfarm\Common\Time;
use Botfarm\Server\Scheduler\Away;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\RunStatus;

/** "I'm going offline" (§4.5 step 6). */
final class AwayTest extends SchedulerTestCase
{
    private Away $away;
    private Meta $meta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->away = new Away($this->store, $this->clock);
        $this->meta = new Meta($this->store);
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T10:00:00Z');
    }

    /** @param array<string, mixed> $heartbeat */
    private function beat(int $clientId, array $heartbeat = []): void
    {
        (new Clients($this->store))->recordHeartbeat($clientId, $this->clock->now(), $heartbeat, 'test');
    }

    /** @return array{since: string, left: bool, waiting: list<string>, pending: int} */
    private function state(): array
    {
        return $this->away->toArray() ?? throw new \LogicException('not away');
    }

    private function tick(bool $woke = false): bool
    {
        return $this->away->tick($woke, Time::parse($this->meta->get(Ticker::STARTED_KEY) ?? ''));
    }

    public function testEveryGameIsHandedOutByTheClientsSpeeds(): void
    {
        $this->makeRun('nemesis', 1000);
        $slow = $this->agent('slow', ['max_workers' => 1]);
        $fast = $this->agent('fast', ['max_workers' => 3]);
        foreach (['draining' => ['state' => 'draining'], 'stopped' => ['goodbye' => ['reason' => 'shutdown']], 'full' => ['state' => 'memory_paused']] as $name => $heartbeat) {
            $this->beat($this->agent($name)->id, $heartbeat);
        }
        $this->agent('no-workers', ['max_workers' => 0]);
        self::assertNull($this->away->toArray());
        self::assertFalse($this->tick());

        $this->away->start();
        self::assertSame(['since' => '2026-12-05T12:00:00Z', 'left' => false, 'waiting' => ['fast', 'slow'], 'pending' => 1000], $this->state());

        self::assertCount(250, $this->leaseIds($slow, 0), 'with a full buffer too');
        self::assertCount(750, $this->leaseIds($fast, 5));
        self::assertSame(['fast', 'slow'], $this->state()['waiting'], 'they may still be downloading the code');

        $this->clock->advance(5);
        $this->leaseIds($slow, 0);
        self::assertSame(['fast'], $this->state()['waiting']);
        $this->leaseIds($fast, 0);
        self::assertSame(['since' => '2026-12-05T12:00:00Z', 'left' => false, 'waiting' => [], 'pending' => 0], $this->state());
    }

    public function testAClientGetsADayOfWorkAtMost(): void
    {
        $this->makeRun('nemesis', 3000, ['offlineHours' => 1.0]);
        $client = $this->agent('laptop', ['max_workers' => 2]);
        $this->timed($client, 'nemesis', 120); // 2 workers at 2 min a game: 1 a minute
        $this->away->start();

        self::assertCount(1440, $this->leaseIds($this->getClient($client->id), 0));
        $this->clock->advance(5);
        self::assertSame([], $this->leaseIds($this->getClient($client->id), 0));
        self::assertSame([[], 1560], [$this->state()['waiting'], $this->state()['pending']]);
    }

    public function testARunMadeMeanwhileIsWaitedForToo(): void
    {
        $client = $this->agent('laptop');
        $this->away->start();
        self::assertSame([], $this->state()['waiting'], 'no run, nothing to wait for');
        $this->leaseIds($client, 0);

        $this->clock->advance(5);
        $this->makeRun('nemesis', 10);
        self::assertSame(['laptop'], $this->state()['waiting']);
        $this->leaseIds($client, 0);
        $this->clock->advance(5);
        $this->leaseIds($client, 0);
        self::assertSame([], $this->state()['waiting']);
    }

    /** The Mac is opened on the plane, with no network: every client looks lost, but is playing. */
    public function testNoLeaseExpiresUntilTheMacIsBack(): void
    {
        $run = $this->makeRun('nemesis', 10);
        $client = $this->agent('laptop');
        $this->beat($client->id);
        $this->away->start();
        $ids = $this->leaseIds($client, 0);
        self::assertFalse($this->tick());
        self::assertFalse($this->state()['left'], 'still at home');

        $this->clock->advance(3 * 3600);
        $this->meta->set(Ticker::STARTED_KEY, Time::format($this->clock->now())); // as the ticker does on waking
        self::assertFalse($this->tick(woke: true));
        self::assertTrue($this->state()['left']);
        $this->clock->advance(3600);
        self::assertFalse($this->tick());
        self::assertSame([], $this->scheduler->expireLeases(Time::parse('2026-12-05T15:00:00Z')));

        // A minute of airport Wi-Fi, then nothing again
        $this->beat($client->id);
        self::assertFalse($this->tick());
        $this->clock->advance(Away::BACK_AFTER_S);
        self::assertFalse($this->tick(), 'the client is gone again');

        // Home
        foreach (range(0, Away::BACK_AFTER_S - 10, 10) as $ignored) {
            $this->beat($client->id);
            self::assertFalse($this->tick());
            $this->clock->advance(10);
        }
        $this->beat($client->id);
        self::assertTrue($this->tick());

        self::assertFalse($this->away->isOn());
        self::assertSame([], $this->meta->withPrefix(Away::PREFIX));
        $started = Time::parse($this->meta->get(Ticker::STARTED_KEY) ?? '');
        self::assertEquals($this->clock->now(), $started, 'clients get 2 min to say what they hold');
        self::assertSame([], $this->scheduler->expireLeases($started));
        self::assertSame(JobState::Leased, $this->job($ids[0])->state);
        $this->clock->advance(Scheduler::START_GRACE_S);
        self::assertSame($ids, $this->scheduler->expireLeases($started), 'and then the usual rules apply');
        self::assertSame(RunStatus::Running, $this->runStatus($run));
    }

    public function testLosingEveryClientWithoutSleepingCountsAsLeaving(): void
    {
        $client = $this->agent('laptop');
        $this->beat($client->id);
        $this->away->start();
        $this->clock->advance(30);
        $this->tick();
        self::assertFalse($this->state()['left'], 'late is not gone');
        $this->clock->advance(60);
        $this->tick();
        self::assertTrue($this->state()['left']);
    }

    public function testStayingAfterAllChangesNothingElse(): void
    {
        $this->makeRun('nemesis', 1000);
        $laptop = $this->agent('laptop', ['max_workers' => 1]);
        $this->agent('abroad', ['max_workers' => 1]);
        $this->away->start();
        $this->clock->advance(5);
        $this->away->start();
        self::assertSame('2026-12-05T12:00:00Z', $this->state()['since'], 'a second press changes nothing');

        $this->away->stop();

        self::assertNull($this->away->toArray());
        self::assertSame('2026-12-05T10:00:00Z', $this->meta->get(Ticker::STARTED_KEY));
        self::assertCount(250, $this->leaseIds($laptop, 1000), 'the usual cap');
    }
}
