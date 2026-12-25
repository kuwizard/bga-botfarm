<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;
use Botfarm\Server\Store\RunStatus;

/** A row of `runs`. */
final readonly class Run
{
    /** The `origin` of a cluster's replay (G4), before the cluster's id. */
    public const string REPLAY = 'replay:';

    /**
     * @param array<string, string> $env the run's own env (keys from the manifest's `env_allowed`)
     * @param ?list<string> $clients names of the clients allowed to play it; null = any
     */
    public function __construct(
        public string $id,
        public int $projectId,
        public int $codeId,
        public RunStatus $status,
        public int $priority,
        public float $weight,
        public string $seeds,
        public array $env,
        public ?string $onlyFilter,
        public ?array $clients,
        public ?float $offlineHours,
        public ?string $origin,
        public int $total,
        public \DateTimeImmutable $createdAt,
        public ?\DateTimeImmutable $startedAt,
        public ?\DateTimeImmutable $finishedAt,
        public ?string $note,
    ) {
    }

    /** Whether its games were picked from a cluster, each with its own environment, and not by seeds. */
    public function isReplay(): bool
    {
        return str_starts_with($this->origin ?? '', self::REPLAY);
    }

    /** Whether the client is among those allowed to play it. */
    public function isFor(string $client): bool
    {
        return $this->clients === null || in_array($client, $this->clients, true);
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'runs');
        /** @var array<string, string> $env written only by Runs::create */
        $env = $r->object('env');
        /** @var ?list<string> $clients */
        $clients = $r->listOrNull('clients');

        return new self(
            $r->string('id'),
            $r->int('project_id'),
            $r->int('code_id'),
            $r->enum('status', RunStatus::class),
            $r->int('priority'),
            $r->float('weight'),
            $r->string('seeds'),
            $env,
            $r->stringOrNull('only_filter'),
            $clients,
            $r->floatOrNull('offline_hours'),
            $r->stringOrNull('origin'),
            $r->int('total'),
            $r->time('created_at'),
            $r->timeOrNull('started_at'),
            $r->timeOrNull('finished_at'),
            $r->stringOrNull('note'),
        );
    }
}
