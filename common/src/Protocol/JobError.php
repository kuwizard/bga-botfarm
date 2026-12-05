<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** Why a job has no game result (§4.3). Strict. */
final readonly class JobError implements Dto
{
    public function __construct(
        public ErrorKind $kind,
        public string $text,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'error', ['kind', 'text'], strict: true);

        return new static($r->enum('kind', ErrorKind::class), $r->string('text'));
    }

    public function toArray(): array
    {
        return ['kind' => $this->kind->value, 'text' => $this->text];
    }
}
