<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** The reply to a heartbeat (§4.3). Lenient. */
final readonly class HeartbeatResponse implements Dto
{
    /** @param list<Command> $commands */
    public function __construct(
        public string $serverTime,
        public ClientSettings $settings,
        public array $commands,
        public ?AgentTarget $agentTarget,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'heartbeat_reply', ['server_time', 'settings', 'commands', 'agent_target'], strict: false);

        return new static(
            $r->time('server_time'),
            $r->dto('settings', ClientSettings::class),
            $r->dtoList('commands', Command::class),
            $r->dtoOrNull('agent_target', AgentTarget::class),
        );
    }

    public function toArray(): array
    {
        return [
            'server_time' => $this->serverTime,
            'settings' => $this->settings->toArray(),
            'commands' => array_map(fn(Command $c) => $c->toArray(), $this->commands),
            'agent_target' => $this->agentTarget?->toArray(),
        ];
    }
}
