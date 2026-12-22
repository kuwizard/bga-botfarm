<?php

declare(strict_types=1);

namespace Botfarm\Server\Notify;

/** What Pavel is alerted about (F5). Each but {@see NewCluster} is the kind of the event it comes from. */
enum AlertKind: string
{
    case ClientLost = 'client_lost';
    case ClientBack = 'client_back';
    case MemoryKill = 'memory_kill';
    case MemoryPaused = 'memory_paused';
    case PreviousBootOom = 'previous_boot_oom';
    case Rollback = 'rollback';
    case RunFinished = 'run_finished';
    case NewCluster = 'new_cluster';
    case ClusterRegressed = 'cluster_regressed';

    /** The notification's title. */
    public function title(): string
    {
        return match ($this) {
            self::ClientLost => 'Client lost',
            self::ClientBack => 'Client back',
            self::MemoryKill => 'Worker killed: out of memory',
            self::MemoryPaused => 'Agent paused itself',
            self::PreviousBootOom => 'Out of memory before the last boot',
            self::Rollback => 'Agent update rolled back',
            self::RunFinished => 'Run finished',
            self::NewCluster => 'New failure cluster',
            self::ClusterRegressed => 'A fixed failure is back',
        };
    }

    /** When it is sent, for `farm alerts`. */
    public function description(): string
    {
        return match ($this) {
            self::ClientLost => 'a client has been silent for over 2 min',
            self::ClientBack => 'a client reported lost is back',
            self::MemoryKill => 'the memory guard killed a worker',
            self::MemoryPaused => 'an agent paused itself after 3 memory kills in 10 min',
            self::PreviousBootOom => "a client's previous boot ran out of memory",
            self::Rollback => 'an agent update kept failing and was rolled back',
            self::RunFinished => 'every game of a run is finished (not when you stop it)',
            self::NewCluster => 'failures of a kind not seen before',
            self::ClusterRegressed => 'a cluster marked fixed failed again on code that has the fix',
        };
    }

    /** @return non-empty-list<self> sent as soon as their event is written; the others follow rules of their own */
    public static function fromEvents(): array
    {
        return [self::MemoryKill, self::MemoryPaused, self::PreviousBootOom, self::Rollback, self::RunFinished, self::ClusterRegressed];
    }
}
