<?php

declare(strict_types=1);

namespace Botfarm\Server\Import;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Common\Seeds;
use Botfarm\Server\Export\Exporter;
use Botfarm\Server\Failures\Clusterer;
use Botfarm\Server\Failures\GitHistory;
use Botfarm\Server\Failures\History;
use Botfarm\Server\Failures\Signature;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\Store;

/**
 * `farm import <project>` (C4): the game repo's existing `runs.jsonl` and failure files go into
 * `jobs`, `results` and `failures` (`source=import`), so `new:` and the clusters see the past
 * (D-BF-7).
 *
 * - **One synthetic run per original `run` value and code**, `done`: `nemesis/20261203-135609@ba2180fb84`;
 *   a line with no `run` (a local `composer bot`) goes to `nemesis/manual@<code>`. A seed replays the
 *   same game only on the same code, and a run has one code, so the code is part of the id.
 * - **Idempotent** by (run, code) and the line itself: a line already stored is counted as repeated and
 *   left alone, so the import can run again after the log grew. A game is not a key: one game has
 *   several lines (a branched game logs the climb and every branch, and Nemesis's early local runs
 *   repeated seeds), each with its own result, and `bot-report` counts them all. Two lines are the
 *   same only when their whole content is, `time` and `moves` included.
 * - A line with a `job` was exported by the farm and is already in the database: skipped.
 * - The name and data set of a game come from the manifest's `results.import` (§4.1): the log
 *   doesn't keep them, and only the game's kit knows how `bot.list` names them.
 * - An imported result has no client: `results.client_id` is {@see Results::IMPORTED_CLIENT}, the
 *   line's own `host` stays in the entry. It is marked exported at once, as it came from that file.
 * - A failure's text is read from the file the line names (the kit's own path, so it must be a
 *   relative path inside the repo); when the file is gone, the line's first text line stands in.
 *   Each goes into its cluster, like a farm failure.
 * - **The log is never held in memory**, neither as games nor as text: it only grows (Robinson's is over 100 MB, PHP's
 *   limit 128 MB). It is read twice, a line at a time: to check it, keeping where each run's lines start, then to store them.
 * - **It lets other writers in**: it commits every {@see HOLD_S} and then waits {@see PAUSE_MS}. As one transaction,
 *   Robinson's log held the database for 13 s, and the agents' heartbeats and leases failed after their 5 s of
 *   waiting ("database is locked", 2026-12-24). A game and its result are always stored together; an import that was
 *   cut off is finished by running it again, which skips what is stored.
 */
final class Importer
{
    /** How many unreadable lines a report names. */
    public const int EXAMPLES = 10;
    /** How long one transaction may go on: well under `Store::BUSY_TIMEOUT_MS`, which the other writers wait. */
    public const float HOLD_S = 0.5;
    /** Longer than the 100 ms SQLite sleeps between two tries for the lock, so a waiting writer gets it. */
    public const int PAUSE_MS = 150;

    private readonly Runs $runs;
    private readonly Jobs $jobs;
    private readonly Codes $codes;
    private readonly Results $results;
    private readonly Failures $failures;
    private readonly Clusterer $clusterer;

    /** @param ?\Closure(): void $pause what happens between two transactions; the tests watch it */
    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        History $history = new GitHistory(),
        private readonly float $holdS = self::HOLD_S,
        private readonly ?\Closure $pause = null,
    ) {
        $this->runs = new Runs($store);
        $this->jobs = new Jobs($store);
        $this->codes = new Codes($store);
        $this->results = new Results($store);
        $this->failures = new Failures($store);
        $this->clusterer = new Clusterer($store, $history);
    }

    /** @throws ImportError */
    public function import(Project $project): ImportReport
    {
        [$rule, $dir] = self::rule($project);
        $file = "{$project->repoPath}/{$dir}/runs.jsonl";
        if (!is_file($file)) {
            throw new ImportError("{$project->name}: nothing to import, {$file} doesn't exist");
        }

        $skipped = [];
        $skippedTotal = 0;
        $fromFarm = 0;
        $lines = 0;
        /** @var array<string, non-empty-list<int>> $groups where each run's lines start in the file */
        $groups = [];
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new ImportError("{$project->name}: cannot read {$file}"); // @codeCoverageIgnore
        }
        try {
            for ($at = 0; ($text = fgets($handle)) !== false; $at = $next) {
                $next = $at + strlen($text);
                $text = rtrim($text, "\r\n");
                if ($text === '') {
                    continue;
                }
                $lines++;
                try {
                    $entry = self::entry($text);
                    if (array_key_exists('job', $entry)) { // the farm wrote it itself
                        $fromFarm++;
                        continue;
                    }
                    $game = self::game($entry, $rule);
                } catch (\InvalidArgumentException | \JsonException $e) {
                    $skippedTotal++;
                    if (count($skipped) < self::EXAMPLES) {
                        $skipped[] = "line {$lines}: {$e->getMessage()}";
                    }
                    continue;
                }
                $run = $game['entry']['run'] ?? null;
                $code = (string) $game['entry']['code'];
                $groups["{$project->name}/" . (is_string($run) && $run !== '' ? $run : 'manual') . "@{$code}"][] = $at;
            }

            $counts = ['imported' => 0, 'repeated' => 0, 'failures' => 0, 'missing' => 0];
            // Between its transactions a second import would store the same lines again: it waits here instead
            $lock = fopen(__FILE__, 'rb');
            if ($lock === false || !flock($lock, LOCK_EX)) {
                throw new ImportError('Cannot take the import lock'); // @codeCoverageIgnore
            }
            try {
                $this->inShortTransactions($this->importRuns($project, $groups, $handle, $rule, $counts));
            } finally {
                fclose($lock);
            }
        } finally {
            fclose($handle);
        }

        return new ImportReport(
            $lines, $counts['imported'], $counts['repeated'], $fromFarm, $counts['failures'], $counts['missing'],
            count($groups), $skipped, $skippedTotal,
        );
    }

    /** @param \Generator<int, null> $steps yields before its first write, and then wherever a commit may come */
    private function inShortTransactions(\Generator $steps): void
    {
        $pause = $this->pause ?? static function (): void {
            usleep(self::PAUSE_MS * 1000);
        };
        while ($steps->valid()) {
            $this->store->transaction(function () use ($steps): void {
                $until = microtime(true) + $this->holdS;
                do {
                    $steps->next();
                } while ($steps->valid() && microtime(true) < $until);
            });
            if ($steps->valid()) {
                $pause();
            }
        }
    }

    /**
     * @param array<string, non-empty-list<int>> $groups
     * @param resource $log
     * @param array{name: string, data: list<string>, labels?: array<string, array<int|string, string>>} $rule
     * @param array{imported: int, repeated: int, failures: int, missing: int} $counts
     * @return \Generator<int, null>
     */
    private function importRuns(Project $project, array $groups, $log, array $rule, array &$counts): \Generator
    {
        yield; // nothing is written before the first transaction
        foreach ($groups as $runId => $offsets) {
            yield from $this->importRun($project, $runId, $log, $offsets, $rule, $counts);
        }
    }

    /**
     * @param resource $log
     * @param non-empty-list<int> $offsets where the run's lines start in it, each read once already
     * @param array{name: string, data: list<string>, labels?: array<string, array<int|string, string>>} $rule
     * @param array{imported: int, repeated: int, failures: int, missing: int} $counts
     * @return \Generator<int, null>
     */
    private function importRun(Project $project, string $runId, $log, array $offsets, array $rule, array &$counts): \Generator
    {
        $now = $this->clock->now();
        $first = self::game(self::entry(self::lineAt($log, $offsets[0])), $rule);
        $code = (string) $first['entry']['code'];
        $codeId = $this->codes->find($project->id, $code)->id
            ?? $this->codes->add($project->id, $code, explode('+', $code, 2)[0], '', $first['at']);
        if ($this->runs->get($runId) === null) {
            $this->runs->create($runId, $project->id, $codeId, '', 0, $first['at'], RunStatus::Done, origin: 'import', note: 'Imported from runs.jsonl');
        }
        $known = $this->results->entryHashes($runId);
        foreach ($offsets as $offset) {
            $game = self::game(self::entry(self::lineAt($log, $offset)), $rule);
            $key = sha1(Json::encode($game['entry'], 'a runs.jsonl line'));
            if (isset($known[$key])) {
                $counts['repeated']++;
                yield;
                continue;
            }
            $known[$key] = true;
            $jobId = $this->jobs->addDone($runId, $game['name'], $game['data'], $game['seed'], $game['at']);
            $failureId = $game['status'] === ResultStatus::Fail ? $this->addFailure($project, $jobId, $codeId, $game, $counts) : null;
            $peak = $game['entry']['peakMB'] ?? null;
            $this->results->add(
                $jobId, Results::IMPORTED_CLIENT, $game['status'], $game['entry'], $now,
                peakMb: is_int($peak) || is_float($peak) ? (float) $peak : null, failureId: $failureId,
            );
            $this->results->markExported([$jobId], $now);
            $counts['imported']++;
            yield;
        }
        $summary = $this->jobs->summary($runId);
        $this->runs->setGames(
            $runId, Seeds::compact($summary['seeds']), $summary['total'],
            $summary['first'] === null ? null : \Botfarm\Common\Time::parse($summary['first']),
            $summary['last'] === null ? null : \Botfarm\Common\Time::parse($summary['last']),
        );
    }

    /**
     * @param array{entry: array<string, mixed>, name: string, data: list<mixed>, seed: int, at: \DateTimeImmutable, status: ResultStatus} $game
     * @param array{imported: int, repeated: int, failures: int, missing: int} $counts
     */
    private function addFailure(Project $project, int $jobId, int $codeId, array $game, array &$counts): int
    {
        $entry = $game['entry'];
        $firstLine = is_string($entry['failure'] ?? null) ? $entry['failure'] : '';
        $path = Exporter::safePath($entry['file'] ?? null);
        $text = $path === null ? false : @file_get_contents("{$project->repoPath}/{$path}");
        if ($text === false || $text === '') {
            $text = $firstLine;
            $counts['missing']++;
        }
        $failure = LegacyFailure::parse($firstLine, $text);
        $counts['failures']++;

        $id = $this->failures->add(
            $project->id, $jobId, $codeId, $game['seed'], $game['name'], [], $failure->kind->value, $failure->class, $failure->message,
            $failure->frame, $failure->check, $failure->move, Signature::of($failure), $failure->text, [], Failures::SOURCE_IMPORT, $game['at'],
        );
        $this->clusterer->assign($id, $this->clock->now());

        return $id;
    }

    /** @param resource $log */
    private static function lineAt($log, int $offset): string
    {
        fseek($log, $offset);

        return rtrim((string) fgets($log), "\r\n");
    }

    /**
     * One line of the log.
     *
     * @return array<string, mixed>
     * @throws \InvalidArgumentException|\JsonException
     */
    private static function entry(string $text): array
    {
        $entry = Json::decode($text, 'a runs.jsonl line');
        if (!is_array($entry) || array_is_list($entry)) {
            throw new \InvalidArgumentException('not a JSON object');
        }

        /** @var array<string, mixed> $entry */
        return $entry;
    }

    /**
     * A line of the log as a game.
     *
     * @param array<string, mixed> $entry
     * @param array{name: string, data: list<string>, labels?: array<string, array<int|string, string>>} $rule
     * @return array{entry: array<string, mixed>, name: string, data: list<mixed>, seed: int, at: \DateTimeImmutable, status: ResultStatus}
     * @throws \InvalidArgumentException
     */
    private static function game(array $entry, array $rule): array
    {
        $seed = $entry['seed'] ?? null;
        $status = is_string($entry['result'] ?? null) ? ResultStatus::tryFrom($entry['result']) : null;
        if (!is_int($seed)) {
            throw new \InvalidArgumentException('"seed" is not a whole number');
        }
        if ($status !== ResultStatus::Pass && $status !== ResultStatus::Fail) {
            throw new \InvalidArgumentException('"result" is neither "pass" nor "fail"');
        }
        if (!is_string($entry['code'] ?? null) || preg_match('/^[0-9a-f]{7,40}(\+[0-9a-f]{8})?$/D', $entry['code']) !== 1) {
            throw new \InvalidArgumentException('"code" is not a commit with an optional +hash');
        }
        $time = $entry['time'] ?? null;
        if (!is_string($time) || preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:[+-]\d\d:\d\d|Z)$/D', $time) !== 1) {
            throw new \InvalidArgumentException('"time" is not an ISO-8601 time');
        }
        try {
            $at = new \DateTimeImmutable($time);
        } catch (\Exception) {
            throw new \InvalidArgumentException('"time" is not a real time');
        }

        // A field that only stands in the name's optional parts, `[ against {opponent}]`, may be null
        $required = (string) preg_replace('/\[[^\[\]]*\]/', '', $rule['name']);
        $field = static function (string $key) use ($entry, $rule, $required): int|string|null {
            $value = $entry[$key] ?? null;
            if ($value === null && str_contains($rule['name'], "{{$key}}") && !str_contains($required, "{{$key}}")) {
                return null;
            }

            return is_int($value) || (is_string($value) && $value !== '') ? $value : throw new \InvalidArgumentException("\"{$key}\" is missing, needed to name the game");
        };
        $fill = static fn(string $template): string => (string) preg_replace_callback(
            '/\{([A-Za-z_][A-Za-z0-9_]*)\}/',
            static function (array $m) use ($field, $rule): string {
                $value = (string) $field($m[1]);

                return $rule['labels'][$m[1]][$value] ?? $value;
            },
            $template,
        );
        $name = $fill((string) preg_replace_callback('/\[([^\[\]]*)\]/', static function (array $m) use ($field): string {
            preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $m[1], $keys);

            return in_array(null, array_map($field, $keys[1]), true) ? '' : $m[1];
        }, $rule['name']));

        return [
            'entry' => $entry,
            'name' => $name,
            'data' => array_map($field, $rule['data']),
            'seed' => $seed,
            'at' => $at,
            'status' => $status,
        ];
    }

    /**
     * @return array{array{name: string, data: list<string>, labels?: array<string, array<int|string, string>>}, string} the manifest's rule and export directory
     * @throws ImportError
     */
    private static function rule(Project $project): array
    {
        $results = $project->manifest['results'] ?? null;
        $results = is_array($results) ? $results : [];
        $dir = $results['export_dir'] ?? null;
        $rule = $results['import'] ?? null;
        if (!is_string($dir) || $dir === '') {
            throw new ImportError("{$project->name}: botfarm.json has no results.export_dir, so there is no runs.jsonl to import");
        }
        if (!is_array($rule) || !is_string($rule['name'] ?? null) || !is_array($rule['data'] ?? null)) {
            throw new ImportError(
                "{$project->name}: botfarm.json has no results.import, which says how to name a game from a runs.jsonl line "
                . '(e.g. {"name": "{players}p {variant}, seed {seed}", "data": ["players", "variant", "seed"]}); then `farm project refresh '
                . "{$project->name}`",
            );
        }
        /** @var array{name: string, data: list<string>, labels?: array<string, array<int|string, string>>} $rule */
        return [$rule, $dir];
    }
}
