<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

/** A tarball on disk, with what the lease reply (§4.3) tells agents about it. */
final readonly class Packed
{
    public function __construct(
        public string $path,
        public string $sha256,
        public int $bytes,
    ) {
    }

    public static function of(string $path): self
    {
        $sha = hash_file('sha256', $path);
        $bytes = filesize($path);
        if ($sha === false || $bytes === false) {
            throw new BundleException("Cannot read the tarball {$path}");
        }

        return new self($path, $sha, $bytes);
    }
}
