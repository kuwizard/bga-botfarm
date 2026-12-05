<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** `POST /api/agent/results`, batched (§4.3). Strict. */
final readonly class ResultsRequest implements Dto
{
    public const int MAX_RESULTS = 200;

    /** @param list<JobResult> $results */
    public function __construct(
        public array $results,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'results', ['results'], strict: true);
        $results = $r->dtoList('results', JobResult::class);
        if (count($results) > self::MAX_RESULTS) {
            throw new ProtocolException("{$r->path('results')}: at most " . self::MAX_RESULTS . ' per call, got ' . count($results));
        }

        return new static($results);
    }

    public function toArray(): array
    {
        return ['results' => array_map(fn(JobResult $j) => $j->toArray(), $this->results)];
    }
}
