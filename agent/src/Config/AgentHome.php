<?php

declare(strict_types=1);

namespace Botfarm\Agent\Config;

/** `~/.botfarm/agent/` (PLAN.md §7.2): where the agent keeps everything. `BOTFARM_AGENT_HOME` moves it. */
final readonly class AgentHome
{
    public function __construct(public string $dir)
    {
    }

    /** @param \Closure(string): ?string $env */
    public static function fromEnv(\Closure $env): self
    {
        $home = $env('BOTFARM_AGENT_HOME');
        if ($home !== null && $home !== '') {
            return new self(rtrim($home, '/'));
        }
        $user = $env('HOME');
        if ($user === null || $user === '') {
            throw new \RuntimeException('Neither BOTFARM_AGENT_HOME nor HOME is set: no place for the agent\'s files');
        }

        return new self(rtrim($user, '/') . '/.botfarm/agent');
    }

    public function configFile(): string
    {
        return "{$this->dir}/agent.json";
    }

    public function statusFile(): string
    {
        return "{$this->dir}/status.json";
    }

    public function bootIdFile(): string
    {
        return "{$this->dir}/boot-id";
    }

    public function logFile(): string
    {
        return "{$this->dir}/logs/agent.log";
    }

    public function workspaces(): string
    {
        return "{$this->dir}/workspaces";
    }

    /** The batches' jobs and results files */
    public function batches(): string
    {
        return "{$this->dir}/spool/batches";
    }

    public function resultsSpool(): string
    {
        return "{$this->dir}/spool/results.jsonl";
    }

    public function workerLogs(): string
    {
        return "{$this->dir}/logs/workers";
    }

    public function releases(): string
    {
        return "{$this->dir}/releases";
    }

    public function release(string $version): string
    {
        return "{$this->releases()}/{$version}";
    }

    /** Symlink to the release the launcher runs */
    public function current(): string
    {
        return "{$this->dir}/current";
    }

    /** Symlink to the release before it, for the launcher's rollback */
    public function previous(): string
    {
        return "{$this->dir}/previous";
    }

    /** Written by the launcher when it goes back; `agent/bin/launcher` has the same name in it */
    public function rollbackFile(): string
    {
        return "{$this->dir}/rollback";
    }

    public function rolledBackFile(): string
    {
        return "{$this->dir}/rolled-back";
    }

    public function mysqlPidFile(): string
    {
        return "{$this->dir}/mysql/mysqld.pid";
    }
}
