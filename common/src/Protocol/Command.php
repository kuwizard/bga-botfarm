<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A command for the agent (§4.3). Lenient, and so is its `kind`: it stays text, so a kind added on
 * a newer server doesn't break an older agent's whole heartbeat reply. The agent acks a kind it
 * doesn't know as `failed: …` ({@see knownKind()} is null).
 */
final readonly class Command implements Dto
{
    /** @param array<string, mixed> $args */
    public function __construct(
        public int $id,
        public string $kind,
        public array $args = [],
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'command', ['id', 'kind', 'args'], strict: false);

        return new static($r->int('id', min: 1), $r->string('kind'), $r->objectOrNull('args', optional: true) ?? []);
    }

    public function knownKind(): ?CommandKind
    {
        return CommandKind::tryFrom($this->kind);
    }

    public function toArray(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind, 'args' => $this->args];
    }
}
