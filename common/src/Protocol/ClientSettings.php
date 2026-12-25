<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A client's settings, sent on every heartbeat reply (§4.3). Lenient. `max_workers` null means
 * automatic (memory-sized, capped at 2 × threads, §7.2 E5); `projects` `["*"]` means every
 * registered project. `worker_budget_mb` is the server's derived sizing input, not a stored setting.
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
        /** E5: largest worker budget of the allowed projects, derived by the server (not stored). */
        public ?int $workerBudgetMb = null,
        /** E7: whether the agent follows `agent_target` by itself; left out on the wire when true. */
        public bool $autoUpdate = true,
        /** H6: how it goes off when asked to; null = it stays on, and `power_off` is not offered. */
        public ?PowerMode $powerOff = null,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'settings', [
            'max_workers', 'projects', 'paused', 'mem_floor_pct', 'offline_buffer_min', 'batch_size_override', 'worker_budget_mb', 'auto_update', 'power_off',
        ], strict: false);

        return new static(
            $r->intOrNull('max_workers', min: 0),
            $r->stringList('projects'),
            $r->bool('paused'),
            $r->int('mem_floor_pct', min: 0),
            $r->int('offline_buffer_min', min: 0),
            $r->intOrNull('batch_size_override', optional: true, min: 1),
            $r->intOrNull('worker_budget_mb', optional: true, min: 1),
            $r->boolOrNull('auto_update', optional: true) ?? true,
            $r->stringOrNull('power_off', optional: true) === null ? null : $r->enum('power_off', PowerMode::class),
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
        if ($this->workerBudgetMb !== null) {
            $array['worker_budget_mb'] = $this->workerBudgetMb;
        }
        if (!$this->autoUpdate) {
            $array['auto_update'] = false;
        }
        if ($this->powerOff !== null) {
            $array['power_off'] = $this->powerOff->value;
        }

        return $array;
    }
}
