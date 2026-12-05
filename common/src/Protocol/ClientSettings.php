<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A client's settings, sent on every heartbeat reply (§4.3). Lenient. `max_workers` null means
 * automatic (2 × threads, §7.4); `projects` `["*"]` means every registered project.
 */
final readonly class ClientSettings implements Dto
{
    /** @param list<string> $projects */
    public function __construct(
        public ?int $maxWorkers,
        public array $projects,
        public bool $paused,
        public int $memFloorPct,
        public int $offlineBufferMin,
        public ?int $batchSizeOverride = null,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'settings', [
            'max_workers', 'projects', 'paused', 'mem_floor_pct', 'offline_buffer_min', 'batch_size_override',
        ], strict: false);

        return new static(
            $r->intOrNull('max_workers', min: 0),
            $r->stringList('projects'),
            $r->bool('paused'),
            $r->int('mem_floor_pct', min: 0),
            $r->int('offline_buffer_min', min: 0),
            $r->intOrNull('batch_size_override', optional: true, min: 1),
        );
    }

    public function toArray(): array
    {
        $array = [
            'max_workers' => $this->maxWorkers,
            'projects' => $this->projects,
            'paused' => $this->paused,
            'mem_floor_pct' => $this->memFloorPct,
            'offline_buffer_min' => $this->offlineBufferMin,
        ];
        if ($this->batchSizeOverride !== null) {
            $array['batch_size_override'] = $this->batchSizeOverride;
        }

        return $array;
    }
}
