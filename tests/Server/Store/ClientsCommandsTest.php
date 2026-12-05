<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;

final class ClientsCommandsTest extends StoreTestCase
{
    public function testClients(): void
    {
        $clients = new Clients($this->store);
        $id = $clients->add('attic-laptop', 'attic', 'hash1', ['os' => 'linux', 'wsl' => true], [], $this->clock->now());
        $mac = $clients->add('mac', null, 'hash2', [], ['paused' => true], $this->clock->now());

        $client = $clients->get($id);
        self::assertNotNull($client);
        self::assertSame(['attic-laptop', 'attic', 'hash1', ['os' => 'linux', 'wsl' => true], [], null, null, null, null], [
            $client->name, $client->location, $client->tokenHash, $client->info, $client->settings, $client->agentVersion,
            $client->lastSeen, $client->lastHeartbeat, $client->retiredAt,
        ]);
        self::assertSame('2026-12-05T12:00:00Z', Time::format($client->enrolledAt));

        $clients->setInfo($id, ['os' => 'linux', 'cpus' => 8], '0.2.0');
        $clients->setSettings($id, ['max_workers' => 4]);
        $this->clock->advance(5);
        $clients->recordHeartbeat($id, $this->clock->now(), ['state' => 'idle'], '0.2.1');
        $clients->setToken($id, 'hash3');

        $client = $clients->byName('attic-laptop');
        self::assertNotNull($client);
        self::assertSame([['os' => 'linux', 'cpus' => 8], ['max_workers' => 4], '0.2.1', ['state' => 'idle'], 'hash3'], [
            $client->info, $client->settings, $client->agentVersion, $client->lastHeartbeat, $client->tokenHash,
        ]);
        self::assertSame('2026-12-05T12:00:05Z', Time::format($client->lastSeen ?? $this->clock->now()->modify('-1 day')));
        self::assertSame($mac, $clients->byTokenHash('hash2')?->id);
        self::assertNull($clients->byTokenHash('hash1'));

        $clients->retire($mac, $this->clock->now());
        self::assertSame(['attic-laptop'], array_map(fn($c) => $c->name, $clients->all()));
        self::assertSame(['attic-laptop', 'mac'], array_map(fn($c) => $c->name, $clients->all(true)));
        self::assertNotNull($clients->byTokenHash('hash2')?->retiredAt);
        $clients->retire($mac, null);
        self::assertNull($clients->get($mac)?->retiredAt);

        self::assertNull($clients->get(999));
        self::assertNull($clients->byName('nope'));
    }

    public function testCommands(): void
    {
        $laptop = $this->client('attic-laptop');
        $mac = $this->client('mac');
        $commands = new Commands($this->store);
        $drain = $commands->add($laptop, 'drain', null, $this->clock->now());
        $cancel = $commands->add($laptop, 'cancel_jobs', ['jobs' => [1, 2]], $this->clock->now());
        $commands->add($mac, 'flush_spool', [], $this->clock->now());

        $command = $commands->get($cancel);
        self::assertNotNull($command);
        self::assertSame([$laptop, 'cancel_jobs', ['jobs' => [1, 2]], null, null, null], [
            $command->clientId, $command->kind, $command->args, $command->sentAt, $command->ackedAt, $command->outcome,
        ]);
        self::assertSame('2026-12-05T12:00:00Z', Time::format($command->createdAt));
        self::assertSame('{}', $this->store->value("SELECT args FROM commands WHERE kind = 'flush_spool'"));

        self::assertSame([$drain, $cancel], array_map(fn($c) => $c->id, $commands->due($laptop, $this->clock->now())));
        self::assertSame(2, $commands->markSent([$drain, $cancel], $this->clock->now()));
        self::assertSame(0, $commands->markSent([], $this->clock->now()));
        // Sent and not yet due again
        self::assertSame([], $commands->due($laptop, $this->clock->now()));
        $this->clock->advance(61);
        self::assertSame([$drain, $cancel], array_map(fn($c) => $c->id, $commands->due($laptop, $this->clock->now()->modify('-60 seconds'))));

        self::assertSame(1, $commands->ack($laptop, $drain, 'done', $this->clock->now()));
        self::assertSame(0, $commands->ack($laptop, $drain, 'done', $this->clock->now()), 'already acked');
        self::assertSame(0, $commands->ack($mac, $cancel, 'done', $this->clock->now()), "another client's");
        self::assertSame([$cancel], array_map(fn($c) => $c->id, $commands->due($laptop, $this->clock->now())));
        $acked = $commands->get($drain);
        self::assertSame(['done', '2026-12-05T12:01:01Z'], [$acked?->outcome, $acked?->ackedAt === null ? null : Time::format($acked->ackedAt)]);
        self::assertNotNull($acked?->sentAt);

        self::assertSame([$cancel, $drain], array_map(fn($c) => $c->id, $commands->recent($laptop, 10)));
        self::assertSame([$cancel], array_map(fn($c) => $c->id, $commands->recent($laptop, 1)));
        self::assertNull($commands->get(999));
    }
}
