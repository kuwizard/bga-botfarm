<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

use Botfarm\Common\Requirements;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\StoreException;

/**
 * The parts of a project's manifest (§4.1) that the scheduler and the result ingest act on.
 *
 * The manifest is validated when the project is added (C1); a value missing or of the wrong type
 * here is the server's own bad data, so it throws (a 500) instead of guessing a default.
 */
final readonly class ProjectRules
{
    /** §4.4: when a manifest names no `results.tally`, a duplicate is compared on these. */
    public const array DEFAULT_COMPARE = ['round', 'end'];

    /** @param list<string> $compareKeys entry keys a duplicate must match (besides the status) */
    public function __construct(
        public int $batchSize,
        public int $jobTimeoutS,
        public int $workerBudgetMb,
        public Requirements $requires,
        public array $compareKeys,
    ) {
    }

    public static function of(Project $project): self
    {
        $m = $project->manifest;
        $where = "projects.manifest of {$project->name}";
        $bot = is_array($m['bot'] ?? null) ? $m['bot'] : throw new StoreException("{$where}: bot is missing");
        $positive = static function (string $key) use ($bot, $where): int {
            $value = $bot[$key] ?? null;

            return is_int($value) && $value >= 1 ? $value : throw new StoreException("{$where}: bot.{$key} is not a positive integer");
        };

        $requires = $m['requires'] ?? [];
        if (!is_array($requires)) {
            throw new StoreException("{$where}: requires is not an object");
        }
        $php = $requires['php'] ?? null;
        $mysql = $requires['mysql'] ?? null;
        $extensions = $requires['extensions'] ?? [];
        if (($php !== null && !is_string($php)) || ($mysql !== null && !is_string($mysql))
            || !is_array($extensions) || !array_is_list($extensions) || array_filter($extensions, 'is_string') !== $extensions) {
            throw new StoreException("{$where}: requires has a value of the wrong type");
        }

        $results = $m['results'] ?? [];
        $tally = is_array($results) ? ($results['tally'] ?? null) : null;
        if ($tally !== null && (!is_array($tally) || !array_is_list($tally) || array_filter($tally, 'is_string') !== $tally)) {
            throw new StoreException("{$where}: results.tally is not a list of keys");
        }

        /** @var list<string> $extensions */
        /** @var ?list<string> $tally */
        return new self(
            $positive('batch_size'),
            $positive('job_timeout_s'),
            $positive('worker_budget_mb'),
            new Requirements($php, $extensions, $mysql),
            $tally === null || $tally === [] ? self::DEFAULT_COMPARE : $tally,
        );
    }
}
