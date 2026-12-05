<?php

declare(strict_types=1);

namespace Botfarm\Tests\Integration;

use Botfarm\Common\Json;
use PHPUnit\Framework\TestCase;

/**
 * `bin/botfarm-server start`, `status` and `stop` for real, in pid-file mode (a temporary HOME has
 * no LaunchAgents): two processes started in the background, `php -S` with its 8 workers answering,
 * and nothing left running after `stop`. The unit tests fake the OS; this checks the OS does what
 * the fake says (a SIGTERM to `php -S` alone left its workers serving: B5 found it by hand).
 */
final class ServerScriptTest extends TestCase
{
    private string $dir;
    private int $port;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-script-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $server = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($server);
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    protected function tearDown(): void
    {
        $this->script('stop'); // whatever a failed assertion left running
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    /** @return array{int, string} exit code, output */
    private function script(string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        $env = [
            'HOME' => $this->dir, 'BOTFARM_SERVER_HOME' => "{$this->dir}/home", 'BOTFARM_SERVER_PORT' => (string) $this->port,
            'BOTFARM_SERVER_BIND' => '127.0.0.1', 'PATH' => (string) getenv('PATH'), 'XDEBUG_MODE' => 'off',
        ];
        $process = proc_open([PHP_BINARY, "{$root}/bin/botfarm-server", ...array_values($args)], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output];
    }

    /** @return list<int> pids of the processes whose command line names this test's port or home */
    private function processes(): array
    {
        $out = (string) shell_exec('ps -axo pid=,command=');
        $pids = [];
        foreach (explode("\n", $out) as $line) {
            if (str_contains($line, "127.0.0.1:{$this->port}") || str_contains($line, $this->dir)) {
                $pids[] = (int) trim($line);
            }
        }

        return $pids;
    }

    public function testStartStatusStop(): void
    {
        [$code, $out] = $this->script('start');
        self::assertSame(0, $code, $out);
        self::assertStringContainsString("http        http://127.0.0.1:{$this->port}/ answers 200", $out);

        // php -S and its 8 workers name the port and the home (error_log); serve and tick name neither
        $deadline = microtime(true) + 5;
        while (count($this->processes()) < 9 && microtime(true) < $deadline) {
            usleep(50_000);
        }
        self::assertCount(9, $this->processes(), 'php -S and its 8 workers');

        // The ticker ticks
        $deadline = microtime(true) + 5;
        do {
            usleep(100_000);
            [$code, $out] = $this->script('status', '--json');
            $status = Json::decodeObject($out);
        } while (($status['ticker']['last_tick'] ?? null) === null && microtime(true) < $deadline);
        self::assertSame(0, $code, $out);
        self::assertTrue($status['ok']);
        self::assertSame(["127.0.0.1:{$this->port}"], $status['server']['listen']);
        self::assertNotNull($status['ticker']['last_tick'], 'the ticker ticked');

        [$code, $out] = $this->script('stop');
        self::assertSame(0, $code, $out);
        self::assertMatchesRegularExpression('/^server stopped \(pid \d+\)\nticker stopped \(pid \d+\)\n$/', $out);
        $deadline = microtime(true) + 3;
        while ($this->processes() !== [] && microtime(true) < $deadline) {
            usleep(50_000);
        }
        self::assertSame([], $this->processes(), 'no php -S worker left behind');

        [$code, $out] = $this->script('status');
        self::assertSame(1, $code);
        self::assertStringContainsString("server      not running\nticker      not running", $out);
    }
}
