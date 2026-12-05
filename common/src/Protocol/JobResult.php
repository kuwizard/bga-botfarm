<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * One job's result, as the agent reports it (§4.3, §4.4). Strict, and consistent: a pass or a fail
 * has the game's `entry` (whose `result` matches), a fail has its `failure`, an error has its
 * `error`, and nothing else has those.
 */
final readonly class JobResult implements Dto
{
    /** @param ?array<string, mixed> $entry */
    public function __construct(
        public int $job,
        public int $attempt,
        public ResultStatus $status,
        public string $finishedAt,
        public ?array $entry = null,
        public ?Failure $failure = null,
        public ?JobError $error = null,
        public ?float $peakMb = null,
        public ?float $rssMb = null,
        public ?int $durationMs = null,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $path ??= 'result';
        $r = Reader::of($data, $path, [
            'job', 'attempt', 'status', 'entry', 'failure', 'error', 'peak_mb', 'rss_mb', 'duration_ms', 'finished_at',
        ], strict: true);
        $status = $r->enum('status', ResultStatus::class);
        $game = $status === ResultStatus::Pass || $status === ResultStatus::Fail;
        $entry = $r->objectOrNull('entry', optional: true);
        $failure = $r->dtoOrNull('failure', Failure::class, optional: true);
        $error = $r->dtoOrNull('error', JobError::class, optional: true);
        if ($game && $entry === null) {
            throw new ProtocolException("{$path}.entry: missing for a {$status->value}");
        }
        if (!$game && $entry !== null) {
            throw new ProtocolException("{$path}.entry: not allowed for a {$status->value}");
        }
        if ($entry !== null) {
            Entry::check($entry, "{$path}.entry", $status);
        }
        if (($status === ResultStatus::Fail) !== ($failure !== null)) {
            throw new ProtocolException("{$path}.failure: " . ($failure === null ? 'missing for a fail' : "not allowed for a {$status->value}"));
        }
        if (($status === ResultStatus::Error) !== ($error !== null)) {
            throw new ProtocolException("{$path}.error: " . ($error === null ? 'missing for an error' : "not allowed for a {$status->value}"));
        }

        return new static(
            $r->int('job', min: 1),
            $r->int('attempt', min: 1),
            $status,
            $r->time('finished_at'),
            $entry,
            $failure,
            $error,
            $r->floatOrNull('peak_mb', optional: true),
            $r->floatOrNull('rss_mb', optional: true),
            $r->intOrNull('duration_ms', optional: true, min: 0),
        );
    }

    public function toArray(): array
    {
        return array_filter([
            'job' => $this->job,
            'attempt' => $this->attempt,
            'status' => $this->status->value,
            'entry' => $this->entry,
            'failure' => $this->failure?->toArray(),
            'error' => $this->error?->toArray(),
            'peak_mb' => $this->peakMb,
            'rss_mb' => $this->rssMb,
            'duration_ms' => $this->durationMs,
            'finished_at' => $this->finishedAt,
        ], fn(mixed $v) => $v !== null);
    }
}
