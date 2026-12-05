<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** The agent release the server wants a client on (§4.3, §7.7). Lenient. */
final readonly class AgentTarget implements Dto
{
    public function __construct(
        public string $version,
        public string $sha256,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'agent_target', ['version', 'sha256'], strict: false);

        return new static($r->string('version'), $r->string('sha256', Patterns::SHA256));
    }

    public function toArray(): array
    {
        return ['version' => $this->version, 'sha256' => $this->sha256];
    }
}
