<?php

declare(strict_types=1);

namespace Botfarm\Agent\Mysql;

use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\System\System;

/** Where the agent's MySQL keeps its files (PLAN.md §7.2 E2). */
final readonly class MysqlPaths
{
    public function __construct(
        /** socket, logs, pid file: `~/.botfarm/agent/mysql` */
        public string $root,
        public string $data,
        /** the installer's MySQL: `~/.botfarm/mysql` (H2), next to the agent's home, not inside it */
        public string $installed,
    ) {
    }

    /**
     * On Linux (the bot's other computer, in WSL) the data lives in RAM: a bot run wrote 400 MB and
     * flushed 86 times a second there, and the laptop's old, nearly full SSD answered flushes in up
     * to 197 s after a few hours, which froze WSL (Hyper-V-StorageVSP events on ext4.vhdx). It is
     * ~0.5 GB, all throwaway; gone at each WSL restart, it is initialized again. On macOS the SSD
     * is fast and the data stays under the agent's home. `BOTFARM_MYSQL_DATA` overrides both.
     */
    public static function choose(AgentHome $home, System $system): self
    {
        $root = "{$home->dir}/mysql";
        $override = $system->env('BOTFARM_MYSQL_DATA');
        if ($override !== null && $override !== '') {
            $data = rtrim($override, '/');
        } elseif ($system->family() === 'linux' && $system->isDir('/dev/shm')) {
            $data = '/dev/shm/botfarm-mysql';
        } else {
            $data = "{$root}/data";
        }

        return new self($root, $data, dirname($home->dir) . '/mysql');
    }

    public function socket(): string
    {
        return "{$this->root}/mysql.sock";
    }

    public function pidFile(): string
    {
        return "{$this->root}/mysqld.pid";
    }

    public function log(): string
    {
        return "{$this->root}/mysqld.log";
    }

    public function initLog(): string
    {
        return "{$this->root}/init.log";
    }
}
