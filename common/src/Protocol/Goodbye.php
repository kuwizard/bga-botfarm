<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A heartbeat's `goodbye` (§4.3): present exactly when `state` is `stopping`. Strict; `until`, when the
 * computer's clock starts it again, comes with `power_off` and only with it.
 */
final readonly class Goodbye implements Dto
{
    public function __construct(public GoodbyeReason $reason, public ?string $until = null)
    {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'goodbye', ['reason', 'until'], strict: true);
        $reason = $r->enum('reason', GoodbyeReason::class);
        $until = $r->timeOrNull('until', optional: true);
        if (($reason === GoodbyeReason::PowerOff) !== ($until !== null)) {
            throw new ProtocolException($until === null
                ? "{$r->path('until')}: missing; a power_off goodbye says when the computer is back"
                : "{$r->path('until')}: only with reason power_off, got reason {$reason->value}");
        }

        return new static($reason, $until);
    }

    public function toArray(): array
    {
        return ['reason' => $this->reason->value] + ($this->until === null ? [] : ['until' => $this->until]);
    }
}
