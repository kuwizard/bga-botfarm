<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** `metrics.host`: the Windows host's memory, seen from WSL (§7.2). Strict. */
final readonly class HostMetrics implements Dto
{
    public function __construct(
        public int $memAvailMb,
        public int $memTotalMb,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'host', ['mem_avail_mb', 'mem_total_mb'], strict: true);

        return new static($r->int('mem_avail_mb', min: 0), $r->int('mem_total_mb', min: 0));
    }

    public function toArray(): array
    {
        return ['mem_avail_mb' => $this->memAvailMb, 'mem_total_mb' => $this->memTotalMb];
    }
}
