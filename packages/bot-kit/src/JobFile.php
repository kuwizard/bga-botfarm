<?php

declare(strict_types=1);

namespace Botfarm\Kit;

/**
 * Reads `BOTFARM_JOBS`, the agent's batch for this worker: one JSON line per game,
 * `{"job": 81234, "name": "5p coop, seed 7", "data": [5, "coop", 7]}` (PLAN.md §4.2).
 *
 * The kit has no dependency on the rest of the Botfarm repo (D-BF-9: it must never pull the server
 * into a game's vendor), so the line is checked here and not through `Botfarm\Common`.
 */
final class JobFile
{
    /**
     * @return list<array{job: int, name: string, data: list<mixed>}>
     * @throws KitException
     */
    public static function read(string $path): array
    {
        $text = is_file($path) ? file_get_contents($path) : false;
        if ($text === false) {
            throw new KitException("BOTFARM_JOBS={$path}: no such file");
        }
        $jobs = [];
        $names = [];
        foreach (explode("\n", $text) as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $where = "{$path}, line " . ($n + 1);
            try {
                $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $e) {
                throw new KitException("{$where}: not JSON: " . substr(trim($line), 0, 80), 0, $e);
            }
            $job = is_array($row) ? ($row['job'] ?? null) : null;
            $name = is_array($row) ? ($row['name'] ?? null) : null;
            $data = is_array($row) ? ($row['data'] ?? null) : null;
            if (!is_int($job) || $job < 1 || !is_string($name) || $name === '' || !is_array($data) || !array_is_list($data)) {
                throw new KitException("{$where}: expected {\"job\": int, \"name\": string, \"data\": list}, got " . substr(trim($line), 0, 80));
            }
            // PHPUnit's data set name is the array key, so two games with one name would be one
            if (isset($names[$name])) {
                throw new KitException("{$where}: the game \"{$name}\" is listed twice");
            }
            $names[$name] = true;
            $jobs[] = ['job' => $job, 'name' => $name, 'data' => $data];
        }

        return $jobs;
    }
}
