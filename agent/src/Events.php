<?php

declare(strict_types=1);

namespace Botfarm\Agent;

use Botfarm\Common\Log;
use Botfarm\Common\Protocol\Event;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;

/**
 * The events a heartbeat carries (PLAN.md §4.3): every warning and error the agent logs, kept until
 * a heartbeat has been accepted. If the server is away they pile up to {@see MAX}, oldest dropped.
 */
final class Events
{
    public const int MAX = 200;

    /** @var list<Event> */
    private array $pending = [];

    public function listenTo(Log $log): void
    {
        $log->onRecord(function (array $record): void {
            // Info lines stay in the log; a notice for the dashboard is added with add()
            $level = EventLevel::tryFrom($record['level']);
            if ($level === EventLevel::Warn || $level === EventLevel::Error) {
                $this->add(new Event($record['time'], $level, $record['kind'], $record['text']));
            }
        });
    }

    /** The text may be a command's output cut anywhere: one bad byte would make every heartbeat unencodable. */
    public function add(Event $event): void
    {
        $this->pending[] = new Event($event->time, $event->level, $event->kind, mb_scrub($event->text, 'UTF-8'));
        if (count($this->pending) > self::MAX) {
            $this->pending = array_slice($this->pending, -self::MAX);
        }
    }

    /** @return list<Event> */
    public function pending(): array
    {
        return $this->pending;
    }

    /** The server took the first `$count` events. */
    public function sent(int $count): void
    {
        $this->pending = array_slice($this->pending, $count);
    }
}
