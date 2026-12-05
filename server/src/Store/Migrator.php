<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Clock;
use Botfarm\Common\Time;

/**
 * Applies `server/migrations/NNN_name.sql` in order, each in its own transaction, and records each
 * in `server_meta` as `migration.NNN_name` → the time it was applied. Running it again applies
 * only what is new, so the server runs it on every start.
 *
 * Migration 001 creates `server_meta` itself, so "no server_meta table" means "nothing applied".
 */
final class Migrator
{
    public const string DIR = __DIR__ . '/../../migrations';

    private const string KEY_PREFIX = 'migration.';

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly string $dir = self::DIR,
    ) {
    }

    /**
     * @return list<string> the migrations applied by this call, by name (`001_init`)
     * @throws StoreException on a badly named or duplicate file, or a database newer than the code
     * @throws \PDOException when a migration's SQL fails (that migration is rolled back)
     */
    public function migrate(): array
    {
        $available = $this->available();
        $applied = $this->applied();
        $unknown = array_diff($applied, array_keys($available));
        if ($unknown !== []) {
            throw new StoreException(
                'The database has migrations this code does not know (' . implode(', ', $unknown)
                . '): it was used by a newer botfarm. Update the code instead of running this one.',
            );
        }

        $done = [];
        foreach ($available as $name => $file) {
            if (in_array($name, $applied, true)) {
                continue;
            }
            $sql = file_get_contents($file);
            if ($sql === false) {
                throw new StoreException("Cannot read migration {$file}"); // @codeCoverageIgnore
            }
            $this->store->transaction(function (Store $store) use ($name, $sql): void {
                $store->script($sql);
                (new Meta($store))->set(self::KEY_PREFIX . $name, Time::format($this->clock->now()));
            });
            $done[] = $name;
        }

        return $done;
    }

    /** @return list<string> applied migrations, by name, in order */
    public function applied(): array
    {
        $hasMeta = $this->store->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'server_meta'");
        if ($hasMeta === null) {
            return [];
        }
        return array_map(
            static fn(string $key): string => substr($key, strlen(self::KEY_PREFIX)),
            array_keys((new Meta($this->store))->withPrefix(self::KEY_PREFIX)),
        );
    }

    /**
     * @return array<string, string> name → file, in order
     * @throws StoreException
     */
    public function available(): array
    {
        $files = glob("{$this->dir}/*.sql");
        if ($files === false || $files === []) {
            throw new StoreException("No migrations in {$this->dir}");
        }
        sort($files, SORT_STRING);
        $byName = [];
        $numbers = [];
        foreach ($files as $file) {
            $name = basename($file, '.sql');
            if (preg_match('/^(\d{3})_[a-z0-9_]+$/', $name, $m) !== 1) {
                throw new StoreException("Migration file {$file} is not named NNN_lowercase_name.sql");
            }
            if (isset($numbers[$m[1]])) {
                throw new StoreException("Two migrations numbered {$m[1]}: {$numbers[$m[1]]} and {$name}");
            }
            $numbers[$m[1]] = $name;
            $byName[$name] = $file;
        }

        return $byName;
    }
}
