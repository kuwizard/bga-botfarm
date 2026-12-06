<?php

declare(strict_types=1);

namespace Botfarm\Server\Export;

/** What one {@see Exporter::pending()} did. */
final readonly class ExportReport
{
    /**
     * @param int $lines results appended to a `runs.jsonl`
     * @param int $failureFiles failure texts written
     * @param list<string> $waiting projects whose repo is missing: their results wait
     * @param array<string, string> $errors project → why its export failed (the next call tries again)
     */
    public function __construct(
        public int $lines = 0,
        public int $failureFiles = 0,
        public array $waiting = [],
        public array $errors = [],
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['lines' => $this->lines, 'failure_files' => $this->failureFiles, 'waiting' => $this->waiting, 'errors' => $this->errors];
    }
}
