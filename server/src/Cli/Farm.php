<?php

declare(strict_types=1);

namespace Botfarm\Server\Cli;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\SystemClock;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Http\App;
use Botfarm\Server\Projects\ProjectError;
use Botfarm\Server\Projects\ProjectRegistry;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Store;

/**
 * `bin/farm`, the server-side CLI (D-BF-9). It runs on the Mac and works on `state.db` directly,
 * through the same classes the endpoints use, so it works while the server is stopped (Pavel,
 * 2026-12-05). `--json` gives output for Claude.
 */
final class Farm
{
    public const int OK = 0;
    public const int FAILED = 1;
    public const int USAGE = 2;

    private const string USAGE_TEXT = <<<'TXT'
        Usage: farm <command> [options]

        Commands:
          enroll-token [--ttl 24h] [--server URL] [--json]
              A one-time token for a new client, and the command that installs and enrolls it.
              --ttl     how long it stays valid: <n>s, <n>m, <n>h or <n>d (default 24h)
              --server  the URL clients reach this server at (default $BOTFARM_SERVER_URL)

          project add <path> [--json]
              Register the game repo at <path>: reads and validates its botfarm.json.
          project list [--json]
          project show <name> [--json]
          project refresh <name> [--path <new-dir>] [--json]
              Re-read the manifest from the repo. Runs keep the manifest they started with.
              --path  the repo has moved: point the project (and its history) at <new-dir>

        TXT;

    /**
     * @param resource $out
     * @param resource $err
     * @param array<string, mixed> $env `getenv()`
     */
    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly array $env,
        private $out,
        private $err,
    ) {
    }

    /**
     * What `bin/farm` runs.
     *
     * @param list<string> $argv
     * @param array<string, mixed> $env
     * @param resource $out STDOUT
     * @param resource $err STDERR
     */
    public static function main(array $argv, array $env, $out, $err): int
    {
        $clock = new SystemClock();

        return (new self(App::openStore($env, $clock), $clock, $env, $out, $err))->run(array_slice($argv, 1));
    }

    /** @param list<string> $args the arguments after the script's name */
    public function run(array $args): int
    {
        $command = array_shift($args);
        try {
            return match ($command) {
                'enroll-token' => $this->enrollToken(self::options($args, ['ttl', 'server'], ['json'])),
                'project' => $this->project($args),
                null, 'help', '--help', '-h' => $this->usage($command === null ? $this->err : $this->out, $command === null ? self::USAGE : self::OK),
                default => throw new UsageError("Unknown command: {$command}"),
            };
        } catch (UsageError $e) {
            fwrite($this->err, "farm: {$e->getMessage()}\n\n" . self::USAGE_TEXT);

            return self::USAGE;
        } catch (ProjectError $e) {
            fwrite($this->err, "farm: {$e->getMessage()}\n");

            return self::FAILED;
        }
    }

    /** @param list<string> $args after `project` */
    private function project(array $args): int
    {
        $sub = array_shift($args);
        $registry = new ProjectRegistry(new Projects($this->store), $this->clock);
        if ($sub === 'list') {
            $json = isset(self::options($args, [], ['json'])['json']);
            $projects = $registry->all();
            if ($json) {
                fwrite($this->out, Json::encode(array_map(self::projectJson(...), $projects), 'project list') . "\n");
            } elseif ($projects === []) {
                fwrite($this->out, "No projects. Register one with `farm project add <path>`.\n");
            } else {
                foreach ($projects as $p) {
                    fwrite($this->out, sprintf("%-20s %-32s %s\n", $p->name, $p->title ?? '', $p->repoPath));
                }
            }

            return self::OK;
        }
        if (!in_array($sub, ['add', 'show', 'refresh'], true)) {
            throw new UsageError($sub === null ? 'project needs add, list, show or refresh' : "Unknown project command: {$sub}");
        }
        $what = $sub === 'add' ? 'path' : 'name';
        $argument = array_shift($args);
        if ($argument === null || str_starts_with($argument, '--')) {
            throw new UsageError("project {$sub} needs a {$what}");
        }
        $options = self::options($args, $sub === 'refresh' ? ['path'] : [], ['json']);
        $json = isset($options['json']);

        if ($sub === 'show') {
            return $this->printProject($registry->get($argument), $json, null);
        }
        if ($sub === 'refresh') {
            [$project, $changed] = $registry->refresh($argument, self::string($options, 'path'));

            return $this->printProject($project, $json, $changed);
        }

        return $this->printProject($registry->add($argument), $json, null);
    }

    /** @param ?list<string> $changed what a refresh changed, null when it wasn't one */
    private function printProject(Project $p, bool $json, ?array $changed): int
    {
        if ($json) {
            fwrite($this->out, Json::encode(self::projectJson($p) + ($changed === null ? [] : ['changed' => $changed]), 'project') . "\n");

            return self::OK;
        }
        $bot = self::section($p->manifest, 'bot');
        $requires = self::section($p->manifest, 'requires');
        $results = self::section($p->manifest, 'results');
        $needs = array_filter([
            isset($requires['php']) ? 'php ' . self::text($requires['php']) : null,
            isset($requires['mysql']) ? 'mysql ' . self::text($requires['mysql']) : null,
            self::list($requires['extensions'] ?? null) !== '' ? 'extensions ' . self::list($requires['extensions'] ?? null) : null,
        ]);
        $lines = [
            ($changed === null ? '' : ($changed === [] ? 'Unchanged: ' : 'Refreshed (' . implode(', ', $changed) . '): ')) . "{$p->name}" . ($p->title === null ? '' : " · {$p->title}"),
            ['repo', $p->repoPath],
            ['added', Time::format($p->addedAt)],
            ['requires', $needs === [] ? 'nothing' : implode('; ', $needs)],
            ['list', self::list($bot['list'] ?? null, ' ')],
            ['worker', self::list($bot['worker'] ?? null, ' ')],
            ['batch', self::text($bot['batch_size'] ?? null) . ' games, ' . self::text($bot['job_timeout_s'] ?? null) . ' s per game, ~' . self::text($bot['worker_budget_mb'] ?? null) . ' MB per worker'],
            ['schema', self::text($bot['schema_prefix'] ?? null)],
            ['export', self::text($results['export_dir'] ?? null, 'off')],
            ['tally', self::list($results['tally'] ?? null) === '' ? 'round, end (default)' : self::list($results['tally'] ?? null)],
        ];
        foreach ($lines as $line) {
            fwrite($this->out, is_string($line) ? "{$line}\n" : sprintf("  %-9s %s\n", $line[0], $line[1]));
        }

        return self::OK;
    }

    /** @return array<string, mixed> */
    private static function projectJson(Project $p): array
    {
        return ['name' => $p->name, 'title' => $p->title, 'repo_path' => $p->repoPath, 'added_at' => Time::format($p->addedAt), 'manifest' => $p->manifest];
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private static function section(array $manifest, string $key): array
    {
        $value = $manifest[$key] ?? null;

        /** @var array<string, mixed> */
        return is_array($value) ? $value : [];
    }

    private static function text(mixed $value, string $none = ''): string
    {
        return is_scalar($value) ? (string) $value : $none;
    }

    private static function list(mixed $value, string $glue = ', '): string
    {
        return is_array($value) ? implode($glue, array_map(static fn(mixed $v): string => self::text($v), $value)) : '';
    }

    /** @param array<string, string|true> $options */
    private function enrollToken(array $options): int
    {
        $ttl = self::seconds(self::string($options, 'ttl') ?? '24h');
        $server = self::string($options, 'server') ?? (is_string($this->env['BOTFARM_SERVER_URL'] ?? null) ? $this->env['BOTFARM_SERVER_URL'] : '');
        if ($server === '') {
            // A client can't reach the Mac's localhost; B5/H1 learn the Tailscale name by themselves
            $server = 'http://localhost:8787';
            fwrite($this->err, "farm: no --server or BOTFARM_SERVER_URL; using {$server}, which only this Mac can reach\n");
        }
        if (preg_match('#^https?://[^/\s]+/?$#', $server) !== 1) {
            throw new UsageError("--server must be like http://mac.tailnet.ts.net:8787, got \"{$server}\"");
        }
        $server = rtrim($server, '/');

        $created = (new Enrollment($this->store, $this->clock))->createToken($ttl);
        $token = $created['token'];
        $expires = Time::format($created['expires_at']);
        $install = "curl -fsSL '{$server}/install.sh?token={$token}' | bash";
        $enroll = "botfarm-agent enroll --server {$server} --token {$token} --name <name> [--location <where>]";

        if (isset($options['json'])) {
            fwrite($this->out, Json::encode(['token' => $token, 'expires_at' => $expires, 'install' => $install, 'enroll' => $enroll], 'enroll-token') . "\n");
        } else {
            fwrite($this->out, <<<TXT
                Enroll token, valid once until {$expires}:
                  {$token}

                Install and enroll a Linux or WSL client:
                  {$install}

                Or enroll an agent that is already installed:
                  {$enroll}

                TXT);
        }

        return self::OK;
    }

    /** @param resource $stream */
    private function usage($stream, int $code): int
    {
        fwrite($stream, self::USAGE_TEXT);

        return $code;
    }

    /**
     * `--name value`, `--name=value`, and flags.
     *
     * @param list<string> $args
     * @param list<string> $valued options that take a value
     * @param list<string> $flags options that don't
     * @return array<string, string|true>
     */
    private static function options(array $args, array $valued, array $flags): array
    {
        $options = [];
        while ($args !== []) {
            $arg = array_shift($args);
            if (preg_match('/^--([a-z][a-z-]*)(?:=(.*))?$/s', $arg, $m) !== 1) {
                throw new UsageError("Unexpected argument: {$arg}");
            }
            $name = $m[1];
            if (in_array($name, $flags, true) && !isset($m[2])) {
                $options[$name] = true;
            } elseif (in_array($name, $valued, true)) {
                $value = $m[2] ?? array_shift($args) ?? throw new UsageError("--{$name} needs a value");
                $options[$name] = $value;
            } else {
                throw new UsageError("Unknown option: --{$name}");
            }
        }

        return $options;
    }

    /** @param array<string, string|true> $options */
    private static function string(array $options, string $name): ?string
    {
        $value = $options[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /** `90s`, `30m`, `24h`, `7d` → seconds */
    private static function seconds(string $text): int
    {
        if (preg_match('/^([1-9]\d{0,5})([smhd])$/D', $text, $m) !== 1) {
            throw new UsageError("--ttl must be like 30m, 24h or 7d, got \"{$text}\"");
        }

        return (int) $m[1] * ['s' => 1, 'm' => 60, 'h' => 3600, 'd' => 86400][$m[2]];
    }
}
