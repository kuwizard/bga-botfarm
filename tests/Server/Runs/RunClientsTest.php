<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Runs;

use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Runs\RunError;
use Botfarm\Server\Runs\RunService;
use Botfarm\Server\Scheduler\Away;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\StoreException;
use Botfarm\Tests\Server\Scheduler\SchedulerTestCase;

/** Changing who plays an active run, and the games that move with it (§4.5 step 7). */
final class RunClientsTest extends SchedulerTestCase
{
    private RunService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = RunService::on($this->store, $this->clock, new BundleStore(sys_get_temp_dir()), new FakeLister());
    }

    /** @param list<int> $running the games its workers are at */
    private function beat(Client $client, array $running = []): void
    {
        (new Clients($this->store))->recordHeartbeat($client->id, $this->clock->now(), [
            'running' => array_map(static fn(int $job): array => ['job' => $job], $running),
        ], 'test');
    }

    /** @return list<int> */
    private function heldBy(Client $client, string $run): array
    {
        return $this->jobs->leasedByClient($run)[$client->id] ?? [];
    }

    /** @return list<array{string, ?array<string, mixed>}> */
    private function commandsOf(Client $client): array
    {
        return array_map(static fn($c): array => [$c->kind, $c->args], (new Commands($this->store))->recent($client->id, 10));
    }

    private function refusal(callable $do): string
    {
        try {
            $do();
        } catch (RunError $e) {
            return $e->getMessage();
        }
        self::fail('not refused');
    }

    public function testAnExcludedClientKeepsOnlyTheBatchesItIsPlaying(): void
    {
        $dell = $this->agent('dell');
        $msi = $this->agent('msi');
        $run = $this->makeRun('nemesis', 200);
        $this->beat($dell);
        $this->beat($msi);
        self::assertSame(range(1, 50), $this->leaseIds($this->getClient($dell->id), 50));
        // Two workers, on the third game of 1-10 and the first of 11-20; 999 is another run's
        $this->beat($dell, [3, 11, 999]);

        self::assertSame(['msi'], $this->service->excludeClient($run, 'dell')->clients);

        self::assertSame(range(3, 20), $this->heldBy($dell, $run));
        self::assertSame([['cancel_jobs', ['jobs' => [1, 2, ...range(21, 50)]]]], $this->commandsOf($dell));
        self::assertSame([JobState::Pending, 1], [$this->job(50)->state, $this->job(50)->attempt]);
        self::assertSame([], $this->leaseIds($this->getClient($dell->id), 50));
        self::assertSame([1, 2, 21], $this->leaseIds($this->getClient($msi->id), 3));

        // What it still answers changes nothing, and a game it did finish counts
        $this->send($dell, $this->wire(21, 'cancelled', ['attempt' => 1]));
        self::assertSame([$msi->id, JobState::Leased], [$this->job(21)->clientId, $this->job(21)->state]);
        $this->send($dell, $this->wire(3), $this->wire(22, 'pass', ['attempt' => 1]));
        self::assertSame([JobState::Done, JobState::Done], [$this->job(3)->state, $this->job(22)->state]);
    }

    public function testAnExcludedClientThatIsGoneKeepsNothing(): void
    {
        $dell = $this->agent('dell');
        $this->agent('msi');
        (new Meta($this->store))->set(Ticker::STARTED_KEY, '2026-12-05T10:00:00Z');
        $run = $this->makeRun('nemesis', 40);
        $this->beat($dell);
        $this->leaseIds($this->getClient($dell->id), 10);
        $this->beat($dell, [1]);
        $this->clock->advance(3600);

        $this->service->excludeClient($run, 'dell');

        self::assertSame([], $this->heldBy($dell, $run));
    }

    /** Alone it held the whole run, so the one that joins would find nothing until the end */
    public function testAnIncludedClientFindsGamesThatTheOthersHeld(): void
    {
        $dell = $this->agent('dell');
        $msi = $this->agent('msi');
        $run = $this->makeRun('nemesis', 400, ['clients' => ['dell']]);
        $this->beat($dell);
        $this->beat($msi);
        $this->timed($dell, 'nemesis', 30);
        $this->timed($msi, 'nemesis', 10); // three times as fast
        self::assertCount(400, $this->leaseIds($this->getClient($dell->id), 600));
        $this->beat($dell, [1]);
        self::assertSame([], $this->leaseIds($this->getClient($msi->id), 100));

        self::assertSame(['dell', 'msi'], $this->service->includeClient($run, 'msi')->clients);

        // Half of its quarter, as if it had asked with msi there
        self::assertSame(range(1, 50), $this->heldBy($dell, $run));
        self::assertSame([], $this->leaseIds($this->getClient($dell->id), 100));
        self::assertSame(range(51, 150), $this->leaseIds($this->getClient($msi->id), 100));
    }

    public function testOneThatOnlyFinishesWhatItHasKeepsItAndSmallHoldersToo(): void
    {
        $dell = $this->agent('dell');
        $lenovo = $this->agent('lenovo');
        $this->agent('msi');
        $run = $this->makeRun('nemesis', 100, ['clients' => ['dell', 'lenovo']]);
        $this->jobs->lease(range(1, 60), $dell->id, $this->clock->now()->modify('+300 seconds'), $this->clock->now());
        $this->jobs->lease(range(61, 65), $lenovo->id, $this->clock->now()->modify('+300 seconds'), $this->clock->now());
        (new Clients($this->store))->recordHeartbeat($dell->id, $this->clock->now(), ['state' => 'draining'], 'test');

        $this->service->includeClient($run, 'msi');

        self::assertCount(60, $this->heldBy($dell, $run));
        self::assertCount(5, $this->heldBy($lenovo, $run));
        self::assertSame([], [...$this->commandsOf($dell), ...$this->commandsOf($lenovo)]);
    }

    public function testNothingIsTakenWhenAllIsBeingPlayed(): void
    {
        $dell = $this->agent('dell', ['batch_size_override' => 20]);
        $this->agent('msi');
        $run = $this->makeRun('nemesis', 20);
        $this->jobs->lease(range(1, 20), $dell->id, $this->clock->now()->modify('+300 seconds'), $this->clock->now());
        $this->beat($dell, [1]);

        $this->service->excludeClient($run, 'dell');

        self::assertCount(20, $this->heldBy($dell, $run));
        self::assertSame([], $this->commandsOf($dell));
    }

    public function testARunWithOfflineHoursIsSharedOutWhole(): void
    {
        $dell = $this->agent('dell', ['max_workers' => 2]);
        $msi = $this->agent('msi', ['max_workers' => 2]);
        $run = $this->makeRun('nemesis', 100, ['clients' => ['dell'], 'offlineHours' => 8.0]);
        $this->beat($dell);
        $this->beat($msi);
        self::assertCount(100, $this->leaseIds($this->getClient($dell->id), 100));

        $this->service->includeClient($run, 'msi');

        self::assertSame(range(1, 50), $this->heldBy($dell, $run));
        self::assertSame(range(51, 100), $this->leaseIds($this->getClient($msi->id), 0));
    }

    public function testWhileGoingOfflineTheClientsAreWaitedForAgain(): void
    {
        $dell = $this->agent('dell', ['max_workers' => 2]);
        $msi = $this->agent('msi', ['max_workers' => 2]);
        $run = $this->makeRun('nemesis', 100, ['clients' => ['dell']]);
        $this->beat($dell);
        $this->beat($msi);
        $away = new Away($this->store, $this->clock);
        $waiting = static fn(): array => $away->toArray()['waiting'] ?? throw new \LogicException('not away');
        $away->start();
        $this->clock->advance(5);
        foreach ([$dell, $dell, $msi] as $client) {
            $this->leaseIds($this->getClient($client->id), 0);
        }
        self::assertSame([], $waiting());

        $this->service->includeClient($run, 'msi');

        self::assertSame(['dell', 'msi'], $waiting());
        self::assertCount(50, $this->heldBy($dell, $run));
        self::assertCount(50, $this->leaseIds($this->getClient($msi->id), 0));
    }

    public function testWhoCannotBeIncludedOrExcluded(): void
    {
        $this->agent('dell');
        $this->agent('paused', ['paused' => true]);
        $this->agent('idle', ['max_workers' => 0]);
        $this->agent('other', ['projects' => ['robinson']]);
        $this->agent('old-php', [], ['php_version' => '8.3.9']);
        $open = $this->makeRun('nemesis', 5);
        $listed = $this->makeRun('nemesis', 5, ['clients' => ['dell', 'retired-long-ago']]);

        self::assertSame([
            "Cannot exclude dell from {$open}: no other client could play it",
            "Cannot exclude dell from {$listed}: no other client could play it",
            "paused doesn't play {$listed}",
            "dell may play {$open} already",
            "dell may play {$listed} already",
            "Cannot include paused in {$listed}: it is paused",
            "Cannot include idle in {$listed}: its max workers is 0",
            "Cannot include other in {$listed}: its settings don't allow nemesis",
            "Cannot include old-php in {$listed}: PHP 8.3.9 does not meet >=8.4",
        ], [
            $this->refusal(fn() => $this->service->excludeClient($open, 'dell')),
            $this->refusal(fn() => $this->service->excludeClient($listed, 'dell')),
            $this->refusal(fn() => $this->service->excludeClient($listed, 'paused')),
            $this->refusal(fn() => $this->service->includeClient($open, 'dell')),
            $this->refusal(fn() => $this->service->includeClient($listed, 'dell')),
            $this->refusal(fn() => $this->service->includeClient($listed, 'paused')),
            $this->refusal(fn() => $this->service->includeClient($listed, 'idle')),
            $this->refusal(fn() => $this->service->includeClient($listed, 'other')),
            $this->refusal(fn() => $this->service->includeClient($listed, 'old-php')),
        ]);
        self::assertStringStartsWith('No client named "nobody"', $this->refusal(fn() => $this->service->includeClient($listed, 'nobody')));

        $this->service->stop($listed);
        self::assertSame("Cannot change the clients of {$listed}: it is stopped", $this->refusal(fn() => $this->service->excludeClient($listed, 'dell')));
        // Excluding from an open run names the others, whatever they can play now
        $this->agent('msi');
        self::assertSame(['idle', 'msi', 'old-php', 'other', 'paused'], $this->service->excludeClient($open, 'dell')->clients);
    }

    public function testNoSuchRun(): void
    {
        $this->expectException(StoreException::class);
        $this->scheduler->takeBack('nemesis/nope');
    }
}
