<?php

declare(strict_types=1);

namespace Botfarm\Server\Cli;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\SystemClock;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Http\App;
use Botfarm\Server\Store\Store;

/**
 * `bin/farm`, the server-side CLI (D-BF-9). It runs on the Mac and works on `state.db` directly,
 * through the same classes the endpoints use, so it works while the server is stopped (Pavel,
 * 2026-12-05). `--json` gives output for Claude.
 */
final class Farm
{
    public const int OK = 0;
    public const int USAGE = 2;

    private const string USAGE_TEXT = <<<'TXT'
        Usage: farm <command> [options]

        Commands:
          enroll-token [--ttl 24h] [--server URL] [--json]
              A one-time token for a new client, and the command that installs and enrolls it.
              --ttl     how long it stays valid: <n>s, <n>m, <n>h or <n>d (default 24h)
              --server  the URL clients reach this server at (default $BOTFARM_SERVER_URL)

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
                null, 'help', '--help', '-h' => $this->usage($command === null ? $this->err : $this->out, $command === null ? self::USAGE : self::OK),
                default => throw new UsageError("Unknown command: {$command}"),
            };
        } catch (UsageError $e) {
            fwrite($this->err, "farm: {$e->getMessage()}\n\n" . self::USAGE_TEXT);

            return self::USAGE;
        }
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
