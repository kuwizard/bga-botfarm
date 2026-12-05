<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A tarball to download (§4.3). Lenient. */
final readonly class BundleFile implements Dto
{
    public function __construct(
        public string $url,
        public string $sha256,
        public int $bytes,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'file', ['url', 'sha256', 'bytes'], strict: false);

        return new static($r->string('url'), $r->string('sha256', Patterns::SHA256), $r->int('bytes', min: 0));
    }

    public function toArray(): array
    {
        return ['url' => $this->url, 'sha256' => $this->sha256, 'bytes' => $this->bytes];
    }
}
