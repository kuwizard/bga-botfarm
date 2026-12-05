<?php

declare(strict_types=1);

namespace Botfarm\Tests\Integration;

use Botfarm\Common\Json;
use PHPUnit\Framework\TestCase;

/**
 * `server/public/router.php` under a real `php -S`.
 *
 * The unit tests drive the Kernel in-process, so they run under the `cli` SAPI. The server runs
 * under `cli-server`, which differs: no STDERR/STDOUT/STDIN constants, the body comes from
 * php://input, headers go through header(). B2 shipped a Log that used STDERR and died with a
 * fatal error on every request under `php -S` while every unit test passed. This test is the guard
 * for that whole class: one real server, a few real requests.
 */
final class RouterScriptTest extends TestCase
{
    private string $dir;

    /** @var resource|null */
    private $process;

    private int $port;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-router-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $this->port = self::freePort();

        $root = dirname(__DIR__, 2);
        $process = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", "{$root}/server/public/router.php"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->dir}/stdout.txt", 'w'], 2 => ['file', "{$this->dir}/stderr.txt", 'w']],
            $pipes,
            $root,
            ['BOTFARM_SERVER_HOME' => "{$this->dir}/home", 'HOME' => $this->dir, 'XDEBUG_MODE' => 'off'],
        );
        self::assertIsResource($process, 'php -S did not start');
        $this->process = $process;
        $this->waitUntilListening();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    public function testARequestThroughTheRealServer(): void
    {
        [$status, $headers, $body] = $this->request('POST', '/api/agent/heartbeat', '{}', ['X-Botfarm-Agent: 0.1.0']);

        // A fatal error comes back as a 200 with PHP's HTML error page, so check the shape, not only the status
        self::assertSame(401, $status, "Body: {$body}\nServer stderr: " . $this->serverOutput());
        self::assertSame('application/json; charset=utf-8', $headers['content-type'] ?? null);
        self::assertSame(['error' => 'unauthorized', 'message' => 'Missing "Authorization: Bearer <token>"'], Json::decodeObject($body));
        $id = $headers['x-request-id'] ?? '';
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', $id);

        // The home was created and migrated, and the refusal logged under the reply's id
        self::assertFileExists("{$this->dir}/home/state.db");
        $log = (string) file_get_contents("{$this->dir}/home/logs/server.log");
        self::assertStringContainsString('"request":"' . $id . '"', $log);
        self::assertStringContainsString('"agent":"0.1.0"', $log);

        self::assertStringNotContainsString('Fatal error', $this->serverOutput());
    }

    public function testAssetsAndMethodErrors(): void
    {
        [$status, $headers] = $this->request('GET', '/assets/.gitkeep');
        self::assertSame([200, 'application/octet-stream'], [$status, $headers['content-type'] ?? null]);

        [$status, $headers, $body] = $this->request('GET', '/assets/../../composer.json');
        self::assertSame(404, $status, $body);

        [$status, $headers] = $this->request('PUT', '/assets/x.css');
        self::assertSame([405, 'GET'], [$status, $headers['allow'] ?? null]);

        self::assertStringNotContainsString('Fatal error', $this->serverOutput());
    }

    /**
     * @param list<string> $headers
     * @return array{int, array<string, string>, string} status, headers by lower-case name, body
     */
    private function request(string $method, string $path, string $body = '', array $headers = []): array
    {
        $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 5);
        self::assertIsResource($socket, "Cannot connect: {$error}");
        $lines = array_merge(
            ["{$method} {$path} HTTP/1.1", "Host: 127.0.0.1:{$this->port}", 'Connection: close', 'Content-Length: ' . strlen($body)],
            $headers,
        );
        // Raw HTTP, so the client doesn't normalise `..` in the path before sending it
        fwrite($socket, implode("\r\n", $lines) . "\r\n\r\n" . $body);
        $raw = (string) stream_get_contents($socket);
        fclose($socket);

        [$head, $replyBody] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
        $headLines = explode("\r\n", $head);
        if (preg_match('#^HTTP/1\.[01] (\d{3})#', array_shift($headLines), $m) !== 1) {
            self::fail("Not an HTTP reply: {$raw}");
        }
        $replyHeaders = [];
        foreach ($headLines as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $replyHeaders[strtolower(trim($name))] = trim($value);
        }

        return [(int) $m[1], $replyHeaders, $replyBody];
    }

    private function waitUntilListening(): void
    {
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
            if (is_resource($socket)) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
        self::fail("php -S did not listen on {$this->port} within 5 s: " . $this->serverOutput());
    }

    private function serverOutput(): string
    {
        return @file_get_contents("{$this->dir}/stderr.txt") . @file_get_contents("{$this->dir}/stdout.txt");
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($server, "No free port: {$error}");
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
