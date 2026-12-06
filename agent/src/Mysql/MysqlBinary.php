<?php

declare(strict_types=1);

namespace Botfarm\Agent\Mysql;

/** A `mysqld` found on this computer, with its `mysql` client and the libraries it needs. */
final readonly class MysqlBinary
{
    /** @param list<string> $libDirs directories for LD_LIBRARY_PATH (libaio, libnuma unpacked beside the server) */
    public function __construct(
        public string $mysqld,
        public string $client,
        public array $libDirs = [],
    ) {
    }

    /**
     * A command with the library path set for it, if there is one. `env` does it, so no shell
     * quoting is involved.
     *
     * @param list<string> $command
     * @return list<string>
     */
    public function wrap(array $command): array
    {
        return $this->libDirs === [] ? $command : ['env', 'LD_LIBRARY_PATH=' . implode(':', $this->libDirs), ...$command];
    }

    /** "8.4.4" or Percona's "8.4.4-4" from `mysqld --version`'s "… Ver 8.4.4-4 for Linux on x86_64 …". */
    public static function parseVersion(string $text): ?string
    {
        return preg_match('/\bVer (\d+\.\d+\.\d+(?:-\d+)?)/', $text, $m) === 1 ? $m[1] : null;
    }
}
