<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Code;
use Botfarm\Server\Store\Record\Vendor;

/** `codes` and the `vendors` tarballs they point at (D-BF-6). */
final class Codes
{
    public function __construct(private readonly Store $store)
    {
    }

    public function add(int $projectId, string $code, string $commitSha, string $treeSha, \DateTimeImmutable $at): int
    {
        return $this->store->insert(
            'INSERT INTO codes (project_id, code, commit_sha, tree_sha, created_at) VALUES (?, ?, ?, ?, ?)',
            [$projectId, $code, $commitSha, $treeSha, Time::format($at)],
        );
    }

    /** Records the packed src tarball and the vendor tarball it runs with. */
    public function setBundle(int $id, string $srcSha256, int $srcBytes, string $vendorKey): void
    {
        $this->store->execute(
            'UPDATE codes SET src_sha256 = ?, src_bytes = ?, vendor_key = ? WHERE id = ?',
            [$srcSha256, $srcBytes, $vendorKey, $id],
        );
    }

    public function get(int $id): ?Code
    {
        $row = $this->store->one('SELECT * FROM codes WHERE id = ?', [$id]);

        return $row === null ? null : Code::fromRow($row);
    }

    public function find(int $projectId, string $code): ?Code
    {
        $row = $this->store->one('SELECT * FROM codes WHERE project_id = ? AND code = ?', [$projectId, $code]);

        return $row === null ? null : Code::fromRow($row);
    }

    public function addVendor(string $key, string $sha256, int $bytes, \DateTimeImmutable $at): void
    {
        $this->store->execute(
            'INSERT INTO vendors (key, sha256, bytes, created_at) VALUES (?, ?, ?, ?)',
            [$key, $sha256, $bytes, Time::format($at)],
        );
    }

    public function vendor(string $key): ?Vendor
    {
        $row = $this->store->one('SELECT * FROM vendors WHERE key = ?', [$key]);

        return $row === null ? null : Vendor::fromRow($row);
    }
}
