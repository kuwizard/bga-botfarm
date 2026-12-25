<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Runs;

use Botfarm\Common\Seeds;
use Botfarm\Server\Runs\GameLister;
use Botfarm\Server\Store\Record\Project;

/** `bot.list` without a process: a 2- and a 3-player game for each seed asked for. */
final class FakeLister implements GameLister
{
    /** @var list<array{project: string, seeds: string, env: array<string, string>}> */
    public array $calls = [];
    public ?\Throwable $fail = null;
    /** Called with each listing's number, from 1: what else happens while the games are listed. */
    public ?\Closure $meanwhile = null;

    public function list(Project $project, string $seeds, array $env): array
    {
        $this->calls[] = ['project' => $project->name, 'seeds' => $seeds, 'env' => $env];
        if ($this->fail !== null) {
            throw $this->fail;
        }
        if ($this->meanwhile !== null) {
            ($this->meanwhile)(count($this->calls));
        }
        $games = [];
        foreach (Seeds::parse($seeds) as $seed) {
            foreach ([2, 3] as $players) {
                $games[] = ['name' => "{$players}p coop, seed {$seed}", 'data' => [$players, 'coop', $seed], 'seed' => $seed];
            }
        }

        return $games;
    }
}
