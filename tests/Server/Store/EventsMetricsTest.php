<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Metrics;

final class EventsMetricsTest extends StoreTestCase
{
    public function testEvents(): void
    {
        $client = $this->client();
        $run = $this->newRun();
        $events = new Events($this->store);
        $old = $events->add(null, null, EventLevel::Info, 'server_start', 'Started', $this->clock->now());
        $this->clock->advance(60);
        $lost = $events->add($client, null, EventLevel::Warn, 'client_lost', 'attic-laptop lost', $this->clock->now());
        $done = $events->add(null, $run, EventLevel::Info, 'run_done', 'Done', $this->clock->now());
        $both = $events->add($client, $run, EventLevel::Error, 'worker_crash', 'Worker died', $this->clock->now());

        self::assertSame([$both, $done, $lost, $old], array_map(fn($e) => $e->id, $events->recent(10)));
        self::assertSame([$both, $done], array_map(fn($e) => $e->id, $events->recent(2)));
        self::assertSame([$both, $lost], array_map(fn($e) => $e->id, $events->recent(10, $client)));
        $warnings = array_filter($events->recent(10), static fn($e): bool => $e->level === EventLevel::Warn);
        self::assertEquals(array_values($warnings), $events->recent(10, levels: [EventLevel::Warn]));
        self::assertNotEmpty($warnings);
        self::assertSame([$both, $done], array_map(fn($e) => $e->id, $events->recent(10, runId: $run)));
        self::assertSame([$both], array_map(fn($e) => $e->id, $events->recent(10, $client, $run)));

        $event = $events->recent(1)[0];
        self::assertSame([$client, $run, EventLevel::Error, 'worker_crash', 'Worker died', '2026-12-05T12:01:00Z'], [
            $event->clientId, $event->runId, $event->level, $event->kind, $event->text, Time::format($event->at),
        ]);

        self::assertSame(1, $events->pruneBefore($this->clock->now()));
        self::assertSame([$both, $done, $lost], array_map(fn($e) => $e->id, $events->recent(10)));
    }

    public function testBetweenAndMaxId(): void
    {
        $events = new Events($this->store);
        self::assertSame(0, $events->maxId());
        foreach (['a', 'b', 'c', 'a', 'b'] as $kind) {
            $events->add(null, null, EventLevel::Info, $kind, 'x', $this->clock->now());
        }

        self::assertSame(5, $events->maxId());
        self::assertSame([2, 4], array_map(fn($e) => $e->id, $events->between(1, 4, ['a', 'b'])));
        self::assertSame([], $events->between(5, 5, ['a', 'b']));
    }

    public function testLastOfKinds(): void
    {
        $client = $this->client();
        $other = $this->client('other');
        $events = new Events($this->store);
        $events->add($client, null, EventLevel::Warn, 'client_lost', 'lost', $this->clock->now());
        $back = $events->add($client, null, EventLevel::Info, 'client_back', 'back', $this->clock->now());
        $events->add($client, null, EventLevel::Info, 'worker_crash', 'crash', $this->clock->now());
        $events->add($other, null, EventLevel::Warn, 'client_lost', 'lost', $this->clock->now());

        self::assertSame($back, $events->lastOfKinds($client, ['client_lost', 'client_back'])?->id);
        self::assertSame('lost', $events->lastOfKinds($client, ['client_lost'])?->text);
        self::assertNull($events->lastOfKinds($other, ['client_back']));
    }

    public function testMinute(): void
    {
        self::assertSame('2026-12-05T12:01:00Z', Metrics::minute(Time::parse('2026-12-05T12:01:59Z')));
    }

    public function testMetricsRollup(): void
    {
        $client = $this->client();
        $metrics = new Metrics($this->store);
        $this->clock->set('2026-12-05T12:00:05Z');
        $metrics->record($client, $this->clock->now(), null, 4000, 0, 300, null, 2);
        $metrics->addGames($client, $this->clock->now(), 2);
        $this->clock->advance(5);
        // The latest heartbeat of the minute wins; games keep adding up
        $metrics->record($client, $this->clock->now(), 55.5, 3900, 10, 320, 1600, 4);
        $metrics->addGames($client, $this->clock->now(), 3);
        // A minute that only had results
        $metrics->addGames($client, Time::parse('2026-12-05T12:01:30Z'), 1);

        $rows = $metrics->forClient($client, Time::parse('2026-12-05T12:00:59Z'));
        self::assertCount(2, $rows);
        self::assertSame([$client, '2026-12-05T12:00:00Z', 55.5, 3900, 10, 320, 1600, 4, 5], [
            $rows[0]->clientId, Time::format($rows[0]->minute), $rows[0]->cpuPct, $rows[0]->memAvailMb, $rows[0]->swapUsedMb,
            $rows[0]->phpRssMb, $rows[0]->mysqlRssMb, $rows[0]->workers, $rows[0]->games,
        ]);
        self::assertSame(['2026-12-05T12:01:00Z', null, null, 1], [Time::format($rows[1]->minute), $rows[1]->cpuPct, $rows[1]->workers, $rows[1]->games]);
        self::assertCount(1, $metrics->forClient($client, Time::parse('2026-12-05T12:01:00Z')));

        // A heartbeat after the results doesn't lose the games count
        $metrics->record($client, Time::parse('2026-12-05T12:01:40Z'), 1.0, 1, 1, 1, 1, 1);
        self::assertSame(1, $metrics->forClient($client, Time::parse('2026-12-05T12:01:00Z'))[0]->games);

        self::assertSame(1, $metrics->pruneBefore(Time::parse('2026-12-05T12:01:30Z')));
        self::assertCount(1, $metrics->forClient($client, Time::parse('2026-01-01T00:00:00Z')));
    }
}
