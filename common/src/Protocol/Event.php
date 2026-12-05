<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A heartbeat event: a warning or an error the agent logged, or a notice (§4.3). Strict. */
final readonly class Event implements Dto
{
    public function __construct(
        public string $time,
        public EventLevel $level,
        public string $kind,
        public string $text,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'event', ['time', 'level', 'kind', 'text'], strict: true);

        return new static($r->time('time'), $r->enum('level', EventLevel::class), $r->string('kind'), $r->string('text'));
    }

    public function toArray(): array
    {
        return ['time' => $this->time, 'level' => $this->level->value, 'kind' => $this->kind, 'text' => $this->text];
    }
}
