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
}
