<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

use Botfarm\Common\Json;
use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Store\Record\Project;

/**
 * Runs `bot.list` in the repo as it is now (not in the bundle: the list is made on the Mac, §6.2 C3).
 * It prints one JSON object per line, `{"name", "data", "seed"}`, and nothing else.
 */
final class ProcessGameLister implements GameLister
{
    public function list(Project $project, string $seeds, array $env): array
    {
        $bot = $project->manifest['bot'] ?? [];
        $bot = is_array($bot) ? $bot : [];
        $argv = $bot['list'] ?? null;
        if (!is_array($argv) || $argv === [] || array_filter($argv, is_string(...)) !== $argv) {
            throw new RunError("Project {$project->name} has no bot.list command; refresh its manifest");
        }
        $manifestEnv = is_array($bot['env'] ?? null) ? array_filter($bot['env'], is_string(...)) : [];
        try {
            $out = Command::run(array_values($argv), $project->repoPath, [...$manifestEnv, ...$env, 'BOT_SEEDS' => $seeds]);
        } catch (BundleException $e) {
            throw new RunError("Listing the games of {$project->name} failed: {$e->getMessage()}", 0, $e);
        }

        return self::parse($out, $project->name);
    }

    /**
     * @return list<array{name: string, data: list<mixed>, seed: int}>
     * @throws RunError
     */
    public static function parse(string $output, string $project): array
    {
        $games = [];
        foreach (explode("\n", $output) as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $where = "bot.list of {$project}, line " . ($n + 1);
            try {
                $game = Json::decodeObject($line);
            } catch (\JsonException $e) {
                throw new RunError("{$where}: not a JSON object: " . substr(trim($line), 0, 80), 0, $e);
            }
            $name = $game['name'] ?? null;
            $data = $game['data'] ?? null;
            $seed = $game['seed'] ?? null;
            if (!is_string($name) || $name === '' || !is_array($data) || !array_is_list($data) || !is_int($seed)) {
                throw new RunError("{$where}: expected {\"name\": string, \"data\": list, \"seed\": int}, got " . substr(trim($line), 0, 80));
            }
            $games[] = ['name' => $name, 'data' => $data, 'seed' => $seed];
        }

        return $games;
    }
}
