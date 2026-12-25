<?php

declare(strict_types=1);

namespace Botfarm\Agent\Cli;

use Botfarm\Agent\Agent;
use Botfarm\Agent\Config\AgentConfig;
use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Events;
use Botfarm\Agent\Guard\Diagnostics;
use Botfarm\Agent\Guard\MemoryGuard;
use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\CurlHttp;
use Botfarm\Agent\Http\HttpClient;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Metrics\HostSampler;
use Botfarm\Agent\Metrics\Parse;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Agent\Mysql\MysqlManager;
use Botfarm\Agent\Mysql\MysqliProbe;
use Botfarm\Agent\Mysql\MysqlProbe;
use Botfarm\Agent\Runtime\Runtime;
use Botfarm\Agent\Runtime\SystemRuntime;
use Botfarm\Agent\System\LocalSystem;
use Botfarm\Agent\System\PowerSwitch;
use Botfarm\Agent\System\System;
use Botfarm\Agent\Update\SelfTest;
use Botfarm\Agent\Update\Updater;
use Botfarm\Agent\Workers\Outbox;
use Botfarm\Agent\Workers\Pool;
use Botfarm\Agent\Workers\Work;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\SystemClock;
use Botfarm\Common\Time;
use Botfarm\Common\Version;
use Botfarm\Common\Protocol\EnrollRequest;
use Botfarm\Common\Protocol\ProtocolException;

/**
 * `bin/botfarm-agent` (D-BF-9): `enroll`, `run`, `status`. `mysql` drives the MySQL manager (E2),
 * `self-test` checks a new release before the agent switches to it (E7).
 */
final class AgentCli
{
    public const int OK = 0;
    public const int FAILED = 1;
    public const int USAGE = 2;
    /** `run` can't start here, whatever the release (EX_CONFIG): the launcher doesn't count it as a crash */
    public const int CANNOT_RUN = 78;

    /** The workers of `run`: the metrics ask it for their pids */
    private ?Pool $pool = null;

    private const string USAGE_TEXT = <<<'TXT'
        Usage: botfarm-agent <command>

        Commands:
          enroll --server URL --token T --name N [--location L] [--force]
                     register this computer with the server and store its token
          run        the agent, in the foreground (what systemd and launchd run)
          status [--json]
                     what the agent is doing, from its last heartbeat; exit 1 if it isn't running
          mysql start|status|stop|restart [--json]
                     the agent's MySQL on 127.0.0.1:3307, by hand (`run` starts and watches it by itself);
                     `status` exits 1 when nothing answers
          self-test  whether this release works here: its classes load, agent.json parses, the server
                     answers. The agent runs it on a new release before switching to it

        Environment: BOTFARM_AGENT_HOME (default ~/.botfarm/agent).

        TXT;

    /**
     * @param resource $out
     * @param resource $err
     */
    public function __construct(
        private readonly System $system,
        private readonly HttpClient $http,
        private readonly Runtime $runtime,
        private readonly Clock $clock,
        private $out,
        private $err,
        private readonly ?MysqlProbe $probe = null,
    ) {
    }

    /**
     * @param list<string> $argv
     * @param resource $out STDOUT
     * @param resource $err STDERR
     */
    public static function main(array $argv, $out, $err): int
    {
        $cli = new self(new LocalSystem(), new CurlHttp(), new SystemRuntime(), new SystemClock(), $out, $err);

        return $cli->run(array_slice($argv, 1));
    }

    /** @param list<string> $args the arguments after the script's name */
    public function run(array $args): int
    {
        $command = array_shift($args);
        try {
            return match ($command) {
                'enroll' => $this->enroll(self::options($args, ['server', 'token', 'name', 'location'], ['force'])),
                'run' => $this->agent(self::options($args, [], [])),
                'status' => $this->status(self::options($args, [], ['json'])),
                'mysql' => $this->mysql($args),
                'self-test' => $this->selfTest(self::options($args, [], [])),
                null => $this->usage($this->err, self::USAGE),
                'help', '--help', '-h' => $this->usage($this->out, self::OK),
                default => throw new UsageError("Unknown command: {$command}"),
            };
        } catch (UsageError $e) {
            fwrite($this->err, "botfarm-agent: {$e->getMessage()}\n\n" . self::USAGE_TEXT);

            return self::USAGE;
        } catch (\RuntimeException | \JsonException $e) {
            fwrite($this->err, "botfarm-agent: {$e->getMessage()}\n");

            return self::FAILED;
        }
    }

    /** @param array<string, string|true> $options */
    private function enroll(array $options): int
    {
        $server = self::required($options, 'server');
        $token = self::required($options, 'token');
        $name = self::required($options, 'name');
        $home = $this->home();
        if (AgentConfig::load($home) !== null && !isset($options['force'])) {
            throw new \RuntimeException("Already enrolled ({$home->configFile()}). `enroll --force` registers this computer again, as a new client");
        }
        try {
            $server = AgentConfig::normalizeServer($server);
        } catch (\InvalidArgumentException $e) {
            throw new UsageError($e->getMessage());
        }
        $location = $options['location'] ?? null;
        $info = HostInfo::gather($this->system, $this->mysqlManager($home, new Log(null, $this->clock), new Events())->version());
        try {
            $request = new EnrollRequest(
                $token, $name, is_string($location) ? $location : null,
                $info->hostname, $info->os, $info->arch, $info->wsl, $info->cpus, $info->threads, $info->memTotalMb,
                $info->phpVersion, $info->phpExtensions, $info->mysqlVersion, Version::CURRENT, $info->user,
            );
            // The same checks the server makes, so a bad name is refused here with its own message
            EnrollRequest::fromArray($request->toArray());
        } catch (ProtocolException $e) {
            throw new UsageError($e->getMessage());
        }
        try {
            $reply = (new ServerApi($this->http, $server, null, Version::CURRENT))->enroll($request);
        } catch (ApiException $e) {
            throw new \RuntimeException($e->errorCode === 'unreachable'
                ? "Cannot reach {$server}: {$e->getMessage()}"
                : "The server refused: {$e->errorCode}: {$e->getMessage()}");
        }
        (new AgentConfig($server, $reply->clientId, $reply->token, $name))->save($home);
        fwrite($this->out, "Enrolled as client {$reply->clientId} ({$options['name']}) with {$server}\nToken saved in {$home->configFile()}\nStart the agent with: botfarm-agent run\n");

        return self::OK;
    }

    /** @param array<string, string|true> $options */
    private function agent(array $options): int
    {
        $home = $this->home();
        $config = AgentConfig::load($home);
        if ($config === null) {
            fwrite($this->err, "botfarm-agent: Not enrolled: run `botfarm-agent enroll --server URL --token T --name N` first\n");

            return self::CANNOT_RUN;
        }
        $statusFile = new StatusFile($home->statusFile());
        $other = $this->runningPid($statusFile);
        if ($other !== null && $other !== $this->runtime->pid()) {
            fwrite($this->err, "botfarm-agent: An agent already runs (pid {$other})\n");

            return self::CANNOT_RUN;
        }
        $log = new Log($home->logFile(), $this->clock);
        $log->onRecord(function (array $r): void {
            fwrite($this->err, "{$r['time']} {$r['level']} {$r['kind']} {$r['text']}\n");
        });
        $events = new Events();
        $events->listenTo($log);
        $collector = new MetricsCollector(
            $this->system,
            $home->workspaces(),
            fn() => $this->pool?->pids() ?? [],
            fn() => $this->mysqlPid($home),
            HostInfo::isWsl($this->system) ? new HostSampler($this->system, $this->clock) : null,
        );
        $api = new ServerApi($this->http, $config->server, $config->token, Version::CURRENT);

        $mysql = $this->mysqlManager($home, $log, $events);
        $workspaces = new Workspaces($home->workspaces(), $this->system, $api, $log);
        $outbox = new Outbox($home->resultsSpool());
        $host = HostInfo::gather($this->system, $mysql->version());
        $guard = new MemoryGuard($host, $this->clock, $log, $mysql->bufferPoolMb());
        $diagnostics = new Diagnostics($this->system, $this->clock, $log, $events, $home->bootIdFile());
        $this->pool = new Pool($home->batches(), $home->workerLogs(), $config->name, $outbox, $this->system, $this->clock, $log, $collector->rssMb(...));
        $work = new Work($this->pool, $outbox, $workspaces, $api, $host, $this->clock, $log, $guard);
        $updater = new Updater($home, $this->system, $api, $this->clock, $log, Version::CURRENT);

        return (new Agent($api, $collector, $events, $statusFile, $this->runtime, $this->clock, $log, $mysql, $workspaces, $work, $guard, $diagnostics, $updater, $host, new PowerSwitch($this->system)))->run();
    }

    /** @param array<string, string|true> $options */
    private function selfTest(array $options): int
    {
        $classes = (new SelfTest(dirname(__DIR__, 3), $this->http, Version::CURRENT))->run(AgentConfig::load($this->home()));
        // The Updater looks for this line
        fwrite($this->out, "{$classes} classes load, the server answers\nself-test ok: agent " . Version::CURRENT . "\n");

        return self::OK;
    }

    private function mysqlManager(AgentHome $home, Log $log, Events $events): MysqlManager
    {
        return new MysqlManager($this->system, $this->probe ?? new MysqliProbe(), $this->runtime, $this->clock, $log, $events, $home);
    }

    /** @param list<string> $args after `mysql` */
    private function mysql(array $args): int
    {
        $action = array_shift($args);
        if (!in_array($action, ['start', 'status', 'stop', 'restart'], true)) {
            throw new UsageError('mysql needs start, status, stop or restart');
        }
        $options = self::options($args, [], $action === 'status' ? ['json'] : []);
        $home = $this->home();
        $log = new Log($home->logFile(), $this->clock);
        $log->onRecord(function (array $r): void {
            fwrite($this->err, "{$r['time']} {$r['level']} {$r['kind']} {$r['text']}\n");
        });
        $mysql = $this->mysqlManager($home, $log, new Events());
        switch ($action) {
            case 'start':
                $mysql->ensureUp();
                fwrite($this->out, "MySQL ready on 127.0.0.1:" . MysqlManager::PORT . "\n");

                return self::OK;
            case 'restart':
                $running = $mysql->status()['running'];
                $mysql->ensureUp();
                if ($running) {
                    $mysql->restart();
                }
                fwrite($this->out, $running ? "MySQL restarted\n" : "MySQL was not running: started\n");

                return self::OK;
            case 'stop':
                if (!$mysql->stop()) {
                    fwrite($this->out, $mysql->status()['running']
                        ? "The MySQL on " . MysqlManager::PORT . " was not started by the agent: not touching it\n"
                        : "MySQL is not running\n");

                    return self::OK;
                }
                fwrite($this->out, "MySQL stopped\n");

                return self::OK;
            default:
                $status = $mysql->status();
                if (isset($options['json'])) {
                    fwrite($this->out, Json::encode($status, 'mysql status') . "\n");
                } else {
                    fwrite($this->out, sprintf(
                        "mysql       %s\nstarted by  %s\nversion     %s\nbinary      %s\ndata        %s\nsocket      %s\nbuffer pool %d MB\n",
                        $status['running'] ? 'answers on 127.0.0.1:' . MysqlManager::PORT : 'not running',
                        $status['pid'] !== null ? "the agent (pid {$status['pid']})" : ($status['running'] ? 'someone else' : '-'),
                        $status['version'] ?? 'unknown',
                        $status['binary'] ?? 'none found',
                        $status['data'],
                        $status['socket'],
                        $status['buffer_pool_mb'],
                    ));
                }

                return $status['running'] ? self::OK : self::FAILED;
        }
    }

    /** @param array<string, string|true> $options */
    private function status(array $options): int
    {
        $home = $this->home();
        $config = AgentConfig::load($home);
        if ($config === null) {
            fwrite($this->err, "Not enrolled. `botfarm-agent enroll --server URL --token T --name N`\n");

            return self::FAILED;
        }
        $status = (new StatusFile($home->statusFile()))->read();
        $pid = $status === null ? null : $this->runningPid(new StatusFile($home->statusFile()));
        $now = $this->clock->now()->getTimestamp();
        $okAt = is_array($status) && is_string($status['last_ok_at'] ?? null) && Time::isValid($status['last_ok_at']) ? $status['last_ok_at'] : null;
        $okAge = $okAt === null ? null : $now - Time::parse($okAt)->getTimestamp();
        $summary = [
            'name' => $config->name,
            'client_id' => $config->clientId,
            'server' => $config->server,
            'running' => $pid !== null,
            'pid' => $pid,
            'version' => $status['version'] ?? null,
            'state' => $pid === null ? null : ($status['state'] ?? null),
            'started_at' => $status['started_at'] ?? null,
            'last_ok_at' => $okAt,
            'last_ok_age_s' => $okAge,
            'last_error' => $status['last_error'] ?? null,
            'metrics' => $status['metrics'] ?? null,
            'unreadable' => $status['unreadable'] ?? [],
        ];
        if (isset($options['json'])) {
            fwrite($this->out, Json::encode($summary, 'status') . "\n");
        } else {
            $metrics = is_array($summary['metrics']) ? $summary['metrics'] : [];
            fwrite($this->out, sprintf(
                "client      %s (id %d)\nserver      %s\nagent       %s\nserver seen %s\nmemory      %s\nlast error  %s\n",
                $config->name, $config->clientId, $config->server,
                $pid === null ? 'not running' : "running (pid {$pid}), state {$summary['state']}, version {$summary['version']}",
                $okAge === null ? 'never' : "{$okAge} s ago",
                isset($metrics['mem_avail_mb'], $metrics['mem_total_mb']) ? "{$metrics['mem_avail_mb']} of {$metrics['mem_total_mb']} MB available" : 'unknown',
                $summary['last_error'] ?? 'none',
            ));
        }

        return $pid !== null ? self::OK : self::FAILED;
    }

    /** The pid in status.json, if that process still runs and has not said goodbye. */
    private function runningPid(StatusFile $file): ?int
    {
        $status = $file->read();
        $pid = $status['pid'] ?? null;
        if (!is_int($pid) || ($status['state'] ?? null) === 'stopping') {
            return null;
        }

        if (!$this->system->alive($pid)) {
            return null;
        }
        // After a crash or a power cut the pid may be another program's by now, and the agent would
        // never start again. When ps can't tell, it is taken for an agent
        $command = $this->system->run(['ps', '-o', 'args=', '-p', (string) $pid]);

        return $command === null || str_contains($command, 'botfarm-agent') ? $pid : null;
    }

    private function mysqlPid(AgentHome $home): ?int
    {
        $pid = Parse::integer($this->system->readFile($home->mysqlPidFile()) ?? '');

        return $pid !== null && $this->system->alive($pid) ? $pid : null;
    }

    private function home(): AgentHome
    {
        return AgentHome::fromEnv(fn(string $name) => $this->system->env($name));
    }

    /**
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
            if (preg_match('/^--([a-z-]+)(?:=(.*))?$/Ds', $arg, $m) !== 1 || !in_array($m[1], [...$valued, ...$flags], true)) {
                throw new UsageError("Unexpected argument: {$arg}");
            }
            if (in_array($m[1], $flags, true)) {
                if (isset($m[2])) {
                    throw new UsageError("--{$m[1]} takes no value");
                }
                $options[$m[1]] = true;
            } elseif (isset($m[2])) {
                $options[$m[1]] = $m[2];
            } elseif ($args === []) {
                throw new UsageError("--{$m[1]} needs a value");
            } else {
                $options[$m[1]] = array_shift($args);
            }
        }

        return $options;
    }

    /** @param array<string, string|true> $options */
    private static function required(array $options, string $name): string
    {
        $value = $options[$name] ?? null;

        return is_string($value) ? $value : throw new UsageError("enroll needs --{$name}");
    }

    /** @param resource $stream */
    private function usage($stream, int $code): int
    {
        fwrite($stream, self::USAGE_TEXT);

        return $code;
    }
}
