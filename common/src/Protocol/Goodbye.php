<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A heartbeat's `goodbye` (§4.3): present exactly when `state` is `stopping`. Strict. */
final readonly class Goodbye implements Dto
{
    public function __construct(public GoodbyeReason $reason)
    {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'goodbye', ['reason'], strict: true);

        return new static($r->enum('reason', GoodbyeReason::class));
    }

    public function toArray(): array
    {
        return ['reason' => $this->reason->value];
    }
}
