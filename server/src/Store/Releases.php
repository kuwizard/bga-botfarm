<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Release;

/** `releases`: agent releases (§7.7). Publishing them is E7's; B3 reads the target's sha256. */
final class Releases
{
    public function __construct(private readonly Store $store)
    {
    }

    public function add(string $version, string $sha256, int $bytes, \DateTimeImmutable $at, ?string $note = null): void
    {
        $this->store->execute(
            'INSERT INTO releases (version, sha256, bytes, created_at, note) VALUES (?, ?, ?, ?, ?)',
            [$version, $sha256, $bytes, Time::format($at), $note],
        );
    }

    public function get(string $version): ?Release
    {
        $row = $this->store->one('SELECT * FROM releases WHERE version = ?', [$version]);

        return $row === null ? null : Release::fromRow($row);
    }
}
