<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Common\FrozenClock;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Migrator;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Store\StoreException;
use PHPUnit\Framework\TestCase;

final class MigratorTest extends TestCase
{
    private string $dir;
    private FrozenClock $clock;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-migrator-test-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->clock = new FrozenClock('2026-12-05T12:00:00Z');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function testTheMigrationsCreateEveryTableOfSection47(): void
    {
        $store = Store::memory();
        $migrator = new Migrator($store, $this->clock);
        self::assertSame([], $migrator->applied());
        self::assertSame(['001_init', '002_ui', '003_clusters', '004_job_env', '005_failure_index', '006_unexported_index', '007_client_power', '008_timed_results'], $migrator->migrate());

        $tables = array_column($store->all("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name"), 'name');
        self::assertSame([
            'client_power', 'clients', 'cluster_notes', 'clusters', 'codes', 'commands', 'duplicates', 'enroll_tokens', 'events',
            'failures', 'job_errors', 'jobs', 'metrics', 'projects', 'releases', 'results', 'runs', 'server_meta',
            'signatures', 'vendors',
        ], $tables);
        $indexes = array_column($store->all("SELECT name FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL ORDER BY name"), 'name');
        self::assertSame(['events_client', 'failures_cluster', 'jobs_lease', 'jobs_run_state', 'results_failure', 'results_received', 'results_timed', 'results_unexported'], $indexes);
        self::assertSame('2026-12-05T12:00:00Z', (new Meta($store))->get('migration.001_init'));
        self::assertSame(['001_init', '002_ui', '003_clusters', '004_job_env', '005_failure_index', '006_unexported_index', '007_client_power', '008_timed_results'], $migrator->applied());
    }

    public function testMigrateIsIdempotent(): void
    {
        $file = "{$this->dir}/state.db";
        self::assertSame(['001_init', '002_ui', '003_clusters', '004_job_env', '005_failure_index', '006_unexported_index', '007_client_power', '008_timed_results'], (new Migrator(Store::open($file), $this->clock))->migrate());
        $this->clock->advance(60);
        // A new process on the same file: nothing to do, and the first record is kept
        $store = Store::open($file);
        self::assertSame([], (new Migrator($store, $this->clock))->migrate());
        self::assertSame('2026-12-05T12:00:00Z', (new Meta($store))->get('migration.001_init'));
    }

    public function testOnlyNewMigrationsAreApplied(): void
    {
        copy(Migrator::DIR . '/001_init.sql', "{$this->dir}/001_init.sql");
        $store = Store::memory();
        self::assertSame(['001_init'], (new Migrator($store, $this->clock, $this->dir))->migrate());

        file_put_contents("{$this->dir}/002_notes.sql", "ALTER TABLE runs ADD COLUMN extra TEXT;\nCREATE TABLE t2 (a INTEGER);");
        file_put_contents("{$this->dir}/010_more.sql", 'CREATE TABLE t10 (a INTEGER);');
        $migrator = new Migrator($store, $this->clock, $this->dir);
        self::assertSame(['002_notes', '010_more'], $migrator->migrate());
        self::assertSame(['001_init', '002_notes', '010_more'], $migrator->applied());
        self::assertSame([], $migrator->migrate());
    }

    public function testAFailingMigrationLeavesNothingBehind(): void
    {
        copy(Migrator::DIR . '/001_init.sql', "{$this->dir}/001_init.sql");
        file_put_contents("{$this->dir}/002_bad.sql", 'CREATE TABLE half (a INTEGER); THIS IS NOT SQL;');
        $store = Store::memory();
        $migrator = new Migrator($store, $this->clock, $this->dir);
        try {
            $migrator->migrate();
            self::fail('no exception');
        } catch (\PDOException) {
        }
        // 001 went in its own transaction and stays; 002 left neither its table nor its record
        self::assertSame(['001_init'], $migrator->applied());
        self::assertNull($store->value("SELECT 1 FROM sqlite_master WHERE name = 'half'"));
        self::assertFalse($store->inTransaction());
    }

    public function testRefusesADatabaseNewerThanTheCode(): void
    {
        $store = Store::memory();
        (new Migrator($store, $this->clock))->migrate();
        (new Meta($store))->set('migration.999_future', '2027-01-01T00:00:00Z');
        $this->expectException(StoreException::class);
        $this->expectExceptionMessage('The database has migrations this code does not know (999_future)');
        (new Migrator($store, $this->clock))->migrate();
    }

    public function testRefusesABadlyNamedFile(): void
    {
        file_put_contents("{$this->dir}/1_init.sql", '');
        $this->expectException(StoreException::class);
        $this->expectExceptionMessage('is not named NNN_lowercase_name.sql');
        (new Migrator(Store::memory(), $this->clock, $this->dir))->migrate();
    }

    public function testRefusesTwoMigrationsWithOneNumber(): void
    {
        file_put_contents("{$this->dir}/001_a.sql", '');
        file_put_contents("{$this->dir}/001_b.sql", '');
        $this->expectException(StoreException::class);
        $this->expectExceptionMessage('Two migrations numbered 001: 001_a and 001_b');
        (new Migrator(Store::memory(), $this->clock, $this->dir))->available();
    }

    public function testRefusesAnEmptyDirectory(): void
    {
        $this->expectException(StoreException::class);
        $this->expectExceptionMessage("No migrations in {$this->dir}");
        (new Migrator(Store::memory(), $this->clock, $this->dir))->available();
    }
}
