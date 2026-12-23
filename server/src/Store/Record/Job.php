<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Row;

/** A row of `jobs`: one game of a run. */
final readonly class Job
{
    /**
     * @param list<mixed> $data the PHPUnit data set, e.g. `[5, "coop", 7]`
     * @param ?array<string, string> $env its own environment, instead of the run's (a replay, G4); null = the run's
     */
    public function __construct(
        public int $id,
        public string $runId,
        public string $name,
        public array $data,
        public int $seed,
        public JobState $state,
        public ?int $clientId,
        public int $attempt,
        public ?\DateTimeImmutable $leaseUntil,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $finishedAt,
        public ?array $env = null,
    ) {
    }

    /** @return array<string, string> what the game is played with */
    public function envIn(Run $run): array
    {
        return $this->env ?? $run->env;
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'jobs');
        /** @var ?array<string, string> $env written only by Jobs::insertMany */
        $env = $r->objectOrNull('env');

        return new self(
            $r->int('id'),
            $r->string('run_id'),
            $r->string('name'),
            $r->list('data'),
            $r->int('seed'),
            $r->enum('state', JobState::class),
            $r->intOrNull('client_id'),
            $r->int('attempt'),
            $r->timeOrNull('lease_until'),
            $r->timeOrNull('started_at'),
            $r->timeOrNull('finished_at'),
            $env,
        );
    }
}
