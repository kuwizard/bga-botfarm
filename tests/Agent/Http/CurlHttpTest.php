<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Http;

use Botfarm\Agent\Http\CurlHttp;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Common\Json;
use PHPUnit\Framework\TestCase;

/** The real client against a real `php -S`. */
final class CurlHttpTest extends TestCase
{
    /** @var resource|null */
    private $server;
    private int $port;

    protected function setUp(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $name = (string) stream_socket_get_name($probe, false);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($probe);
        $pipes = [];
        $server = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$this->port}", __DIR__ . '/../fixtures/echo-server.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        self::assertIsResource($server);
        $this->server = $server;
        $deadline = microtime(true) + 5;
        while (@fsockopen('127.0.0.1', $this->port) === false) {
            if (microtime(true) > $deadline) {
                self::fail('php -S did not start');
            }
            usleep(20_000);
        }
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
    }

    public function testPostsJsonWithHeaders(): void
    {
        $reply = (new CurlHttp())->post("http://127.0.0.1:{$this->port}/x", ['Authorization' => 'Bearer t', 'X-Botfarm-Agent' => '0.1.0'], '{"a":1}', 5.0);

        self::assertSame(200, $reply->status);
        $echo = Json::decodeObject($reply->body);
        self::assertSame(['POST', 'Bearer t', '0.1.0', '{"a":1}'], [$echo['method'], $echo['auth'], $echo['agent'], $echo['body']]);
    }

    public function testAnErrorStatusIsAReply(): void
    {
        $reply = (new CurlHttp())->post("http://127.0.0.1:{$this->port}/x?status=503", [], '{}', 5.0);

        self::assertSame(503, $reply->status);
    }

    public function testNothingListening(): void
    {
        self::assertNotNull($this->server);
        proc_terminate($this->server);
        proc_close($this->server);
        $this->server = null;

        $this->expectException(TransportError::class);
        (new CurlHttp())->post("http://127.0.0.1:{$this->port}/x", [], '{}', 2.0);
    }

    /** The fixture's /download body */
    private static function payload(): string
    {
        $all = '';
        for ($i = 0; $i < 10000; $i++) {
            $all .= chr($i % 251);
        }

        return $all;
    }

    private function target(): string
    {
        return sys_get_temp_dir() . '/botfarm-dl-' . bin2hex(random_bytes(4));
    }

    public function testDownloadWritesTheFile(): void
    {
        $file = $this->target();

        $reply = (new CurlHttp())->download("http://127.0.0.1:{$this->port}/download", ['Authorization' => 'Bearer t'], $file, 0, 5.0);

        self::assertSame(200, $reply->status);
        self::assertSame(self::payload(), file_get_contents($file));
        unlink($file);
    }

    public function testDownloadResumesWithARange(): void
    {
        $file = $this->target();
        file_put_contents($file, substr(self::payload(), 0, 4000));

        $reply = (new CurlHttp())->download("http://127.0.0.1:{$this->port}/download", [], $file, 4000, 5.0);

        self::assertSame(206, $reply->status);
        self::assertSame(self::payload(), file_get_contents($file));
        unlink($file);
    }

    public function testAServerThatIgnoresTheRangeReplacesTheFile(): void
    {
        $file = $this->target();
        file_put_contents($file, 'a half of something else');

        $reply = (new CurlHttp())->download("http://127.0.0.1:{$this->port}/download?ignore_range=1", [], $file, 24, 5.0);

        self::assertSame(200, $reply->status);
        self::assertSame(self::payload(), file_get_contents($file));
        unlink($file);
    }

    public function testAnErrorStatusLeavesTheFileAndGivesItsBody(): void
    {
        $file = $this->target();
        file_put_contents($file, 'partial');

        $reply = (new CurlHttp())->download("http://127.0.0.1:{$this->port}/download?status=404", [], $file, 7, 5.0);

        self::assertSame(404, $reply->status);
        self::assertSame('{"error":"not_found","message":"pruned"}', $reply->body);
        self::assertSame('partial', file_get_contents($file));
        unlink($file);
    }

    public function testAnEmptyBodyIsAnEmptyFile(): void
    {
        $file = $this->target();
        file_put_contents($file, 'old');

        $reply = (new CurlHttp())->download("http://127.0.0.1:{$this->port}/download?empty=1", [], $file, 0, 5.0);

        self::assertSame(200, $reply->status);
        self::assertSame('', file_get_contents($file));
        unlink($file);
    }

    public function testAFileThatCannotBeWrittenIsATransportError(): void
    {
        $this->expectException(TransportError::class);
        (new CurlHttp())->download("http://127.0.0.1:{$this->port}/download", [], '/nonexistent-dir/file', 0, 5.0);
    }

    public function testDownloadWithNothingListening(): void
    {
        self::assertNotNull($this->server);
        proc_terminate($this->server);
        proc_close($this->server);
        $this->server = null;

        $this->expectException(TransportError::class);
        (new CurlHttp())->download("http://127.0.0.1:{$this->port}/download", [], $this->target(), 0, 2.0);
    }

    public function testInsideAFiberATransferYields(): void
    {
        $file = $this->target();
        $replies = [];
        $fiber = new \Fiber(function () use ($file, &$replies): void {
            $http = new CurlHttp();
            $replies[] = $http->post("http://127.0.0.1:{$this->port}/x", [], '{}', 5.0)->status;
            $replies[] = $http->download("http://127.0.0.1:{$this->port}/download", [], $file, 0, 5.0)->status;
        });
        $fiber->start();
        $yields = 0;
        while (!$fiber->isTerminated()) {
            $yields++;
            $fiber->resume();
        }

        self::assertGreaterThan(0, $yields);
        self::assertSame([200, 200], $replies);
        self::assertSame(self::payload(), file_get_contents($file));
        unlink($file);
    }
}
