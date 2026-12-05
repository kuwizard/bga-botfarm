<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** The body of every 4xx/5xx reply (§4.3). Lenient. */
final readonly class ErrorResponse implements Dto
{
    public function __construct(
        public string $error,
        public string $message,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'error_reply', ['error', 'message'], strict: false);

        return new static($r->string('error'), $r->string('message'));
    }

    public function toArray(): array
    {
        return ['error' => $this->error, 'message' => $this->message];
    }
}
