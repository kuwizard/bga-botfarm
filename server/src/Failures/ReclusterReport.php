<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

/** What `farm failures recluster` did. */
final readonly class ReclusterReport
{
    /**
     * @param int $failures all of the project's
     * @param int $changed those whose signature is another one now
     * @param int $assigned those that had no cluster yet
     * @param list<int> $created new clusters
     * @param array<int, int> $merged clusters left empty => the one their failures went to
     */
    public function __construct(
        public int $failures,
        public int $changed,
        public int $assigned,
        public array $created,
        public array $merged,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $merged = [];
        foreach ($this->merged as $from => $into) {
            $merged[] = ['from' => $from, 'into' => $into];
        }

        return ['failures' => $this->failures, 'changed' => $this->changed, 'assigned' => $this->assigned, 'created' => $this->created, 'merged' => $merged];
    }
}
