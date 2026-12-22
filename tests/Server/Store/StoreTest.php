<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Server\Store\Store;
use Botfarm\Server\Store\StoreException;
use PHPUnit\Framework\TestCase;

final class StoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-store-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            exec('rm -rf ' . escapeshellarg($this->dir));
        }
    }

    public function testOpenCreatesTheDirectoryAndSetsThePragmas(): void
    {
        $store = Store::open("{$this->dir}/server/state.db");
        self::assertFileExists("{$this->dir}/server/state.db");
        self::assertSame(0700, fileperms("{$this->dir}/server") & 0777);
        self::assertSame('wal', $store->value('PRAGMA journal_mode'));
        self::assertSame(1, $store->value('PRAGMA foreign_keys'));
        self::assertSame(Store::BUSY_TIMEOUT_MS, $store->value('PRAGMA busy_timeout'));

        // A second connection sees the first's writes: it is the same file
        $store->script('CREATE TABLE t (a INTEGER)');
        $store->execute('INSERT INTO t VALUES (1)');
        self::assertSame(1, Store::open("{$this->dir}/server/state.db")->value('SELECT a FROM t'));
    }

    public function testOpenFailsWhenTheDirectoryCannotBeMade(): void
    {
        mkdir($this->dir);
        touch("{$this->dir}/file");
        $this->expectException(StoreException::class);
        $this->expectExceptionMessage("Cannot create the database directory {$this->dir}/file/sub");
        Store::open("{$this->dir}/file/sub/state.db");
    }

    public function testOpenRefusesADatabaseWithoutWal(): void
    {
        $this->expectException(StoreException::class);
        $this->expectExceptionMessage("Cannot turn on WAL for :memory:: journal_mode is 'memory'");
        Store::open(':memory:');
    }

    public function testMemoryHasForeignKeys(): void
    {
        $store = Store::memory();
        self::assertSame(1, $store->value('PRAGMA foreign_keys'));
        self::assertInstanceOf(\PDO::class, $store->pdo());
    }

    public function testQueriesAndTypedBinding(): void
    {
        $store = Store::memory();
        $store->script('CREATE TABLE t (id INTEGER PRIMARY KEY, i INTEGER, f REAL, s TEXT, b INTEGER, n TEXT)');
        self::assertSame(1, $store->insert('INSERT INTO t (i, f, s, b, n) VALUES (?, ?, ?, ?, ?)', [7, 1.5, 'x', true, null]));
        self::assertSame(2, $store->insert('INSERT INTO t (i, f, s, b, n) VALUES (:i, :f, :s, :b, :n)', ['i' => 8, 'f' => 2.0, 's' => 'y', 'b' => false, 'n' => 'z']));

        self::assertSame(
            ['id' => 1, 'i' => 7, 'f' => 1.5, 's' => 'x', 'b' => 1, 'n' => null],
            $store->one('SELECT * FROM t WHERE id = ?', [1]),
        );
        self::assertSame(
            [['id' => 2, 'i' => 8, 'f' => 2.0, 's' => 'y', 'b' => 0, 'n' => 'z']],
            $store->all('SELECT * FROM t WHERE b = ? LIMIT ?', [false, 5]),
        );
        self::assertNull($store->one('SELECT * FROM t WHERE id = 99'));
        self::assertNull($store->value('SELECT i FROM t WHERE id = 99'));
        self::assertSame(2, $store->execute('UPDATE t SET s = ?', ['w']));
    }

    public function testTransactionCommitsAndReturns(): void
    {
        $store = $this->table();
        self::assertFalse($store->inTransaction());
        $result = $store->transaction(function (Store $s): string {
            self::assertTrue($s->inTransaction());
            $s->execute('INSERT INTO t VALUES (1)');

            return 'ok';
        });
        self::assertSame('ok', $result);
        self::assertFalse($store->inTransaction());
        self::assertSame(1, $store->value('SELECT COUNT(*) FROM t'));
    }

    public function testTransactionRollsBackOnThrow(): void
    {
        $store = $this->table();
        try {
            $store->transaction(function (Store $s): void {
                $s->execute('INSERT INTO t VALUES (1)');
                throw new \RuntimeException('boom');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }
        self::assertFalse($store->inTransaction());
        self::assertSame(0, $store->value('SELECT COUNT(*) FROM t'));
        // And the connection is usable again
        $store->transaction(fn(Store $s) => $s->execute('INSERT INTO t VALUES (2)'));
        self::assertSame(2, $store->value('SELECT a FROM t'));
    }

    public function testNestedTransactionIsASavepoint(): void
    {
        $store = $this->table();
        $store->transaction(function (Store $s): void {
            $s->execute('INSERT INTO t VALUES (1)');
            $s->transaction(fn(Store $s) => $s->execute('INSERT INTO t VALUES (2)'));
            try {
                $s->transaction(function (Store $s): void {
                    $s->execute('INSERT INTO t VALUES (3)');
                    $s->transaction(fn(Store $s) => $s->execute('INSERT INTO t VALUES (4)'));
                    throw new \RuntimeException('inner');
                });
            } catch (\RuntimeException) {
                // The outer code goes on: only the inner part is undone
            }
            self::assertTrue($s->inTransaction());
            $s->execute('INSERT INTO t VALUES (5)');
        });
        self::assertSame([1, 2, 5], array_column($store->all('SELECT a FROM t ORDER BY a'), 'a'));
    }

    public function testAThrowInANestedTransactionRollsBackTheWholeWhenNotCaught(): void
    {
        $store = $this->table();
        try {
            $store->transaction(function (Store $s): void {
                $s->execute('INSERT INTO t VALUES (1)');
                $s->transaction(fn(Store $s) => throw new \RuntimeException('inner'));
            });
        } catch (\RuntimeException) {
        }
        self::assertSame(0, $store->value('SELECT COUNT(*) FROM t'));
        self::assertFalse($store->inTransaction());
    }

    public function testPlaceholders(): void
    {
        self::assertSame('?', Store::placeholders(1));
        self::assertSame('?, ?, ?', Store::placeholders(3));
        $this->expectException(\InvalidArgumentException::class);
        Store::placeholders(0);
    }

    public function testJsonObjectWritesAnEmptyObject(): void
    {
        self::assertSame('{}', Store::jsonObject([], 'x'));
        self::assertSame('{"a":"/b"}', Store::jsonObject(['a' => '/b'], 'x'));
    }

    private function table(): Store
    {
        $store = Store::memory();
        $store->script('CREATE TABLE t (a INTEGER)');

        return $store;
    }

    public function testEachGivesTheRowsOneByOne(): void
    {
        $store = $this->table();
        $store->execute('INSERT INTO t VALUES (1), (2), (3)');

        self::assertSame([['a' => 2], ['a' => 3]], iterator_to_array($store->each('SELECT a FROM t WHERE a > ? ORDER BY a', [1])));
        self::assertSame([], iterator_to_array($store->each('SELECT a FROM t WHERE a > 9')));
    }
}
