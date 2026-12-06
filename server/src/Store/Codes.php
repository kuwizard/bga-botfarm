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
            'INSERT INTO vendors (key, sha256, bytes, created_at) VALUES (?, ?, ?, ?)
             ON CONFLICT(key) DO UPDATE SET sha256 = excluded.sha256, bytes = excluded.bytes, created_at = excluded.created_at',
            [$key, $sha256, $bytes, Time::format($at)],
        );
    }

    /**
     * Codes of a project that have a src tarball, oldest first.
     *
     * @return list<Code>
     */
    public function bundled(int $projectId): array
    {
        return array_map(
            Code::fromRow(...),
            $this->store->all('SELECT * FROM codes WHERE project_id = ? AND src_sha256 IS NOT NULL ORDER BY id', [$projectId]),
        );
    }

    /** Forgets a code's tarballs, after their files were deleted: the scheduler skips a code with none. */
    public function clearBundle(int $id): void
    {
        $this->store->execute('UPDATE codes SET src_sha256 = NULL, src_bytes = NULL, vendor_key = NULL WHERE id = ?', [$id]);
    }

    /**
     * Vendor tarballs that no code points at.
     *
     * @return list<Vendor>
     */
    public function unusedVendors(): array
    {
        return array_map(
            Vendor::fromRow(...),
            $this->store->all('SELECT * FROM vendors WHERE key NOT IN (SELECT vendor_key FROM codes WHERE vendor_key IS NOT NULL) ORDER BY key'),
        );
    }

    public function deleteVendor(string $key): void
    {
        $this->store->execute('DELETE FROM vendors WHERE key = ?', [$key]);
    }

    public function vendor(string $key): ?Vendor
    {
        $row = $this->store->one('SELECT * FROM vendors WHERE key = ?', [$key]);

        return $row === null ? null : Vendor::fromRow($row);
    }
}
