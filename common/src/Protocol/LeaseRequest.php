<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** `POST /api/agent/lease` (§4.3, §4.5). Strict. */
final readonly class LeaseRequest implements Dto
{
    /** @param list<ProjectCode> $projectsReady */
    public function __construct(
        public int $want,
        public array $projectsReady,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'lease', ['want', 'projects_ready'], strict: true);

        return new static($r->int('want', min: 0), $r->dtoList('projects_ready', ProjectCode::class));
    }

    public function toArray(): array
    {
        return [
            'want' => $this->want,
            'projects_ready' => array_map(fn(ProjectCode $p) => $p->toArray(), $this->projectsReady),
        ];
    }
}
