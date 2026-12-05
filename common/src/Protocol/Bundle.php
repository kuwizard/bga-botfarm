<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** The two tarballs of one code (D-BF-6): the snapshot's tree, and the Mac's `vendor/`. Lenient. */
final readonly class Bundle implements Dto
{
    public function __construct(
        public BundleFile $src,
        public BundleFile $vendor,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'bundle', ['src', 'vendor'], strict: false);

        return new static($r->dto('src', BundleFile::class), $r->dto('vendor', BundleFile::class));
    }

    public function toArray(): array
    {
        return ['src' => $this->src->toArray(), 'vendor' => $this->vendor->toArray()];
    }
}
