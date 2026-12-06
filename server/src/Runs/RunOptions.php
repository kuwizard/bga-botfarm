<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

/** What `farm run` and the dashboard's "new run" form (F1) ask for. Validated by {@see RunService}. */
final readonly class RunOptions
{
    /**
     * @param string $seeds `new:N`, or a spec: `7`, `3,9`, `1-20`, `1-3,7`
     * @param array<string, string> $env keys must be in the manifest's `bot.env_allowed`
     * @param ?string $only regex on a game's name; the games that don't match are left out
     * @param ?list<string> $clients names of the clients allowed to play it; null = any
     * @param bool $replace stop the project's other active runs first
     */
    public function __construct(
        public string $project,
        public string $seeds = '1',
        public array $env = [],
        public ?string $only = null,
        public ?array $clients = null,
        public int $priority = 0,
        public float $weight = 1.0,
        public ?float $offlineHours = null,
        public bool $replace = false,
        public ?string $note = null,
        public string $origin = 'cli',
    ) {
    }
}
