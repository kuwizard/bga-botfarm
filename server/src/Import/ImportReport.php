<?php

declare(strict_types=1);

namespace Botfarm\Server\Import;

/** What `farm import` did. */
final readonly class ImportReport
{
    /**
     * @param int $lines lines read
     * @param int $imported games stored
     * @param int $repeated lines for a game already stored (same run, code, name and seed): earlier imports, or the log's own repeats
     * @param int $fromFarm lines the farm exported itself (they carry a `job`): already in the database
     * @param int $failures failures stored
     * @param int $missingTexts failures whose file is gone: only the log's first line was kept
     * @param int $runs runs made or extended
     * @param list<string> $skipped lines that can't be read, `line 12: why`, the first few
     * @param int $skippedTotal how many lines were skipped
     */
    public function __construct(
        public int $lines,
        public int $imported,
        public int $repeated,
        public int $fromFarm,
        public int $failures,
        public int $missingTexts,
        public int $runs,
        public array $skipped,
        public int $skippedTotal,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'lines' => $this->lines, 'imported' => $this->imported, 'repeated' => $this->repeated, 'from_farm' => $this->fromFarm,
            'failures' => $this->failures, 'missing_failure_texts' => $this->missingTexts, 'runs' => $this->runs,
            'skipped' => $this->skippedTotal, 'skipped_examples' => $this->skipped,
        ];
    }
}
