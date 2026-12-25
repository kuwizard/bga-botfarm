<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * `POST /api/agent/heartbeat`, every 5 s, and once more when the agent stops: the goodbye, with
 * `state: stopping` and a `goodbye` (§4.3). Strict; `goodbye` comes with `stopping` and only with it.
 */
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
        public ?Goodbye $goodbye = null,
        public ?float $ratePerMin = null,
        /** From each agent start until one heartbeat is accepted */
        public ?ClientInfo $info = null,
        /** The agent's clock when it sent this, for `botfarm-server doctor` (H1); older agents leave it out */
        public ?string $time = null,
        /** H7: people logged in on the computer; left out where it can't switch itself off, and when it isn't known */
        public ?int $logins = null,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'heartbeat', [
            'agent_version', 'state', 'goodbye', 'metrics', 'held', 'running', 'projects_ready', 'events', 'spooled', 'rate_per_min', 'info', 'time', 'logins',
        ], strict: true);
        $state = $r->enum('state', AgentState::class);
        $goodbye = $r->dtoOrNull('goodbye', Goodbye::class, optional: true);
        if (($state === AgentState::Stopping) !== ($goodbye !== null)) {
            throw new ProtocolException($goodbye === null
                ? "{$r->path('goodbye')}: missing; a heartbeat with state stopping is the goodbye and says why"
                : "{$r->path('goodbye')}: only with state stopping, got state {$state->value}");
        }

        $rate = $r->floatOrNull('rate_per_min', optional: true);
        if ($rate !== null && $rate < 0) {
            throw new ProtocolException("{$r->path('rate_per_min')}: expected a non-negative number");
        }

        return new static(
            $r->string('agent_version'),
            $state,
            $r->dto('metrics', Metrics::class),
            $r->intList('held', min: 1),
            $r->dtoList('running', RunningJob::class),
            $r->dtoList('projects_ready', ProjectCode::class),
            $r->dtoList('events', Event::class),
            $r->int('spooled', min: 0),
            $goodbye,
            $rate,
            $r->dtoOrNull('info', ClientInfo::class, optional: true),
            $r->timeOrNull('time', optional: true),
            $r->intOrNull('logins', optional: true, min: 0),
        );
    }

    public function toArray(): array
    {
        $array = [
            'agent_version' => $this->agentVersion,
            'state' => $this->state->value,
            'metrics' => $this->metrics->toArray(),
            'held' => $this->held,
            'running' => array_map(fn(RunningJob $j) => $j->toArray(), $this->running),
            'projects_ready' => array_map(fn(ProjectCode $p) => $p->toArray(), $this->projectsReady),
            'events' => array_map(fn(Event $e) => $e->toArray(), $this->events),
            'spooled' => $this->spooled,
        ];
        if ($this->ratePerMin !== null) {
            $array['rate_per_min'] = $this->ratePerMin;
        }
        if ($this->info !== null) {
            $array['info'] = $this->info->toArray();
        }
        if ($this->time !== null) {
            $array['time'] = $this->time;
        }
        if ($this->logins !== null) {
            $array['logins'] = $this->logins;
        }
        if ($this->goodbye !== null) {
            $array['goodbye'] = $this->goodbye->toArray();
        }

        return $array;
    }
}
