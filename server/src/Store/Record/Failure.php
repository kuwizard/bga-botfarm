<?php

declare(strict_types=1);

namespace Botfarm\Server\Store\Record;

use Botfarm\Server\Store\Row;
use Botfarm\Server\Store\StoreException;

/** A row of `failures`, with its text unzipped. */
final readonly class Failure
{
    /**
     * @param ?array<string, mixed> $env the run's env when the game failed
     * @param ?array<string, mixed> $detail moves_tail, args, trace (§4.6)
     */
    public function __construct(
        public int $id,
        public int $projectId,
        public ?int $jobId,
        public ?int $codeId,
        public int $seed,
        public string $name,
        public ?array $env,
        public ?string $kind,
        public ?string $class,
        public ?string $message,
        public ?string $frame,
        public ?string $checkId,
        public ?int $move,
        public string $signature,
        public ?int $clusterId,
        public string $text,
        public ?array $detail,
        public string $source,
        public \DateTimeImmutable $at,
    ) {
    }

    /** @param array<string, mixed> $row */
    public static function fromRow(array $row): self
    {
        $r = new Row($row, 'failures');
        $text = @gzdecode($r->string('text_gz'));
        if ($text === false) {
            throw new StoreException("failures.text_gz of failure {$r->int('id')} is not gzip");
        }

        return new self(
            $r->int('id'),
            $r->int('project_id'),
            $r->intOrNull('job_id'),
            $r->intOrNull('code_id'),
            $r->int('seed'),
            $r->string('name'),
            $r->objectOrNull('env'),
            $r->stringOrNull('kind'),
            $r->stringOrNull('class'),
            $r->stringOrNull('message'),
            $r->stringOrNull('frame'),
            $r->stringOrNull('check_id'),
            $r->intOrNull('move'),
            $r->string('signature'),
            $r->intOrNull('cluster_id'),
            $text,
            $r->objectOrNull('detail'),
            $r->string('source'),
            $r->time('at'),
        );
    }
}
