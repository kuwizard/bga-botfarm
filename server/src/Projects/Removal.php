<?php

declare(strict_types=1);

namespace Botfarm\Server\Projects;

use Botfarm\Server\Store\Record\Project;

/** What removing a project deletes, or has deleted. */
final readonly class Removal
{
    /** @param list<string> $clients that played it, and are told to delete their copies of its code */
    public function __construct(
        public Project $project,
        public int $runs,
        public int $games,
        public int $failures,
        public int $clusters,
        public int $notes,
        /** Results that are not in the repo's `runs.jsonl` yet, and never will be. */
        public int $unexported,
        public array $clients,
    ) {
    }
}
