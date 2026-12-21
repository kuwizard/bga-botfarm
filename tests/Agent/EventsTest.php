<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Events;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\Event;
use Botfarm\Common\Protocol\EventLevel;
use PHPUnit\Framework\TestCase;

final class EventsTest extends TestCase
{
    public function testOnlyWarningsAndErrorsBecomeEvents(): void
    {
        $log = new Log(null, new FrozenClock('2026-12-06T10:00:00Z'), \Botfarm\Common\LogLevel::Debug);
        $events = new Events();
        $events->listenTo($log);

        $log->debug('d', 'debug');
        $log->info('i', 'info');
        $log->warn('mysql_slow', 'slow');
        $log->error('mysql_down', 'down');

        $pending = $events->pending();
        self::assertSame(['mysql_slow', 'mysql_down'], array_column(array_map(fn(Event $e) => $e->toArray(), $pending), 'kind'));
        self::assertSame(EventLevel::Error, $pending[1]->level);
        self::assertSame('2026-12-06T10:00:00Z', $pending[0]->time);
    }

    public function testSentEventsAreDropped(): void
    {
        $events = new Events();
        foreach (['a', 'b', 'c'] as $kind) {
            $events->add(new Event('2026-12-06T10:00:00Z', EventLevel::Info, $kind, $kind));
        }
        $events->sent(2);

        self::assertSame(['c'], array_map(fn(Event $e) => $e->kind, $events->pending()));
    }

    public function testTheOldestAreDroppedBeyondTheCap(): void
    {
        $events = new Events();
        for ($i = 1; $i <= Events::MAX + 5; $i++) {
            $events->add(new Event('2026-12-06T10:00:00Z', EventLevel::Warn, "k{$i}", 'x'));
        }

        self::assertCount(Events::MAX, $events->pending());
        self::assertSame('k6', $events->pending()[0]->kind);
    }

    public function testABadByteCannotStopTheHeartbeat(): void
    {
        $events = new Events();
        $events->add(new Event('2026-12-06T10:00:00Z', EventLevel::Info, 'diagnostics', substr('php é', 0, 5)));

        self::assertSame('php ?', $events->pending()[0]->text);
    }
}
