<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** The reply to an enroll (§4.3): the token is shown once and stored hashed. Lenient. */
final readonly class EnrollResponse implements Dto
{
    public function __construct(
        public int $clientId,
        public string $token,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'enroll_reply', ['client_id', 'token'], strict: false);

        return new static($r->int('client_id', min: 1), $r->string('token'));
    }

    public function toArray(): array
    {
        return ['client_id' => $this->clientId, 'token' => $this->token];
    }
}
