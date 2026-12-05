<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common;

use Botfarm\Common\FrozenClock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\LogLevel;
use PHPUnit\Framework\TestCase;

final class LogTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-log-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        $file = "{$this->dir}/logs/agent.log";
        if (is_file($file)) {
            unlink($file);
        }
        foreach (["{$this->dir}/logs", $this->dir] as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    public function testWritesJsonLinesAndCreatesTheDirectory(): void
    {
        $file = "{$this->dir}/logs/agent.log";
        $log = new Log($file, new FrozenClock('2026-12-05T12:00:00Z'));
        $log->info('started', 'Agent started', ['version' => '0.1.0']);
        $log->warn('mysql_slow', 'MySQL answered in 3 s');

        $lines = explode("\n", trim((string) file_get_contents($file)));
        self::assertCount(2, $lines);
        self::assertSame(
            ['time' => '2026-12-05T12:00:00Z', 'level' => 'info', 'kind' => 'started', 'text' => 'Agent started', 'context' => ['version' => '0.1.0']],
            Json::decode($lines[0]),
        );
        self::assertSame(
            ['time' => '2026-12-05T12:00:00Z', 'level' => 'warn', 'kind' => 'mysql_slow', 'text' => 'MySQL answered in 3 s'],
            Json::decode($lines[1]),
        );
    }

    public function testLevelFilter(): void
    {
        $records = [];
        $log = new Log(null, new FrozenClock(), LogLevel::Warn);
        $log->onRecord(function (array $record) use (&$records): void {
            $records[] = $record['level'];
        });
        $log->debug('a', 'a');
        $log->info('b', 'b');
        $log->warn('c', 'c');
        $log->error('d', 'd');
        self::assertSame(['warn', 'error'], $records);
    }

    public function testListenersGetEachRecordForForwarding(): void
    {
        $records = [];
        $log = new Log(null, new FrozenClock('2026-12-05T12:00:00Z'));
        $log->onRecord(function (array $record) use (&$records): void {
            $records[] = $record;
        });
        $log->error('worker_crash', 'Worker 3 died');
        self::assertSame(
            [['time' => '2026-12-05T12:00:00Z', 'level' => 'error', 'kind' => 'worker_crash', 'text' => 'Worker 3 died']],
            $records,
        );
    }

    public function testThrowablesInContextAreFlattened(): void
    {
        $records = [];
        $log = new Log(null, new FrozenClock());
        $log->onRecord(function (array $record) use (&$records): void {
            $records[] = $record;
        });
        $e = new \RuntimeException('boom');
        $log->error('request_failed', 'Request failed', ['request' => 'r1', 'nested' => ['e' => $e]]);
        $context = $records[0]['context'] ?? [];
        self::assertSame('r1', $context['request']);
        self::assertSame(
            ['class' => \RuntimeException::class, 'message' => 'boom', 'at' => __FILE__ . ':' . $e->getLine()],
            $context['nested']['e'],
        );
    }

    public function testAnUnwritableFileFallsBackToTheStream(): void
    {
        // A regular file where the log's directory should be
        mkdir($this->dir);
        touch("{$this->dir}/logs");
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);
        (new Log("{$this->dir}/logs/agent.log", new FrozenClock(), LogLevel::Info, $stream))->error('k', 'lost?');
        unlink("{$this->dir}/logs");

        rewind($stream);
        self::assertStringStartsWith("Cannot write to log {$this->dir}/logs/agent.log: {", (string) stream_get_contents($stream));
    }

    public function testABadByteDoesNotLoseTheLine(): void
    {
        $file = "{$this->dir}/logs/agent.log";
        (new Log($file, new FrozenClock()))->warn('worker_output', "bad \xB1 byte");
        $line = Json::decode(trim((string) file_get_contents($file)));
        self::assertIsArray($line);
        self::assertSame("bad \u{FFFD} byte", $line['text']);
    }
}
