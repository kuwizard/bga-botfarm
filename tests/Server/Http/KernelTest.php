<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Http;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\LogLevel;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Kernel;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use Botfarm\Server\Store\Clients;
use Botfarm\Tests\Server\Store\StoreTestCase;

/** The Kernel in-process, against a migrated in-memory store: no socket (B2). */
final class KernelTest extends StoreTestCase
{
    private Kernel $kernel;

    /** @var list<array<string, mixed>> */
    private array $logged = [];

    protected function setUp(): void
    {
        parent::setUp();
        $clients = new Clients($this->store);
        $clients->add('attic-laptop', null, Auth::hashToken('laptop-token'), [], [], $this->clock->now());

        $router = new Router();
        $router->post('/api/agent/heartbeat', Access::Agent, static fn(Request $r, array $p): Response => Response::json(['client' => $r->client()->name]));
        $router->post('/api/agent/enroll', Access::Public, static fn(Request $r, array $p): Response => Response::json(['body' => $r->json()]));
        $router->post('/api/agent/strict', Access::Agent, static function (Request $r, array $p): Response {
            HeartbeatRequest::fromArray($r->json(), 'heartbeat');

            return Response::json([]);
        });
        $router->get('/api/ui/runs/{run}', Access::Ui, static fn(Request $r, array $p): Response => Response::json($p));
        $router->post('/api/ui/runs/{run}/stop', Access::Ui, static fn(Request $r, array $p): Response => Response::json(['stopped' => $p['run']]));
        $router->get('/api/ui/teapot', Access::Ui, static fn(Request $r, array $p): Response => throw new HttpError(418, 'teapot', 'Short and stout', ['X-Why' => 'tea']));
        $router->get('/api/ui/broken', Access::Ui, static fn(Request $r, array $p): Response => throw new \RuntimeException('Disk full at /secret/path'));

        $log = new Log(null, $this->clock, LogLevel::Debug);
        $log->onRecord(function (array $record): void {
            $this->logged[] = $record;
        });
        $this->kernel = new Kernel($router, new Auth($clients), $log, static fn(): string => 'req-1');
    }

    /** @return array{int, array<string, mixed>, ?string} status, decoded body, X-Request-Id */
    private function call(Request $request): array
    {
        $response = $this->kernel->handle($request);
        self::assertSame('application/json; charset=utf-8', $response->header('Content-Type'));

        return [$response->status, Json::decodeObject($response->body()), $response->header('X-Request-Id')];
    }

    public function testAgentWithoutATokenIs401(): void
    {
        $response = $this->kernel->handle(new Request('POST', '/api/agent/heartbeat', body: '{}'));
        self::assertSame(401, $response->status);
        self::assertSame('{"error":"unauthorized","message":"Missing \"Authorization: Bearer <token>\""}', $response->body());
        self::assertSame(['Bearer', 'req-1'], [$response->header('WWW-Authenticate'), $response->header('X-Request-Id')]);

        self::assertCount(1, $this->logged);
        self::assertSame(['warn', 'http_refused', 'POST /api/agent/heartbeat → 401: Missing "Authorization: Bearer <token>"'], [
            $this->logged[0]['level'], $this->logged[0]['kind'], $this->logged[0]['text'],
        ]);
        $context = $this->logged[0]['context'];
        self::assertIsArray($context);
        self::assertSame(['req-1', 'POST', '/api/agent/heartbeat', '127.0.0.1', 401], [
            $context['request'], $context['method'], $context['path'], $context['remote'], $context['status'],
        ]);
        self::assertSame(HttpError::class, $context['exception']['class'] ?? null);
        self::assertArrayNotHasKey('agent', $context);
    }

    public function testAgentWithAWrongTokenIs401(): void
    {
        self::assertSame(
            [401, ['error' => 'unauthorized', 'message' => 'Unknown client token; enroll again'], 'req-1'],
            $this->call(new Request('POST', '/api/agent/heartbeat', [], ['Authorization' => 'Bearer nope', 'X-Botfarm-Agent' => '0.1.0'])),
        );
        self::assertSame('0.1.0', $this->logged[0]['context']['agent'] ?? null);
    }

    public function testAgentWithItsTokenReachesTheHandler(): void
    {
        self::assertSame(
            [200, ['client' => 'attic-laptop'], 'req-1'],
            $this->call(new Request('POST', '/api/agent/heartbeat', [], ['Authorization' => 'Bearer laptop-token'], '{}', '100.80.1.2')),
        );
        self::assertSame([], $this->logged);
    }

    public function testPublicNeedsNoToken(): void
    {
        self::assertSame([200, ['body' => ['enroll_token' => 'x']], 'req-1'], $this->call(new Request('POST', '/api/agent/enroll', body: '{"enroll_token":"x"}', remoteAddr: '8.8.8.8')));
    }

    public function testBadJsonIs400(): void
    {
        [$status, $body] = $this->call(new Request('POST', '/api/agent/enroll', body: '{oops'));
        self::assertSame([400, 'bad_json'], [$status, $body['error']]);
        self::assertStringStartsWith('Cannot decode the request body as JSON: Syntax error in "{oops"', (string) $body['message']);
    }

    public function testABodyAgainstTheContractIs400WithThePath(): void
    {
        [$status, $body] = $this->call(new Request('POST', '/api/agent/strict', [], ['Authorization' => 'Bearer laptop-token'], '{"agent_version": 5}'));
        self::assertSame([400, 'bad_request'], [$status, $body['error']]);
        self::assertStringStartsWith('heartbeat', (string) $body['message']);
        self::assertSame(['warn', 400], [$this->logged[0]['level'], $this->logged[0]['context']['status'] ?? null]);
    }

    public function testUiFromTheTailnetAndLocalhost(): void
    {
        self::assertSame([200, ['run' => 'nemesis/20261205-120000'], 'req-1'], $this->call(new Request('GET', '/api/ui/runs/nemesis%2F20261205-120000', remoteAddr: '100.100.100.100')));
        self::assertSame([200, ['stopped' => 'x'], 'req-1'], $this->call(new Request('POST', '/api/ui/runs/x/stop', [], ['Host' => 'localhost:8787', 'Origin' => 'http://localhost:8787'])));
    }

    public function testUiFromTheLanIs403(): void
    {
        self::assertSame(
            [403, ['error' => 'forbidden', 'message' => 'The dashboard answers on localhost and the tailnet only, not 192.168.1.20'], 'req-1'],
            $this->call(new Request('GET', '/api/ui/runs/x', remoteAddr: '192.168.1.20')),
        );
    }

    public function testUiCrossSiteWriteIs403(): void
    {
        [$status, $body] = $this->call(new Request('POST', '/api/ui/runs/x/stop', [], ['Host' => 'localhost:8787', 'Origin' => 'https://evil.example']));
        self::assertSame([403, 'Cross-site request from https://evil.example refused'], [$status, $body['message']]);
    }

    public function testRoutingErrors(): void
    {
        self::assertSame([404, ['error' => 'not_found', 'message' => 'No route for GET /nope'], 'req-1'], $this->call(new Request('GET', '/nope')));

        $response = $this->kernel->handle(new Request('GET', '/api/agent/heartbeat'));
        self::assertSame([405, 'POST'], [$response->status, $response->header('Allow')]);
        self::assertSame('{"error":"method_not_allowed","message":"GET is not allowed on /api/agent/heartbeat"}', $response->body());
    }

    public function testAHandlersHttpErrorKeepsItsStatusAndHeaders(): void
    {
        $response = $this->kernel->handle(new Request('GET', '/api/ui/teapot'));
        self::assertSame([418, 'tea', '{"error":"teapot","message":"Short and stout"}'], [$response->status, $response->header('X-Why'), $response->body()]);
    }

    public function testAnExceptionIs500AndLoggedWithTheRequestId(): void
    {
        self::assertSame(
            [500, ['error' => 'internal', 'message' => 'Internal server error (request req-1); see the server log'], 'req-1'],
            $this->call(new Request('GET', '/api/ui/broken')),
        );
        self::assertCount(1, $this->logged);
        $record = $this->logged[0];
        self::assertSame(['error', 'http_exception', 'GET /api/ui/broken → 500: Disk full at /secret/path'], [$record['level'], $record['kind'], $record['text']]);
        $context = $record['context'];
        self::assertIsArray($context);
        self::assertSame(['req-1', 500, \RuntimeException::class, 'Disk full at /secret/path'], [
            $context['request'], $context['status'], $context['exception']['class'], $context['exception']['message'],
        ]);
        self::assertStringContainsString('KernelTest', (string) $context['trace']);
    }

    public function testRequestIdsAreRandomByDefault(): void
    {
        $kernel = new Kernel(new Router(), new Auth(new Clients($this->store)), new Log(null, $this->clock));
        $first = $kernel->handle(new Request('GET', '/'))->header('X-Request-Id');
        $second = $kernel->handle(new Request('GET', '/'))->header('X-Request-Id');
        self::assertMatchesRegularExpression('/^[0-9a-f]{12}$/', (string) $first);
        self::assertNotSame($first, $second);
    }
}
