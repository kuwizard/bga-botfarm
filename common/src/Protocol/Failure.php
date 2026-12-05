<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A structured game failure, built by the kit from the failing test (§4.6). Strict. Every key is
 * always present; `class` is null for a failure with no exception (a timeout, a stuck game),
 * `frame` when no trace frame is inside the game's code, `check` when the game has no rule id
 * for it, `move` and `args` when it failed before the first move.
 */
final readonly class Failure implements Dto
{
    /**
     * @param list<string> $movesTail the last moves, oldest first
     * @param ?array<string, mixed> $args the args the last move was picked from
     * @param list<string> $trace the last requests' traces
     */
    public function __construct(
        public FailureKind $kind,
        public ?string $class,
        public string $message,
        public ?string $frame,
        public ?string $check,
        public ?int $move,
        public array $movesTail,
        public ?array $args,
        public array $trace,
        public string $text,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'failure', [
            'kind', 'class', 'message', 'frame', 'check', 'move', 'moves_tail', 'args', 'trace', 'text',
        ], strict: true);

        return new static(
            $r->enum('kind', FailureKind::class),
            $r->stringOrNull('class'),
            $r->string('message'),
            $r->stringOrNull('frame'),
            $r->stringOrNull('check'),
            $r->intOrNull('move', min: 0),
            $r->stringList('moves_tail'),
            $r->objectOrNull('args'),
            $r->stringList('trace'),
            $r->string('text'),
        );
    }

    public function toArray(): array
    {
        return [
            'kind' => $this->kind->value,
            'class' => $this->class,
            'message' => $this->message,
            'frame' => $this->frame,
            'check' => $this->check,
            'move' => $this->move,
            'moves_tail' => $this->movesTail,
            'args' => $this->args,
            'trace' => $this->trace,
            'text' => $this->text,
        ];
    }
}
