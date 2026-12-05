<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * The reply to a lease (§4.3): the jobs, and the bundles of every code they need, keyed by
 * `<project>/<code>`. Lenient.
 */
final readonly class LeaseResponse implements Dto
{
    /**
     * @param list<LeasedJob> $jobs
     * @param array<string, Bundle> $bundles
     */
    public function __construct(
        public array $jobs,
        public array $bundles,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'lease_reply', ['jobs', 'bundles'], strict: false);

        return new static(
            $r->dtoList('jobs', LeasedJob::class),
            $r->mapOf('bundles', fn(mixed $v, string $p) => Bundle::fromArray($v, $p), Patterns::PROJECT_CODE),
        );
    }

    public function toArray(): array
    {
        return [
            'jobs' => array_map(fn(LeasedJob $j) => $j->toArray(), $this->jobs),
            'bundles' => array_map(fn(Bundle $b) => $b->toArray(), $this->bundles),
        ];
    }
}
