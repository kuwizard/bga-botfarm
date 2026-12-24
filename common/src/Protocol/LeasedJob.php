<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * One leased job (§4.3): one game of one run, on one exact code. Lenient. `attempt` is the number this
 * lease gave the job: the agent sends it back with the result (§4.4). `priority` and `weight` are the run's
 * at the time of the lease: the agent shares its workers by them (§4.5). A server or a `held.json` from
 * before J2 has neither.
 */
final readonly class LeasedJob implements Dto
{
    /**
     * @param list<mixed> $data the PHPUnit data set
     * @param array<string, string> $env the run's own env, keys from the manifest's `env_allowed`
     */
    public function __construct(
        public int $job,
        public string $run,
        public string $project,
        public string $code,
        public string $name,
        public array $data,
        public int $seed,
        public array $env,
        public int $batchSize,
        public int $jobTimeoutS,
        public int $attempt,
        public int $priority = 0,
        public float $weight = 1.0,
    ) {
    }

    public static function fromArray(mixed $data, ?string $path = null): static
    {
        $r = Reader::of($data, $path ?? 'job', [
            'job', 'run', 'project', 'code', 'name', 'data', 'seed', 'env', 'batch_size', 'job_timeout_s', 'attempt',
            'priority', 'weight',
        ], strict: false);

        return new static(
            $r->int('job', min: 1),
            $r->string('run', Patterns::RUN),
            $r->string('project', Patterns::NAME),
            $r->code('code'),
            $r->string('name'),
            $r->list('data'),
            $r->int('seed'),
            $r->mapOf('env', fn(mixed $v, string $p) => Reader::checkString($v, $p, null), '/^[A-Z_][A-Z0-9_]*$/D'),
            $r->int('batch_size', min: 1),
            $r->int('job_timeout_s', min: 1),
            $r->int('attempt', min: 1),
            $r->intOrNull('priority', optional: true) ?? 0,
            $r->floatOrNull('weight', optional: true) ?? 1.0,
        );
    }

    public function toArray(): array
    {
        return [
            'job' => $this->job,
            'run' => $this->run,
            'project' => $this->project,
            'code' => $this->code,
            'name' => $this->name,
            'data' => $this->data,
            'seed' => $this->seed,
            'env' => $this->env,
            'batch_size' => $this->batchSize,
            'job_timeout_s' => $this->jobTimeoutS,
            'attempt' => $this->attempt,
            'priority' => $this->priority,
            'weight' => $this->weight,
        ];
    }
}
