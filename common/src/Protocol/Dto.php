<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A body or a part of one from PROTOCOL.md §4.2–§4.3.
 *
 * Strict DTOs (the bodies agents send, and the kit's lines) reject unknown keys, so a bad agent
 * fails loudly instead of corrupting the DB. Lenient DTOs (the server's replies) ignore unknown
 * keys, so an agent one version behind keeps working until it updates itself. Each class says
 * which it is. Both check every known field's type.
 *
 * `toArray()` gives the wire form: optional keys that are null are left out, so
 * `fromArray($x->toArray())` equals `$x`.
 */
interface Dto
{
    /** @throws ProtocolException */
    public static function fromArray(mixed $data, ?string $path = null): static;

    /** @return array<string, mixed> */
    public function toArray(): array;
}
