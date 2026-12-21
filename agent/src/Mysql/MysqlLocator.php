<?php

declare(strict_types=1);

namespace Botfarm\Agent\Mysql;

use Botfarm\Agent\System\System;

/**
 * Finds `mysqld` (PLAN.md §7.2 E2), in the order of the games' `start-db.sh`, with the farm's own
 * places first:
 *   1. `$BOTFARM_MYSQLD`, which must work if it is set;
 *   2. `~/.botfarm/mysql/bin/mysqld`, the installer's (H2);
 *   3. Homebrew's `mysql@8.4`, on a Mac (Apple silicon, then Intel);
 *   4. what the games' scripts unpacked before the farm: Robinson's Percona Server 8.4.4-4
 *      (`~/.rc-test-mysql/percona`, Studio's build) and Nemesis's tarball (`~/mysql-8.4`);
 *   5. `mysqld` on the PATH.
 * The two libraries (libaio, libnuma) that couldn't be installed system-wide live in a `lib/`
 * beside the data of the installer's MySQL or of the old scripts: they go to LD_LIBRARY_PATH.
 */
final class MysqlLocator
{
    public function __construct(private readonly System $system)
    {
    }

    /** @throws \RuntimeException when there is none */
    public function find(MysqlPaths $paths): MysqlBinary
    {
        $home = rtrim($this->system->env('HOME') ?? '', '/');
        $named = $this->system->env('BOTFARM_MYSQLD');
        if ($named !== null && $named !== '') {
            if (!$this->system->isExecutable($named)) {
                throw new \RuntimeException("BOTFARM_MYSQLD names {$named}, which is not an executable file");
            }
            $mysqld = $named;
        } else {
            $mysqld = $this->search([
                "{$paths->installed}/bin/mysqld",
                '/opt/homebrew/opt/mysql@8.4/bin/mysqld',
                '/usr/local/opt/mysql@8.4/bin/mysqld',
                "{$home}/.rc-test-mysql/percona/bin/mysqld",
                "{$home}/mysql-8.4/bin/mysqld",
            ]) ?? $this->onPath();
        }
        if ($mysqld === null) {
            throw new \RuntimeException('No mysqld found: brew install mysql@8.4 (Mac), or name one in BOTFARM_MYSQLD');
        }
        $client = dirname($mysqld) . '/mysql';
        $libs = array_values(array_filter(
            ["{$paths->installed}/lib", "{$home}/.rc-test-mysql/lib"],
            fn(string $dir) => $this->system->isDir($dir),
        ));
        $inherited = $this->system->env('LD_LIBRARY_PATH') ?? '';
        if ($libs !== [] && $inherited !== '') {
            $libs[] = $inherited; // after ours, as the scripts did
        }

        return new MysqlBinary($mysqld, $this->system->isExecutable($client) ? $client : 'mysql', $libs);
    }

    /** @param list<string> $candidates */
    private function search(array $candidates): ?string
    {
        foreach ($candidates as $path) {
            if ($this->system->isExecutable($path)) {
                return $path;
            }
        }

        return null;
    }

    private function onPath(): ?string
    {
        $path = trim($this->system->run(['sh', '-c', 'command -v mysqld']) ?? '');

        return $path === '' ? null : $path;
    }
}
