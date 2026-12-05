<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A result the server refused, and why (§4.3). Lenient. */
final readonly class RejectedResult implements Dto
{
    public function __construct(
        public int $job,
        public string $reason,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'rejected', ['job', 'reason'], strict: false);

        return new static($r->int('job'), $r->string('reason'));
    }

    public function toArray(): array
    {
        return ['job' => $this->job, 'reason' => $this->reason];
    }
}
