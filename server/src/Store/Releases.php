<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Release;

/**
 * `releases`: agent releases (§7.7), registered by {@see \Botfarm\Server\Releases\Publisher}.
 *
 * People see them numbered in the order they were first published ({@see label()}): the code ids alone
 * don't say which is newer. The number is the row's place, so no row may ever be deleted.
 */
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

    /** Registers a release, or updates the row of one whose file was lost and built again: it keeps its place. */
    public function put(string $version, string $sha256, int $bytes, \DateTimeImmutable $at, ?string $note = null): void
    {
        if ($this->get($version) === null) {
            $this->add($version, $sha256, $bytes, $at, $note);

            return;
        }
        $this->store->execute('UPDATE releases SET sha256 = ?, bytes = ?, note = ? WHERE version = ?', [$sha256, $bytes, $note, $version]);
    }

    /** `v4 (0123456789)`; the version alone when it was never published (an agent run from a checkout). */
    public function label(string $version): string
    {
        $row = $this->store->one(
            'SELECT n FROM (SELECT version, ROW_NUMBER() OVER (ORDER BY created_at, rowid) AS n FROM releases) WHERE version = ?',
            [$version],
        );

        return $row === null ? $version : 'v' . (new Row($row, 'releases'))->int('n') . " ({$version})";
    }

    public function get(string $version): ?Release
    {
        $row = $this->store->one('SELECT * FROM releases WHERE version = ?', [$version]);

        return $row === null ? null : Release::fromRow($row);
    }
}
