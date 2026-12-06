<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

/** What one tick of the {@see Ticker} did: logged when not empty, and read by the tests. */
final readonly class TickReport
{
    /**
     * @param list<int> $expired jobs whose lease ran out
     * @param array<string, string> $finished run id → its new status (done, stopped)
     * @param list<string> $lost clients just declared lost
     * @param list<string> $back clients back after being lost
     * @param ?array{metrics: int, events: int} $pruned rows deleted, when this tick pruned
     * @param int $exported results appended to a game repo's `runs.jsonl` (C4)
     */
    public function __construct(
        public bool $woke,
        public array $expired,
        public array $finished,
        public array $lost,
        public array $back,
        public ?array $pruned,
        public ?int $caffeinatePid,
        public int $exported = 0,
    ) {
    }

    /** Whether anything worth a log line happened (holding caffeinate is a state, not an event). */
    public function isEmpty(): bool
    {
        return !$this->woke && $this->expired === [] && $this->finished === [] && $this->lost === [] && $this->back === [] && $this->exported === 0
            && ($this->pruned === null || $this->pruned === ['metrics' => 0, 'events' => 0]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'woke' => $this->woke,
            'expired' => $this->expired,
            'finished' => $this->finished,
            'lost' => $this->lost,
            'back' => $this->back,
            'pruned' => $this->pruned,
            'caffeinate_pid' => $this->caffeinatePid,
            'exported' => $this->exported,
        ];
    }
}
