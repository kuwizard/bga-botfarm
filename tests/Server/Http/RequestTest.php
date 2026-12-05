<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Http;

use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Store\Record\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RequestTest extends TestCase
{
    public function testFromGlobals(): void
    {
        $request = Request::fromGlobals([
            'REQUEST_METHOD' => 'post',
            'REQUEST_URI' => '/api/agent/heartbeat?x=1',
            'QUERY_STRING' => 'token=abc&list[]=1',
            'REMOTE_ADDR' => '100.101.102.103',
            'HTTP_AUTHORIZATION' => 'Bearer t0k',
            'HTTP_X_BOTFARM_AGENT' => '0.1.0',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => '2',
            'HTTP_IGNORED_ARRAY' => ['not', 'a', 'string'],
            'argv' => [],
        ], '{}');

        self::assertSame(['POST', '/api/agent/heartbeat', '100.101.102.103', '{}'], [
            $request->method, $request->path, $request->remoteAddr, $request->body,
        ]);
        self::assertSame(['token' => 'abc', 'list' => ['1']], $request->query);
        self::assertSame([
            'authorization' => 'Bearer t0k',
            'x-botfarm-agent' => '0.1.0',
            'content-type' => 'application/json',
            'content-length' => '2',
        ], $request->headers());
        self::assertSame('0.1.0', $request->header('X-Botfarm-Agent'));
        self::assertNull($request->header('Origin'));
        self::assertSame('abc', $request->queryString('token'));
        self::assertNull($request->queryString('list'));
        self::assertNull($request->queryString('missing'));
    }

    public function testFromGlobalsDefaults(): void
    {
        $request = Request::fromGlobals([], '');
        self::assertSame(['GET', '/', [], [], ''], [$request->method, $request->path, $request->query, $request->headers(), $request->remoteAddr]);

        // Without QUERY_STRING the query comes from the URI; a URI without a path is "/"
        $request = Request::fromGlobals(['REQUEST_URI' => '?a=b'], '');
        self::assertSame(['/', ['a' => 'b']], [$request->path, $request->query]);
    }

    /** @return iterable<string, array{?string, ?string}> */
    public static function bearers(): iterable
    {
        yield 'plain' => ['Bearer abc123', 'abc123'];
        yield 'any case, extra spaces' => ['bearer   abc123  ', 'abc123'];
        yield 'missing' => [null, null];
        yield 'basic' => ['Basic dXNlcjpwYXNz', null];
        yield 'empty token' => ['Bearer ', null];
        yield 'two words' => ['Bearer a b', null];
    }

    #[DataProvider('bearers')]
    public function testBearer(?string $header, ?string $token): void
    {
        $request = new Request('POST', '/', [], $header === null ? [] : ['Authorization' => $header]);
        self::assertSame($token, $request->bearer());
    }

    public function testJson(): void
    {
        self::assertSame(['a' => 1], (new Request('POST', '/', body: '{"a": 1}'))->json());
        self::assertSame([], (new Request('POST', '/', body: '{}'))->json());
    }

    /** @return iterable<string, array{string, non-empty-string}> */
    public static function badBodies(): iterable
    {
        yield 'empty' => ['', 'The request body is empty'];
        yield 'blank' => ["  \n", 'The request body is empty'];
        yield 'not JSON' => ['{"a":', 'Cannot decode the request body as JSON'];
        yield 'a list' => ['[1, 2]', 'Expected a JSON object for the request body'];
        yield 'a number' => ['5', 'Expected a JSON object for the request body'];
    }

    /** @param non-empty-string $message */
    #[DataProvider('badBodies')]
    public function testBadJson(string $body, string $message): void
    {
        try {
            (new Request('POST', '/x', body: $body))->json();
            self::fail('No exception');
        } catch (HttpError $e) {
            self::assertSame([400, 'bad_json'], [$e->status, $e->error]);
            self::assertStringStartsWith($message, $e->getMessage());
        }
    }

    public function testClient(): void
    {
        $request = new Request('POST', '/api/agent/heartbeat', ['q' => '1'], ['X-A' => 'b'], 'body', '127.0.0.1');
        $client = new Client(7, 'mac', null, 'h', [], [], null, null, null, new \DateTimeImmutable(), null);
        $with = $request->withClient($client);

        self::assertSame($client, $with->client());
        self::assertSame([$request->method, $request->path, $request->query, $request->headers(), $request->body, $request->remoteAddr], [
            $with->method, $with->path, $with->query, $with->headers(), $with->body, $with->remoteAddr,
        ]);

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('No authenticated client on POST /api/agent/heartbeat');
        $request->client();
    }
}
