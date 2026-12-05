<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** One line of `BOTFARM_JOBS`, written by the agent for the kit (§4.2). Strict. */
final readonly class JobLine implements Dto
{
    /** @param list<mixed> $data the PHPUnit data set */
    public function __construct(
        public int $job,
        public string $name,
        public array $data,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'job_line', ['job', 'name', 'data'], strict: true);

        return new static($r->int('job', min: 1), $r->string('name'), $r->list('data'));
    }

    public function toArray(): array
    {
        return ['job' => $this->job, 'name' => $this->name, 'data' => $this->data];
    }
}
