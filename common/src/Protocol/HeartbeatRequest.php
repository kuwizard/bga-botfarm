<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** `POST /api/agent/heartbeat`, every 5 s (§4.3). Strict. */
final readonly class HeartbeatRequest implements Dto
{
    /**
     * @param list<int> $held job ids queued or running on the client
     * @param list<RunningJob> $running
     * @param list<ProjectCode> $projectsReady
     * @param list<Event> $events
     */
    public function __construct(
        public string $agentVersion,
        public AgentState $state,
        public Metrics $metrics,
        public array $held,
        public array $running,
        public array $projectsReady,
        public array $events,
        public int $spooled,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'heartbeat', [
            'agent_version', 'state', 'metrics', 'held', 'running', 'projects_ready', 'events', 'spooled',
        ], strict: true);

        return new static(
            $r->string('agent_version'),
            $r->enum('state', AgentState::class),
            $r->dto('metrics', Metrics::class),
            $r->intList('held', min: 1),
            $r->dtoList('running', RunningJob::class),
            $r->dtoList('projects_ready', ProjectCode::class),
            $r->dtoList('events', Event::class),
            $r->int('spooled', min: 0),
        );
    }

    public function toArray(): array
    {
        return [
            'agent_version' => $this->agentVersion,
            'state' => $this->state->value,
            'metrics' => $this->metrics->toArray(),
            'held' => $this->held,
            'running' => array_map(fn(RunningJob $j) => $j->toArray(), $this->running),
            'projects_ready' => array_map(fn(ProjectCode $p) => $p->toArray(), $this->projectsReady),
            'events' => array_map(fn(Event $e) => $e->toArray(), $this->events),
            'spooled' => $this->spooled,
        ];
    }
}
