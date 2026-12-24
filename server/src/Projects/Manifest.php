<?php

declare(strict_types=1);

namespace Botfarm\Server\Projects;

use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Common\Protocol\Reader;

/**
 * Validates a game repo's `botfarm.json` against §4.1 and fills in what it leaves out.
 *
 * A typo is an error, not something ignored: an unknown key is rejected at every level, so
 * `"job_timeout"` doesn't silently leave the default in place. The first problem found is
 * reported, with the path of the bad field (`botfarm.json: bot.worker: expected an array, got
 * "phpunit"`).
 *
 * What the result keeps is what `ProjectRules` and the agent read: every key of §4.1 is present,
 * with its default when the file doesn't say.
 */
final class Manifest
{
    public const string FILE = 'botfarm.json';

    public const int DEFAULT_BATCH_SIZE = 10;
    public const int DEFAULT_JOB_TIMEOUT_S = 1800;
    public const int DEFAULT_WORKER_BUDGET_MB = 300;

    private const string NAME = '/^[a-z0-9][a-z0-9-]*$/D';
    private const string ENV_KEY = '/^[A-Z_][A-Z0-9_]*$/D';
    private const string SCHEMA_PREFIX = '/^[A-Za-z0-9_]{1,40}$/D';
    private const string VERSION = '/^\s*(>=|<=|>|<|==|=|!=)?\s*\d+(?:\.\d+)*\s*$/D';
    private const string EXTENSION = '/^[A-Za-z0-9_]+$/D';

    /**
     * @param mixed $data the decoded file
     * @return array<string, mixed> the manifest with its defaults, ready to store
     * @throws ProtocolException
     */
    public static function parse(mixed $data): array
    {
        $root = Reader::of($data, self::FILE, ['name', 'title', 'requires', 'bundle', 'bot', 'results', 'replay'], true);

        $requires = self::section($root, 'requires', ['php', 'extensions', 'mysql'], ['extensions' => []]);
        $bundle = self::section($root, 'bundle', ['exclude'], ['exclude' => []]);
        $bot = self::section($root, 'bot', [
            'list', 'worker', 'batch_size', 'job_timeout_s', 'worker_budget_mb', 'schema_prefix', 'env', 'env_allowed',
        ], ['batch_size' => self::DEFAULT_BATCH_SIZE, 'job_timeout_s' => self::DEFAULT_JOB_TIMEOUT_S,
            'worker_budget_mb' => self::DEFAULT_WORKER_BUDGET_MB, 'env' => [], 'env_allowed' => []], required: true);
        $results = self::section($root, 'results', ['export_dir', 'tally', 'splits', 'import'], ['export_dir' => null, 'tally' => [], 'splits' => [], 'import' => null]);

        return [
            'name' => $root->string('name', self::NAME),
            'title' => self::nonEmptyOrNull($root, 'title'),
            'requires' => [
                'php' => self::versionOrNull($requires, 'php'),
                'extensions' => $requires->listOf('extensions', fn(mixed $v, string $p) => Reader::checkString($v, $p, self::EXTENSION)),
                'mysql' => self::versionOrNull($requires, 'mysql'),
            ],
            'bundle' => [
                'exclude' => $bundle->listOf('exclude', fn(mixed $v, string $p) => self::path($v, $p)),
            ],
            'bot' => [
                'list' => self::command($bot, 'list'),
                'worker' => self::command($bot, 'worker'),
                'batch_size' => $bot->int('batch_size', 1),
                'job_timeout_s' => $bot->int('job_timeout_s', 1),
                'worker_budget_mb' => $bot->int('worker_budget_mb', 1),
                'schema_prefix' => $bot->string('schema_prefix', self::SCHEMA_PREFIX),
                'env' => $bot->mapOf('env', fn(mixed $v, string $p) => Reader::checkString($v, $p, null), self::ENV_KEY),
                'env_allowed' => $bot->listOf('env_allowed', fn(mixed $v, string $p) => Reader::checkString($v, $p, self::ENV_KEY)),
            ],
            'results' => [
                'export_dir' => self::exportDir($results),
                'tally' => $results->listOf('tally', fn(mixed $v, string $p) => self::nonEmpty($v, $p)),
                'splits' => $results->mapOf('splits', fn(mixed $v, string $p) => self::split($v, $p)),
                'import' => self::importRule($results),
            ],
            'replay' => self::nonEmptyOrNull($root, 'replay'),
        ];
    }

    /**
     * An optional object (or a required one), read with unknown keys rejected and defaults filled.
     *
     * @param list<string> $known
     * @param array<string, mixed> $defaults
     */
    private static function section(Reader $root, string $key, array $known, array $defaults, bool $required = false): Reader
    {
        $raw = $required ? $root->object($key) : ($root->objectOrNull($key, true) ?? []);

        return Reader::of($raw + $defaults, $root->path($key), $known, true);
    }

    private static function nonEmptyOrNull(Reader $r, string $key): ?string
    {
        $value = $r->stringOrNull($key, true);

        return $value === null ? null : self::nonEmpty($value, $r->path($key));
    }

    private static function nonEmpty(mixed $value, string $path): string
    {
        $text = Reader::checkString($value, $path, null);
        if (trim($text) === '') {
            throw new ProtocolException("{$path}: must not be empty");
        }

        return $text;
    }

    /** `requires.php` and `requires.mysql`: a constraint `Requirements` can read. */
    private static function versionOrNull(Reader $r, string $key): ?string
    {
        $value = $r->stringOrNull($key, true);
        if ($value !== null && preg_match(self::VERSION, $value) !== 1) {
            throw new ProtocolException("{$r->path($key)}: expected a version like \"8.4\" or \">=8.4\", got \"{$value}\"");
        }

        return $value;
    }

    /** A path inside the repo, relative: `img/`, `tools/bot-runs/`. It goes into a git pathspec. */
    private static function path(mixed $value, string $path): string
    {
        $text = self::nonEmpty($value, $path);
        if (str_starts_with($text, '/') || str_starts_with($text, ':') || in_array('..', explode('/', $text), true)) {
            throw new ProtocolException("{$path}: \"{$text}\" must be a path inside the repo, like \"img/\" (not absolute, not starting with \":\", no \"..\")");
        }

        return $text;
    }

    /** `export_dir`: a path inside the repo, or null for no export (D-BF-7). */
    private static function exportDir(Reader $results): ?string
    {
        $value = $results->stringOrNull('export_dir', true);

        return $value === null ? null : self::path($value, $results->path('export_dir'));
    }

    /**
     * `results.import` (C4): how to name a game from a `runs.jsonl` line, as `bot.list` names it.
     * `name` is a template whose `{key}` parts are the line's fields; `data` lists the fields that
     * make the PHPUnit data set, in order. A part in `[…]` is left out when a field in it is null or
     * missing in the line. `labels` says how a field's values read in the name, an empty
     * one that the value isn't named. Null: the project can't import its history.
     *
     * @return ?array{name: string, data: list<string>, labels: array<string, array<string, string>>}
     */
    private static function importRule(Reader $results): ?array
    {
        $raw = $results->objectOrNull('import', true);
        if ($raw === null) {
            return null;
        }
        $import = Reader::of($raw + ['labels' => []], $results->path('import'), ['name', 'data', 'labels'], true);
        $name = self::nonEmpty($import->string('name'), $import->path('name'));
        if (preg_match('/\{[A-Za-z_][A-Za-z0-9_]*\}/', $name) !== 1) {
            throw new ProtocolException("{$import->path('name')}: must name the game from the line's fields, like \"{players}p {variant}, seed {seed}\", got \"{$name}\"");
        }
        $labels = [];
        $fields = Reader::of($import->object('labels'), $import->path('labels'), [], false);
        foreach (array_keys($import->object('labels')) as $field) {
            if (!str_contains($name, "{{$field}}")) {
                throw new ProtocolException("{$fields->path($field)}: the name has no {{$field}}");
            }
            $labels[$field] = $fields->mapOf($field, fn(mixed $v, string $p) => Reader::checkString($v, $p, null));
        }

        return [
            'name' => $name,
            'data' => $import->listOf('data', fn(mixed $v, string $p) => Reader::checkString($v, $p, '/^[A-Za-z_][A-Za-z0-9_]*$/D')),
            'labels' => $labels,
        ];
    }

    /**
     * `bot.list` and `bot.worker`: an argv. Never a shell string, so there is no quoting to get
     * wrong on any client (§1: cmd.exe cut commands at 8191 characters).
     *
     * @return non-empty-list<string>
     */
    private static function command(Reader $bot, string $key): array
    {
        $command = $bot->listOf($key, fn(mixed $v, string $p) => self::nonEmpty($v, $p));
        if ($command === []) {
            throw new ProtocolException("{$bot->path($key)}: must name a program, like [\"php\", \"vendor/bin/phpunit\"]");
        }

        return $command;
    }

    private static function split(mixed $value, string $path): string
    {
        $text = self::nonEmpty($value, $path);
        SplitExpression::parse($text, $path);

        return $text;
    }
}
