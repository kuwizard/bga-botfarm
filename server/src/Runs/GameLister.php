<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

use Botfarm\Server\Store\Record\Project;

/**
 * Enumerates a run's games: the manifest's `bot.list` (§4.1) played in the project's repo on the Mac.
 * An interface so the tests can give the games without a process.
 */
interface GameLister
{
    /**
     * @param string $seeds compact spec, exported as `BOT_SEEDS`
     * @param array<string, string> $env the run's own env, on top of the manifest's `bot.env`
     * @return list<array{name: string, data: list<mixed>, seed: int}> in the order the kit printed them
     * @throws RunError
     */
    public function list(Project $project, string $seeds, array $env): array;
}
