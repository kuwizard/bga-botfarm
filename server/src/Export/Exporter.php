<?php

declare(strict_types=1);

namespace Botfarm\Server\Export;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Record\Result;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Store;

/**
 * The export of D-BF-7: every result goes into the game repo's own `<export_dir>/runs.jsonl`, in
 * the line format of `BotRuns::record`, so `composer bot-report`, `bot.php` and the replay
 * commands keep working. A failed game's text goes to the path its entry names (`entry.file`,
 * `tools/bot-runs/failures/<players>p-<variant>-seed<seed>-<code>.txt` today), the same text the
 * kit would have written had the game been played in the repo.
 *
 * - The line is the stored entry as the kit wrote it (same keys, same order, same JSON flags),
 *   with `client` (the client's name) and `job` (the farm's job id) added at the end. A line with
 *   a `job` is the farm's own, which `farm import` leaves alone.
 * - A result is marked `exported_at` only after its line is on disk, so a crash between the two
 *   repeats the line (a repeated `new:` seed is harmless) and never loses one.
 * - **The repo missing** (the Mac's repo moved, a disk not mounted): the project's results wait,
 *   and nothing is lost. An event says so once. A failure (unwritable directory) does the same.
 *   `export_dir` null turns the export off for the project.
 * - Imported results are marked exported when they are imported: they came from that very file.
 *
 * Run by the ticker every 5 s, by `farm export`, and by the dashboard's Sync (F1).
 */
final class Exporter
{
    /** Results per project per round; a backlog takes more rounds in the same call. */
    public const int CHUNK = 500;

    private const string STATE_KEY = 'export.state.';
    /** `×` is in the names of Robinson's games for one player with several characters (`s1-1p×4-seed3-….txt`). */
    private const string SAFE_PATH = '#^[A-Za-z0-9_.+@=,×-]+(?:/[A-Za-z0-9_.+@=,×-]+)*$#Du';

    private readonly Projects $projects;
    private readonly Results $results;
    private readonly Failures $failures;
    private readonly Clients $clients;
    private readonly Events $events;
    private readonly Meta $meta;

    public function __construct(private readonly Store $store, private readonly Clock $clock, private readonly ?Log $log = null)
    {
        $this->projects = new Projects($store);
        $this->results = new Results($store);
        $this->failures = new Failures($store);
        $this->clients = new Clients($store);
        $this->events = new Events($store);
        $this->meta = new Meta($store);
    }

    /** Exports every project's waiting results. Never throws for one project's trouble. */
    public function pending(): ExportReport
    {
        $lines = 0;
        $files = 0;
        $waiting = [];
        $errors = [];
        foreach ($this->projects->all() as $project) {
            $dir = self::exportDir($project);
            if ($dir === null) {
                continue;
            }
            try {
                if (!is_dir($project->repoPath)) {
                    $waiting[] = $project->name;
                    $this->state($project, "waiting:{$project->repoPath}", EventLevel::Warn, 'export_waiting',
                        "{$project->name}: the repo {$project->repoPath} is missing; its results wait for it");
                    continue;
                }
                [$n, $f] = $this->exportProject($project, $dir);
                $lines += $n;
                $files += $f;
                $this->state($project, 'ok', EventLevel::Info, 'export_ok', "{$project->name}: exporting again");
            } catch (\Throwable $e) {
                $errors[$project->name] = $e->getMessage();
                $this->log?->error('export_failed', "Export of {$project->name} failed; the next call tries again", ['exception' => $e]);
                $this->state($project, "failed:{$e->getMessage()}", EventLevel::Error, 'export_failed', "{$project->name}: export failed: {$e->getMessage()}");
            }
        }

        return new ExportReport($lines, $files, $waiting, $errors);
    }

    /**
     * The lines a result stands for, each ending in a newline: a game that logged several lines
     * (Nemesis's branched games) sends the last as its `entry` and the ones before it as
     * `entry.branches` (§4.2), and they are written first, in order, each with the client and job.
     *
     * @param array<string, mixed> $entry
     * @return list<string>
     */
    public static function lines(array $entry, ?string $client, ?int $job): array
    {
        $branches = $entry['branches'] ?? [];
        $lines = [];
        foreach (is_array($branches) ? $branches : [] as $branch) {
            if (is_array($branch)) {
                $lines[] = self::line($branch, $client, $job) . "\n";
            }
        }
        $lines[] = self::line($entry, $client, $job) . "\n";

        return $lines;
    }

    /**
     * One line of `runs.jsonl`, without the newline: the entry as it is (without its `branches`, see
     * {@see lines()}), then `client` and `job`.
     *
     * @param array<string, mixed> $entry
     */
    public static function line(array $entry, ?string $client, ?int $job): string
    {
        unset($entry['branches']);
        $extra = [];
        if ($client !== null) {
            $extra['client'] = $client;
        }
        if ($job !== null) {
            $extra['job'] = $job;
        }

        return Json::encode([...$entry, ...$extra], 'runs.jsonl line');
    }

    /** A failure file's path from the repo root, as the kit wrote it; null when it isn't a safe one. */
    public static function safePath(mixed $path): ?string
    {
        if (!is_string($path) || preg_match(self::SAFE_PATH, $path) !== 1 || in_array('..', explode('/', $path), true)) {
            return null;
        }

        return $path;
    }

    /** @return array{int, int} lines and failure files written */
    private function exportProject(Project $project, string $dir): array
    {
        $directory = "{$project->repoPath}/{$dir}";
        $lines = 0;
        $files = 0;
        /** @var array<int, string> $clientNames */
        $clientNames = [];
        // Read, append and mark under the database's write lock: the ticker, `farm export` and the
        // dashboard's Sync may run at the same moment, and each line must be written once
        while ($this->store->transaction(function () use ($project, $directory, &$lines, &$files, &$clientNames): bool {
            $batch = $this->results->unexportedOf($project->id, self::CHUNK);
            if ($batch === []) {
                return false;
            }
            $text = '';
            $jobIds = [];
            foreach ($batch as $result) {
                $jobIds[] = $result->jobId;
                if ($result->entry === null) {
                    continue; // a pass or fail always has one (§4.2); nothing to write if the data says otherwise
                }
                $files += $this->writeFailureText($project, $result) ? 1 : 0;
                $name = $clientNames[$result->clientId] ??= $this->clients->get($result->clientId)->name ?? "client-{$result->clientId}";
                foreach (self::lines($result->entry, $name, $result->jobId) as $line) {
                    $text .= $line;
                    $lines++;
                }
            }
            self::ensureDir($directory);
            if ($text !== '' && @file_put_contents("{$directory}/runs.jsonl", $text, FILE_APPEND | LOCK_EX) === false) {
                throw new \RuntimeException("Cannot append to {$directory}/runs.jsonl");
            }
            $this->results->markExported($jobIds, $this->clock->now());

            return true;
        })) {
            // the next chunk
        }

        return [$lines, $files];
    }

    /** @return bool whether a file was written */
    private function writeFailureText(Project $project, Result $result): bool
    {
        if ($result->failureId === null) {
            return false;
        }
        $path = self::safePath($result->entry['file'] ?? null);
        if ($path === null) {
            return false;
        }
        $failure = $this->failures->get($result->failureId);
        if ($failure === null) {
            return false; // @codeCoverageIgnore
        }
        self::ensureDir(dirname("{$project->repoPath}/{$path}"));
        if (@file_put_contents("{$project->repoPath}/{$path}", $failure->text) === false) {
            throw new \RuntimeException("Cannot write {$project->repoPath}/{$path}");
        }

        return true;
    }

    /** `results.export_dir`, null when the project doesn't export. */
    private static function exportDir(Project $project): ?string
    {
        $results = $project->manifest['results'] ?? null;
        $dir = is_array($results) ? ($results['export_dir'] ?? null) : null;

        return is_string($dir) && $dir !== '' ? $dir : null;
    }

    /** Parallel workers of a local run may race to create it. */
    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}");
        }
    }

    /** Writes an event when a project's export state changes, so a 5 s ticker doesn't repeat one. */
    private function state(Project $project, string $state, EventLevel $level, string $kind, string $text): void
    {
        $key = self::STATE_KEY . $project->name;
        $before = $this->meta->get($key);
        if ($before === $state || ($before === null && $state === 'ok')) {
            return;
        }
        $this->meta->set($key, $state);
        $this->events->add(null, null, $level, $kind, $text, $this->clock->now());
    }
}
