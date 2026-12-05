<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * One line of `BOTFARM_RESULTS`, appended by the kit for each finished game (§4.2). Strict: kit and
 * agent ship from this repo. A fail has its `failure`, a pass doesn't; `entry.result` matches.
 */
final readonly class KitResult implements Dto
{
    /** @param array<string, mixed> $entry today's `runs.jsonl` fields */
    public function __construct(
        public int $job,
        public KitStatus $status,
        public array $entry,
        public ?Failure $failure,
        public float $peakMb,
        public int $durationMs,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $path ??= 'kit_result';
        $r = Reader::of($data, $path, ['job', 'status', 'entry', 'failure', 'peak_mb', 'duration_ms'], strict: true);
        $status = $r->enum('status', KitStatus::class);
        $failure = $r->dtoOrNull('failure', Failure::class);
        if (($status === KitStatus::Fail) !== ($failure !== null)) {
            throw new ProtocolException("{$path}.failure: " . ($failure === null ? 'missing for a fail' : 'must be null for a pass'));
        }

        return new static(
            $r->int('job', min: 1),
            $status,
            Entry::check($r->object('entry'), "{$path}.entry", $status),
            $failure,
            $r->float('peak_mb'),
            $r->int('duration_ms', min: 0),
        );
    }

    public function toArray(): array
    {
        return [
            'job' => $this->job,
            'status' => $this->status->value,
            'entry' => $this->entry,
            'failure' => $this->failure?->toArray(),
            'peak_mb' => $this->peakMb,
            'duration_ms' => $this->durationMs,
        ];
    }
}
