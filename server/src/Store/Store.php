<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Json;

/**
 * The server's one database: SQLite in `~/.botfarm/server/state.db` (PLAN.md D-BF-2).
 *
 * A thin layer over PDO. Repositories hold the SQL; this class only opens the file with the farm's
 * PRAGMAs, binds parameters by type, and runs transactions.
 *
 * @phpstan-type Params array<int|string, scalar|Blob|null>
 */
final class Store
{
    /** How long a writer waits for another one before SQLITE_BUSY (D-BF-2). */
    public const int BUSY_TIMEOUT_MS = 5000;

    /** Open transactions: 0 = none, 1 = BEGIN, 2+ = savepoints inside it. */
    private int $depth = 0;

    private function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * Opens (and creates) the database file, creating its directory first.
     *
     * @throws StoreException when the directory can't be made or WAL can't be turned on
     */
    public static function open(string $path): self
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new StoreException("Cannot create the database directory {$dir}");
        }
        $store = self::connect("sqlite:{$path}");
        // WAL lets the dashboard read while an agent's results are being written. It is a property
        // of the file, so a file that can't take it (a read-only directory) is an error, not a slowdown
        $mode = $store->value('PRAGMA journal_mode = WAL');
        if ($mode !== 'wal') {
            throw new StoreException("Cannot turn on WAL for {$path}: journal_mode is " . var_export($mode, true));
        }

        return $store;
    }

    /** A private in-memory database, for tests. */
    public static function memory(): self
    {
        return self::connect('sqlite::memory:');
    }

    private static function connect(string $dsn): self
    {
        $pdo = new \PDO($dsn, null, null, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_STRINGIFY_FETCHES => false,
            \PDO::ATTR_TIMEOUT => intdiv(self::BUSY_TIMEOUT_MS, 1000),
        ]);
        $pdo->exec('PRAGMA busy_timeout = ' . self::BUSY_TIMEOUT_MS);
        $pdo->exec('PRAGMA foreign_keys = ON');

        return new self($pdo);
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    /** Runs a script of several statements, without parameters (a migration). */
    public function script(string $sql): void
    {
        $this->pdo->exec($sql);
    }

    /**
     * @param Params $params
     * @return int the number of rows changed
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    /**
     * @param Params $params
     * @return int the new row's id
     */
    public function insert(string $sql, array $params = []): int
    {
        $this->run($sql, $params);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param Params $params
     * @return list<array<string, mixed>>
     */
    public function all(string $sql, array $params = []): array
    {
        /** @var list<array<string, mixed>> */
        return $this->run($sql, $params)->fetchAll();
    }

    /**
     * The rows one at a time, for a result too big to hold: read it to the end.
     *
     * @param Params $params
     * @return \Generator<int, array<string, mixed>>
     */
    public function each(string $sql, array $params = []): \Generator
    {
        $statement = $this->run($sql, $params);
        while (is_array($row = $statement->fetch())) {
            /** @var array<string, mixed> $row */
            yield $row;
        }
    }

    /**
     * @param Params $params
     * @return ?array<string, mixed> the first row, null when there is none
     */
    public function one(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();

        /** @var array<string, mixed>|false $row */
        return $row === false ? null : $row;
    }

    /**
     * @param Params $params
     * @return mixed the first column of the first row, null when there is none
     */
    public function value(string $sql, array $params = []): mixed
    {
        $value = $this->run($sql, $params)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * Runs `$fn` in a transaction: committed when it returns, rolled back when it throws.
     *
     * The outer level is `BEGIN IMMEDIATE`: it takes the write lock up front, so two writers
     * (php -S workers, the ticker) wait on busy_timeout instead of one failing with SQLITE_BUSY
     * when its read turns into a write half-way. A nested call is a savepoint, so an inner
     * failure that the outer code catches undoes only the inner part.
     *
     * @template T
     * @param callable(self): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        $savepoint = $this->depth > 0 ? 'sp' . $this->depth : null;
        $this->pdo->exec($savepoint === null ? 'BEGIN IMMEDIATE' : "SAVEPOINT {$savepoint}");
        $this->depth++;
        try {
            $result = $fn($this);
        } catch (\Throwable $e) {
            $this->depth--;
            $this->pdo->exec($savepoint === null ? 'ROLLBACK' : "ROLLBACK TO {$savepoint}; RELEASE {$savepoint}");
            throw $e;
        }
        $this->depth--;
        $this->pdo->exec($savepoint === null ? 'COMMIT' : "RELEASE {$savepoint}");

        return $result;
    }

    public function inTransaction(): bool
    {
        return $this->depth > 0;
    }

    /** `?, ?, ?` for an `IN (…)` of `$count` values. */
    public static function placeholders(int $count): string
    {
        if ($count < 1) {
            throw new \InvalidArgumentException('An IN list needs at least one value');
        }

        return implode(', ', array_fill(0, $count, '?'));
    }

    /**
     * JSON for an object column: an empty array is `{}`, not `[]`, so other readers of the DB see
     * an object where §4.7 says one is.
     *
     * @param array<mixed> $value
     */
    public static function jsonObject(array $value, string $context): string
    {
        return Json::encode($value === [] ? new \stdClass() : $value, $context);
    }

    /** @param Params $params */
    private function run(string $sql, array $params): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        foreach ($params as $key => $value) {
            // Typed binding: SQLite compares an integer column with a text '5' by affinity in a
            // WHERE, but not in every place (LIMIT, expressions), so ints go as ints
            if ($value instanceof Blob) {
                $statement->bindValue(is_int($key) ? $key + 1 : $key, $value->bytes, \PDO::PARAM_LOB);
                continue;
            }
            $type = match (true) {
                $value === null => \PDO::PARAM_NULL,
                is_int($value) => \PDO::PARAM_INT,
                is_bool($value) => \PDO::PARAM_INT,
                default => \PDO::PARAM_STR,
            };
            $statement->bindValue(is_int($key) ? $key + 1 : $key, is_bool($value) ? (int) $value : $value, $type);
        }
        $statement->execute();

        return $statement;
    }
}
