<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Http;

use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\AgentState;
use Botfarm\Common\Protocol\EnrollRequest;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\Metrics;
use Botfarm\Tests\Agent\FakeHttp;
use PHPUnit\Framework\TestCase;

final class ServerApiTest extends TestCase
{
    private FakeHttp $http;
    private ServerApi $api;

    protected function setUp(): void
    {
        $this->http = new FakeHttp();
        $this->api = new ServerApi($this->http, 'http://s:8787', 'tok', '0.1.0');
    }

    private function heartbeat(): HeartbeatRequest
    {
        return new HeartbeatRequest('0.1.0', AgentState::Idle, new Metrics(null, 0.5, 100, 50, 0, 0, 10, 0, null, 0), [], [], [], [], 0);
    }

    public function testHeartbeatSendsTheBearerAndVersion(): void
    {
        $reply = $this->api->heartbeat($this->heartbeat(), 3.0);

        self::assertSame(['*'], $reply->settings->projects);
        $call = $this->http->calls[0];
        self::assertSame('http://s:8787/api/agent/heartbeat', $call['url']);
        self::assertSame(['X-Botfarm-Agent' => '0.1.0', 'Authorization' => 'Bearer tok'], $call['headers']);
        self::assertSame(3.0, $call['timeout']);
        self::assertSame('idle', $call['body']['state']);
    }

    public function testEnrollHasNoBearer(): void
    {
        $this->http->replies[] = FakeHttp::json(200, ['client_id' => 7, 'token' => 'secret']);
        $request = new EnrollRequest('enr', 'attic', null, 'h', 'linux', 'x86_64', true, 4, 8, 8000, '8.4.0', ['curl'], null, '0.1.0');

        $reply = $this->api->enroll($request);

        self::assertSame([7, 'secret'], [$reply->clientId, $reply->token]);
        self::assertSame(['X-Botfarm-Agent' => '0.1.0'], $this->http->calls[0]['headers']);
        self::assertSame('enr', $this->http->calls[0]['body']['enroll_token']);
    }

    public function testAck(): void
    {
        $this->http->replies[] = FakeHttp::json(200, []);
        $this->api->ack(new AckRequest([3], [3 => 'done']));

        self::assertSame(['/api/agent/ack'], $this->http->paths());
    }

    public function testNothingAnswers(): void
    {
        $this->http->replies[] = new TransportError('Connection refused');

        $this->expectApiError(0, 'unreachable', 'Connection refused');
    }

    public function testAnErrorReply(): void
    {
        $this->http->replies[] = FakeHttp::json(401, ['error' => 'unauthorized', 'message' => 'Unknown token']);

        $this->expectApiError(401, 'unauthorized', 'Unknown token');
    }

    public function testNotJson(): void
    {
        $this->http->replies[] = new HttpReply(502, '<html>Bad gateway</html>');

        $this->expectApiError(502, 'bad_reply', null);
    }

    public function testErrorWithoutACode(): void
    {
        $this->http->replies[] = FakeHttp::json(500, ['oops' => true]);

        $this->expectApiError(500, 'bad_reply', null);
    }

    public function testARedirectIsNotAnAnswer(): void
    {
        $this->http->replies[] = FakeHttp::json(302, []);

        $this->expectApiError(302, 'bad_reply', null);
    }

    public function testAReplyThatBreaksTheContract(): void
    {
        $this->http->replies[] = FakeHttp::json(200, ['server_time' => 'yesterday']);

        $this->expectApiError(200, 'bad_reply', null);
    }

    public function testEnrollReplyThatBreaksTheContract(): void
    {
        $this->http->replies[] = FakeHttp::json(200, ['client_id' => 'x']);
        $request = new EnrollRequest('enr', 'attic', null, 'h', 'linux', 'x86_64', true, 4, 8, 8000, '8.4.0', ['curl'], null, '0.1.0');

        $this->expectException(ApiException::class);
        $this->api->enroll($request);
    }

    private function expectApiError(int $status, string $code, ?string $message): void
    {
        try {
            $this->api->heartbeat($this->heartbeat());
            self::fail('No ApiException');
        } catch (ApiException $e) {
            self::assertSame([$status, $code], [$e->status, $e->errorCode]);
            if ($message !== null) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }
}
