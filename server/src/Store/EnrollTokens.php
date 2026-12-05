<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\EnrollToken;

/** `enroll_tokens`: one-time tokens a new client enrolls with (§4.3), stored hashed. */
final class EnrollTokens
{
    public function __construct(private readonly Store $store)
    {
    }

    public function add(string $tokenHash, \DateTimeImmutable $createdAt, \DateTimeImmutable $expiresAt): void
    {
        $this->store->execute(
            'INSERT INTO enroll_tokens (token_hash, created_at, expires_at) VALUES (?, ?, ?)',
            [$tokenHash, Time::format($createdAt), Time::format($expiresAt)],
        );
    }

    public function get(string $tokenHash): ?EnrollToken
    {
        $row = $this->store->one('SELECT * FROM enroll_tokens WHERE token_hash = ?', [$tokenHash]);

        return $row === null ? null : EnrollToken::fromRow($row);
    }

    /** @return int 1 when used now; 0 when unknown, already used, or expired at `$at` */
    public function use(string $tokenHash, int $clientId, \DateTimeImmutable $at): int
    {
        return $this->store->execute(
            'UPDATE enroll_tokens SET used_by = ? WHERE token_hash = ? AND used_by IS NULL AND expires_at > ?',
            [$clientId, $tokenHash, Time::format($at)],
        );
    }
}
