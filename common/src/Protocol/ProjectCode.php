<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** A project's code whose workspace is ready on the client (`projects_ready`, §4.3). Strict. */
final readonly class ProjectCode implements Dto
{
    public function __construct(
        public string $project,
        public string $code,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'project_code', ['project', 'code'], strict: true);

        return new static($r->string('project', Patterns::NAME), $r->code('code'));
    }

    public function toArray(): array
    {
        return ['project' => $this->project, 'code' => $this->code];
    }
}
