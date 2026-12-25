<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Clients;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\EnrollTokens;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Metrics;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Releases;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Store\StoreTestCase;

/** `/enroll`, `/heartbeat` and `/ack` through the App, in-process (B3). */
final class AgentApiTest extends StoreTestCase
{
    private App $app;
    private Clients $clients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = App::create($this->store, new Log(null, $this->clock), $this->clock, App::ASSETS, static fn(): string => 'req');
        $this->clients = new Clients($this->store);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, array<string, mixed>}
     */
    private function post(string $path, array $body, ?string $token = null): array
    {
        $headers = $token === null ? [] : ['Authorization' => "Bearer {$token}"];
        $response = $this->app->handle(new Request('POST', $path, [], $headers, Json::encode($body)));

        return [$response->status, Json::decodeObject($response->body())];
    }

    private function enrollToken(int $ttl = Enrollment::DEFAULT_TTL_S): string
    {
        return (new Enrollment($this->store, $this->clock))->createToken($ttl)['token'];
    }

    /**
     * @param array<string, mixed> $change
     * @return array{int, string} the client id and its token
     */
    private function enroll(array $change = []): array
    {
        [$status, $body] = $this->post('/api/agent/enroll', array_replace(Fixtures::enroll(), ['enroll_token' => $this->enrollToken()], $change));
        self::assertSame(200, $status, Json::encode($body));
        self::assertIsInt($body['client_id']);
        self::assertIsString($body['token']);

        return [$body['client_id'], $body['token']];
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed> the reply
     */
    private function heartbeat(string $token, array $change = []): array
    {
        [$status, $body] = $this->post('/api/agent/heartbeat', array_replace(Fixtures::heartbeat(), ['events' => []], $change), $token);
        self::assertSame(200, $status, Json::encode($body));

        return $body;
    }

    private function getClient(int $id): Client
    {
        return $this->clients->get($id) ?? throw new \LogicException("No client {$id}");
    }

    /** @return list<int> job ids, leased to the client until 12:05 */
    private function leasedJobs(int $clientId, int $count): array
    {
        $run = $this->newRun();
        $jobs = new Jobs($this->store);
        $jobs->insertMany($run, array_map(static fn(int $seed): array => ['name' => "seed {$seed}", 'data' => [$seed], 'seed' => $seed], range(1, $count)));
        $ids = $jobs->pendingIds($run, $count);
        $jobs->lease($ids, $clientId, $this->clock->now()->modify('+5 minutes'), $this->clock->now());

        return $ids;
    }

    /** @return list<string> */
    private function eventKinds(int $clientId): array
    {
        return array_map(static fn($e): string => $e->kind, (new Events($this->store))->recent(50, $clientId));
    }

    public function testEnrollCreatesTheClientWithDefaultSettings(): void
    {
        [$id, $token] = $this->enroll();

        $client = $this->getClient($id);
        self::assertSame(['attic-laptop', 'attic', '0.1.0'], [$client->name, $client->location, $client->agentVersion]);
        self::assertSame(Enrollment::DEFAULT_SETTINGS, $client->settings);
        self::assertSame(Auth::hashToken($token), $client->tokenHash);
        self::assertSame(64, strlen($token));
        // Everything the agent reported, minus the secret and what has its own column
        self::assertSame(array_diff_key(Fixtures::enroll(), array_flip(['enroll_token', 'name', 'location', 'agent_version'])), $client->info);
        self::assertSame(['client_enrolled'], $this->eventKinds($id));
    }

    public function testAnEnrollTokenWorksOnce(): void
    {
        $enrollToken = $this->enrollToken();
        [$status, $body] = $this->post('/api/agent/enroll', array_replace(Fixtures::enroll(), ['enroll_token' => $enrollToken]));
        self::assertSame(200, $status);
        $record = (new EnrollTokens($this->store))->get(Auth::hashToken($enrollToken));
        self::assertSame($body['client_id'], $record?->usedBy);

        [$status, $body] = $this->post('/api/agent/enroll', array_replace(Fixtures::enroll(), ['enroll_token' => $enrollToken, 'name' => 'abroad']));
        self::assertSame([401, 'unauthorized'], [$status, $body['error']]);
        self::assertStringContainsString('used already', (string) $body['message']);
        self::assertNull($this->clients->byName('abroad'));
    }

    public function testUnknownAndExpiredEnrollTokensAre401(): void
    {
        [$status, $body] = $this->post('/api/agent/enroll', array_replace(Fixtures::enroll(), ['enroll_token' => 'guess']));
        self::assertSame([401, 'unauthorized', 'Unknown enroll token; make one with `farm enroll-token`'], [$status, $body['error'], $body['message']]);

        $token = $this->enrollToken(60);
        $this->clock->advance(60);
        [$status, $body] = $this->post('/api/agent/enroll', array_replace(Fixtures::enroll(), ['enroll_token' => $token]));
        self::assertSame([401, 'This enroll token expired at 2026-12-05T12:01:00Z; make a new one with `farm enroll-token`'], [$status, $body['message']]);
        self::assertSame([], $this->clients->all(true));
    }

    public function testAnEnrollTokenLivesAtLeastOneSecond(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('An enroll token lives at least 1 s, got 0');
        $this->enrollToken(0);
    }

    public function testABadEnrollBodyIs400(): void
    {
        [$status, $body] = $this->post('/api/agent/enroll', array_replace(Fixtures::enroll(), ['name' => 'Attic Laptop']));
        self::assertSame([400, 'bad_request'], [$status, $body['error']]);
    }

    public function testEnrollingAgainUnderTheSameNameReplacesTheToken(): void
    {
        [$id, $oldToken] = $this->enroll();
        $this->clients->setSettings($id, ['paused' => true] + Enrollment::DEFAULT_SETTINGS);
        $this->clients->retire($id, $this->clock->now());

        [$sameId, $newToken] = $this->enroll(['location' => null, 'hostname' => 'NEW-DISK', 'agent_version' => '0.2.0']);
        self::assertSame($id, $sameId);
        $client = $this->getClient($id);
        self::assertSame([null, 'NEW-DISK', '0.2.0', null], [$client->location, $client->info['hostname'], $client->agentVersion, $client->retiredAt]);
        self::assertTrue($client->settings['paused'], 'settings are kept');
        self::assertSame(['client_reenrolled', 'client_enrolled'], $this->eventKinds($id));

        self::assertSame(401, $this->post('/api/agent/heartbeat', Fixtures::heartbeat(), $oldToken)[0]);
        $this->heartbeat($newToken);
    }

    public function testAHeartbeatIsRecorded(): void
    {
        [$id, $token] = $this->enroll();
        $jobs = $this->leasedJobs($id, 3);
        $this->clock->advance(130);

        $reply = $this->heartbeat($token, [
            'held' => [$jobs[0], $jobs[1]],
            'events' => [['time' => '2026-12-05T12:01:59Z', 'level' => 'warn', 'kind' => 'mem_low', 'text' => 'Backing off']],
        ]);

        self::assertSame([
            'server_time' => '2026-12-05T12:02:10Z',
            'settings' => Enrollment::DEFAULT_SETTINGS + ['worker_budget_mb' => 300],
            'commands' => [],
            'agent_target' => null,
        ], $reply);

        $client = $this->getClient($id);
        self::assertSame('2026-12-05T12:02:10Z', Time::format($client->lastSeen ?? throw new \LogicException()));
        self::assertSame('working', $client->lastHeartbeat['state'] ?? null);

        $minute = (new Metrics($this->store))->forClient($id, $this->clock->now());
        self::assertCount(1, $minute);
        self::assertSame(['2026-12-05T12:02:00Z', 87.5, 2100, 0, 2870, 1650, 16, null], [
            Time::format($minute[0]->minute), $minute[0]->cpuPct, $minute[0]->memAvailMb, $minute[0]->swapUsedMb,
            $minute[0]->phpRssMb, $minute[0]->mysqlRssMb, $minute[0]->workers, $minute[0]->games,
        ]);

        $event = (new Events($this->store))->recent(1, $id)[0];
        self::assertSame([EventLevel::Warn, 'mem_low', 'Backing off', '2026-12-05T12:01:59Z'], [$event->level, $event->kind, $event->text, Time::format($event->at)]);

        // Held jobs are extended to now + 5 min; the one not held keeps its lease
        $leases = array_map(static fn($j): ?string => $j->leaseUntil === null ? null : Time::format($j->leaseUntil), (new Jobs($this->store))->byIds($jobs));
        self::assertSame(['2026-12-05T12:07:10Z', '2026-12-05T12:07:10Z', '2026-12-05T12:05:00Z'], $leases);
    }

    public function testHeartbeatDerivesTheLargestBudgetOfTheAllowedProjects(): void
    {
        [$id, $token] = $this->enroll();
        $this->project('nemesis', 300);
        $this->project('robinson', 450);
        $this->project('bomb-busters', 900);
        $this->clients->setSettings($id, ['projects' => ['nemesis', 'robinson']] + Enrollment::DEFAULT_SETTINGS);

        $reply = $this->heartbeat($token);

        self::assertSame(450, $reply['settings']['worker_budget_mb']);
        self::assertSame(['projects' => ['nemesis', 'robinson']] + Enrollment::DEFAULT_SETTINGS, $this->getClient($id)->settings, 'the derived value is not stored');
    }

    public function testAutoUpdateIsSaidOnlyWhenItIsOff(): void
    {
        [$id, $token] = $this->enroll();
        self::assertArrayNotHasKey('auto_update', $this->heartbeat($token)['settings']);

        $this->clients->setSettings($id, ['auto_update' => false] + Enrollment::DEFAULT_SETTINGS);
        self::assertFalse($this->heartbeat($token)['settings']['auto_update']);
    }

    public function testHeartbeatUsesTheDefaultBudgetBeforeAnyProjectIsRegistered(): void
    {
        [, $token] = $this->enroll();

        self::assertSame(300, $this->heartbeat($token)['settings']['worker_budget_mb']);
    }

    public function testTheMinuteKeepsTheLatestHeartbeatAndTheGames(): void
    {
        [$id, $token] = $this->enroll();
        (new Metrics($this->store))->addGames($id, $this->clock->now(), 4);
        $this->heartbeat($token);
        $this->clock->advance(5);
        $this->heartbeat($token, ['metrics' => array_replace(Fixtures::metrics(), ['workers' => 3])]);

        $minute = (new Metrics($this->store))->forClient($id, $this->clock->now());
        self::assertSame([3, 4], [$minute[0]->workers, $minute[0]->games]);
    }

    public function testAHeldJobOfAnotherClientIsNotExtended(): void
    {
        [$id] = $this->enroll();
        [, $otherToken] = $this->enroll(['name' => 'abroad']);
        $jobs = $this->leasedJobs($id, 1);

        $this->heartbeat($otherToken, ['held' => $jobs]);
        self::assertSame('2026-12-05T12:05:00Z', Time::format((new Jobs($this->store))->get($jobs[0])->leaseUntil ?? throw new \LogicException()));
    }

    public function testAHeartbeatFromARetiredClientIs401(): void
    {
        [$id, $token] = $this->enroll();
        $this->clients->retire($id, $this->clock->now());

        [$status, $body] = $this->post('/api/agent/heartbeat', Fixtures::heartbeat(), $token);
        self::assertSame([401, 'unauthorized', 'Client attic-laptop is retired'], [$status, $body['error'], $body['message']]);
        self::assertNull($this->getClient($id)->lastSeen);
    }

    public function testCommandsAreDeliveredOnceAndAgainWhenUnackedAfter60s(): void
    {
        [$id, $token] = $this->enroll();
        $commands = new Commands($this->store);
        $drain = $commands->add($id, 'drain', null, $this->clock->now());
        $cancel = $commands->add($id, 'cancel_jobs', ['jobs' => [5]], $this->clock->now());

        self::assertSame([
            ['id' => $drain, 'kind' => 'drain', 'args' => []],
            ['id' => $cancel, 'kind' => 'cancel_jobs', 'args' => ['jobs' => [5]]],
        ], $this->heartbeat($token)['commands']);
        self::assertSame('2026-12-05T12:00:00Z', Time::format($commands->get($drain)->sentAt ?? throw new \LogicException()));

        // Not again while the ack may still be on its way
        $this->clock->advance(5);
        self::assertSame([], $this->heartbeat($token)['commands']);
        $this->clock->advance(55);
        self::assertSame([], $this->heartbeat($token)['commands'], 'sent exactly 60 s ago');

        // The drain is acked; the cancel isn't, and goes out again after 60 s
        [$status, $body] = $this->post('/api/agent/ack', ['command_ids' => [$drain], 'outcome' => []], $token);
        self::assertSame([200, []], [$status, $body]);
        $this->clock->advance(1);
        self::assertSame([$cancel], array_column($this->heartbeat($token)['commands'], 'id'));
        self::assertSame([], $this->heartbeat($token)['commands']);

        // PHPStan already knows get() found it: the sentAt check above would have thrown
        $acked = $commands->get($drain);
        self::assertSame(['done', '2026-12-05T12:01:00Z'], [$acked->outcome, Time::format($acked->ackedAt ?? throw new \LogicException())]);
    }

    public function testAckRecordsOutcomesAndIgnoresWhatIsntItsOwn(): void
    {
        [$id, $token] = $this->enroll();
        [$otherId] = $this->enroll(['name' => 'abroad']);
        $commands = new Commands($this->store);
        $mine = $commands->add($id, 'restart_mysql', null, $this->clock->now());
        $theirs = $commands->add($otherId, 'drain', null, $this->clock->now());

        [$status] = $this->post('/api/agent/ack', ['command_ids' => [$mine, $theirs, 999], 'outcome' => [$mine => 'failed: mysqld not found']], $token);
        self::assertSame(200, $status);
        self::assertSame('failed: mysqld not found', $commands->get($mine)?->outcome);
        self::assertNull($commands->get($theirs)?->ackedAt);

        // Acking twice changes nothing
        $this->clock->advance(10);
        $this->post('/api/agent/ack', ['command_ids' => [$mine], 'outcome' => []], $token);
        $acked = $commands->get($mine);
        self::assertSame(['failed: mysqld not found', '2026-12-05T12:00:00Z'], [$acked->outcome, Time::format($acked->ackedAt ?? throw new \LogicException())]);

        // An acked command isn't delivered
        self::assertSame([], $this->heartbeat($token)['commands']);

        self::assertSame(401, $this->post('/api/agent/ack', ['command_ids' => [], 'outcome' => []])[0]);
    }

    public function testAgentTarget(): void
    {
        [, $token] = $this->enroll();
        $meta = new Meta($this->store);

        // A target whose release isn't registered is no target
        $meta->set(Heartbeats::TARGET_KEY, '0123456789');
        self::assertNull($this->heartbeat($token)['agent_target']);

        (new Releases($this->store))->add('0123456789', Fixtures::SHA, 1234, $this->clock->now(), 'first');
        self::assertSame(['version' => '0123456789', 'sha256' => Fixtures::SHA], $this->heartbeat($token)['agent_target']);
    }

    public function testCorruptStoredSettingsAre500NotTheAgentsFault(): void
    {
        [$id, $token] = $this->enroll();
        $this->clients->setSettings($id, ['paused' => 'maybe']);

        [$status, $body] = $this->post('/api/agent/heartbeat', Fixtures::heartbeat(), $token);
        self::assertSame([500, 'internal'], [$status, $body['error']]);
    }

    public function testAShutdownGoodbyeReleasesTheLeasesAtOnce(): void
    {
        [$id, $token] = $this->enroll();
        $jobs = $this->leasedJobs($id, 3);
        (new Commands($this->store))->add($id, 'drain', null, $this->clock->now());

        $reply = $this->heartbeat($token, ['state' => 'stopping', 'goodbye' => ['reason' => 'shutdown'], 'held' => $jobs]);
        self::assertSame([], $reply['commands'], 'an agent saying goodbye gets no commands');

        foreach ((new Jobs($this->store))->byIds($jobs) as $job) {
            self::assertSame([JobState::Pending, null, 1], [$job->state, $job->leaseUntil, $job->attempt], "job {$job->id}");
        }
        $status = ClientStatus::of($this->getClient($id), $this->clock->now(), Time::parse('2026-12-05T10:00:00Z'));
        self::assertSame(ClientState::Offline, $status->state);
        $event = (new Events($this->store))->recent(1, $id)[0];
        self::assertSame(['client_stopped', 'attic-laptop stopped; 3 leased jobs back to pending'], [$event->kind, $event->text]);
        self::assertNotContains('client_lost', $this->eventKinds($id));

        // Back: online, and the command it missed is delivered now
        $this->clock->advance(600);
        $reply = $this->heartbeat($token, ['state' => 'idle']);
        self::assertSame(['drain'], array_column($reply['commands'], 'kind'));
        self::assertSame(ClientState::Online, ClientStatus::of($this->getClient($id), $this->clock->now(), Time::parse('2026-12-05T10:00:00Z'))->state);
    }

    public function testAPowerOffGoodbyeReleasesTheLeasesAndSaysUntilWhen(): void
    {
        [$id, $token] = $this->enroll();
        $jobs = $this->leasedJobs($id, 1);

        $this->heartbeat($token, ['state' => 'stopping', 'goodbye' => ['reason' => 'power_off', 'until' => '2026-12-05T22:00:00Z'], 'held' => $jobs]);

        self::assertSame(JobState::Pending, (new Jobs($this->store))->byIds($jobs)[0]->state);
        $event = (new Events($this->store))->recent(1, $id)[0];
        self::assertSame(['client_off', 'attic-laptop is off until 2026-12-05T22:00:00Z; 1 leased jobs back to pending'], [$event->kind, $event->text]);
        self::assertSame(ClientState::Off, ClientStatus::of($this->getClient($id), $this->clock->now(), Time::parse('2026-12-05T10:00:00Z'))->state);
    }

    public function testARestartGoodbyeKeepsAndExtendsTheLeases(): void
    {
        [$id, $token] = $this->enroll();
        $jobs = $this->leasedJobs($id, 2);
        $up = Time::parse('2026-12-05T10:00:00Z');
        $this->clock->advance(60);

        $reply = $this->heartbeat($token, ['state' => 'stopping', 'goodbye' => ['reason' => 'restart'], 'held' => $jobs]);
        self::assertSame([], $reply['commands']);
        foreach ((new Jobs($this->store))->byIds($jobs) as $job) {
            self::assertSame([JobState::Leased, '2026-12-05T12:06:00Z'], [$job->state, Time::format($job->leaseUntil ?? throw new \LogicException())]);
        }
        self::assertSame('2026-12-05T12:03:00Z', $this->getClient($id)->lastHeartbeat['restarting_until'] ?? null);
        self::assertSame('client_restarting', (new Events($this->store))->recent(1, $id)[0]->kind);

        $this->clock->advance(120);
        $status = ClientStatus::of($this->getClient($id), $this->clock->now(), $up);
        self::assertSame([ClientState::Online, true], [$status->state, $status->restarting]);

        // Back within the window: a plain online client, the window gone with the old body
        $this->clock->advance(-30);
        $this->heartbeat($token, ['state' => 'idle']);
        self::assertArrayNotHasKey('restarting_until', $this->getClient($id)->lastHeartbeat ?? []);
        $status = ClientStatus::of($this->getClient($id), $this->clock->now(), $up);
        self::assertSame([ClientState::Online, false], [$status->state, $status->restarting]);
    }

    public function testARestartGoodbyeWithoutAReturnEndsLost(): void
    {
        [$id, $token] = $this->enroll();
        $this->heartbeat($token, ['state' => 'stopping', 'goodbye' => ['reason' => 'restart']]);

        $this->clock->advance(121);
        $status = ClientStatus::of($this->getClient($id), $this->clock->now(), Time::parse('2026-12-05T10:00:00Z'));
        self::assertSame([ClientState::Lost, false], [$status->state, $status->restarting]);
    }

    public function testAStartReportsTheComputerAgain(): void
    {
        [$id, $token] = $this->enroll(['mysql_version' => null]);
        self::assertNull($this->getClient($id)->info['mysql_version']);

        // MySQL was installed after enroll
        $this->heartbeat($token, ['info' => Fixtures::info()]);
        self::assertSame(Fixtures::info(), $this->getClient($id)->info);
        self::assertArrayNotHasKey('info', $this->getClient($id)->lastHeartbeat ?? []);

        $this->heartbeat($token);
        self::assertSame(Fixtures::info(), $this->getClient($id)->info, 'later heartbeats leave it alone');
    }
}
