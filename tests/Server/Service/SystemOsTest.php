<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Service;

use Botfarm\Server\Service\SystemOs;
use PHPUnit\Framework\TestCase;

/** The real processes, briefly: each case starts something small and stops it. */
final class SystemOsTest extends TestCase
{
    private string $dir;
    private SystemOs $os;
    /** @var list<int> groups to kill if a test fails half-way */
    private array $started = [];

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-os-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->os = new SystemOs();
    }

    protected function tearDown(): void
    {
        foreach ($this->started as $pid) {
            $this->os->signalGroup($pid, SIGKILL);
            $this->os->childRunning($pid);
        }
        $files = glob("{$this->dir}/*");
        array_map('unlink', $files === false ? [] : $files);
        rmdir($this->dir);
    }

    private function waitUntil(\Closure $condition, string $what): void
    {
        $deadline = microtime(true) + 5;
        while (!$condition()) {
            if (microtime(true) > $deadline) {
                self::fail("Timed out waiting until {$what}");
            }
            usleep(20_000);
        }
    }

    /** @return array<string, string> */
    private static function env(): array
    {
        return array_filter(getenv(), is_string(...));
    }

    public function testRun(): void
    {
        self::assertSame([0, "hi\n"], $this->os->run(['/bin/echo', 'hi']));
        self::assertSame([3, "out\nerr\n"], $this->os->run(['/bin/sh', '-c', 'echo out; echo err >&2; exit 3']));
        self::assertSame([127, 'Cannot start /botfarm/no-such-program'], $this->os->run(['/botfarm/no-such-program']));
    }

    public function testSpawnDetachesIntoAGroupOfItsOwn(): void
    {
        $log = "{$this->dir}/spawned.out";
        $pid = $this->os->spawn(['/bin/sh', '-c', 'echo started in $PWD; exec sleep 30'], $this->dir, $log, self::env());
        $this->started[] = $pid;

        self::assertTrue($this->os->alive($pid));
        $this->waitUntil(fn(): bool => str_contains((string) @file_get_contents($log), 'started in'), 'it wrote its log');
        self::assertStringContainsString(basename($this->dir), (string) file_get_contents($log), 'in the given directory');
        // Its own session, so its own group: the group id is its pid
        self::assertSame((string) $pid, trim($this->os->run(['/bin/ps', '-o', 'pgid=', '-p', (string) $pid])[1]));

        $this->os->signal($pid, SIGTERM); // sh exec'd sleep: the pid is sleep's
        $this->waitUntil(fn(): bool => !$this->os->alive($pid), 'it stopped');
    }

    public function testStartFailures(): void
    {
        try {
            $this->os->spawn(['/bin/echo'], "{$this->dir}/missing", "{$this->dir}/x.out", self::env());
            self::fail('spawn in a missing directory');
        } catch (\RuntimeException $e) {
            self::assertSame("Cannot start /bin/echo in {$this->dir}/missing", $e->getMessage());
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Cannot start /bin/echo in {$this->dir}/missing");
        $this->os->startChild(['/bin/echo'], "{$this->dir}/missing", "{$this->dir}/x.out", self::env());
    }

    public function testAChildAndItsForksStopTogether(): void
    {
        $log = "{$this->dir}/child.out";
        // A parent with a child of its own, as php -S with its workers
        $pid = $this->os->startChild(['/bin/sh', '-c', 'sleep 30 & echo "worker $!"; wait'], $this->dir, $log, self::env());
        $this->started[] = $pid;
        self::assertTrue($this->os->childRunning($pid));
        $this->waitUntil(fn(): bool => preg_match('/worker (\d+)/', (string) @file_get_contents($log)) === 1, 'the worker started');
        if (preg_match('/worker (\d+)/', (string) file_get_contents($log), $m) !== 1) {
            self::fail('no worker pid');
        }
        $worker = (int) $m[1];
        self::assertTrue($this->os->alive($worker));

        $this->os->signalGroup($pid, SIGTERM);
        $this->waitUntil(fn(): bool => !$this->os->childRunning($pid), 'the parent stopped');
        $this->waitUntil(fn(): bool => !$this->os->alive($worker), 'the worker stopped too');
        self::assertFalse($this->os->childRunning($pid), 'reaped and forgotten');
        self::assertFalse($this->os->childRunning(1), 'not a child');
    }

    public function testHttpStatus(): void
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        $url = "http://{$name}/";
        self::assertNull($this->os->httpStatus($url, 0.5), 'nothing listening');

        file_put_contents("{$this->dir}/router.php", '<?php http_response_code(418); echo "teapot";');
        $pid = $this->os->startChild([PHP_BINARY, '-q', '-S', $name, "{$this->dir}/router.php"], $this->dir, "{$this->dir}/http.out", self::env());
        $this->started[] = $pid;
        $this->waitUntil(fn(): bool => $this->os->httpStatus($url, 0.5) !== null, 'php -S answers');
        self::assertSame(418, $this->os->httpStatus($url, 0.5));
    }

    public function testTheRest(): void
    {
        self::assertSame('/bin/sh', $this->os->find('sh', []));
        self::assertNull($this->os->find('botfarm-no-such-program'));
        $tool = "{$this->dir}/botfarm-tool";
        file_put_contents($tool, "#!/bin/sh\n");
        self::assertNull($this->os->find('botfarm-tool', [$this->dir]), 'not executable');
        chmod($tool, 0755);
        self::assertSame($tool, $this->os->find('botfarm-tool', ['', $this->dir]));

        self::assertSame(getmypid(), $this->os->pid());
        self::assertSame(posix_getuid(), $this->os->uid());
        self::assertFalse($this->os->alive(0));
        $this->os->signal(0, SIGTERM); // never "every process of my group"
        $this->os->signalGroup(1, SIGTERM); // never init
        $start = microtime(true);
        $this->os->sleep(0.05);
        self::assertGreaterThanOrEqual(0.04, microtime(true) - $start);
    }

    public function testOnStopTrapsSigtermAndSigint(): void
    {
        $stops = 0;
        $this->os->onStop(static function () use (&$stops): void {
            $stops++;
        });
        try {
            posix_kill($this->os->pid(), SIGTERM);
            posix_kill($this->os->pid(), SIGINT);
            self::assertSame(2, $stops);
        } finally {
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
        }
    }
}
