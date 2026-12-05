<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Http;

use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        $this->router->post('/api/agent/heartbeat', Access::Agent, self::reply('heartbeat'));
        $this->router->get('/api/agent/bundle/{project}/{code}/src.tar.gz', Access::Agent, self::reply('src'));
        $this->router->add('delete', '/api/ui/runs/{run}', Access::Ui, self::reply('delete run'));
        $this->router->get('/api/ui/runs/{run}', Access::Ui, self::reply('show run'));
        $this->router->get('/api/ui/runs/latest', Access::Ui, self::reply('never: the pattern above wins'));
    }

    /** @return \Closure(Request, array<string, string>): Response */
    private static function reply(string $text): \Closure
    {
        return static fn(Request $request, array $params): Response => Response::text($text);
    }

    public function testMatchesWithDecodedParameters(): void
    {
        [$route, $params] = $this->router->match(new Request('GET', '/api/agent/bundle/nemesis/0123456789%2Babcdef12/src.tar.gz'));
        self::assertSame(['GET', Access::Agent, 'src'], [$route->method, $route->access, ($route->handler)(new Request('GET', '/'), [])->body()]);
        self::assertSame(['project' => 'nemesis', 'code' => '0123456789+abcdef12'], $params);

        [$route, $params] = $this->router->match(new Request('POST', '/api/agent/heartbeat'));
        self::assertSame(['/api/agent/heartbeat', []], [$route->pattern, $params]);
    }

    public function testFirstMatchWins(): void
    {
        [$route, $params] = $this->router->match(new Request('GET', '/api/ui/runs/latest'));
        self::assertSame(['/api/ui/runs/{run}', ['run' => 'latest']], [$route->pattern, $params]);
        self::assertSame('DELETE', $this->router->match(new Request('DELETE', '/api/ui/runs/x'))[0]->method);
    }

    /** @return iterable<string, array{string, string, int, string, ?string}> */
    public static function misses(): iterable
    {
        yield 'unknown path' => ['GET', '/nope', 404, 'No route for GET /nope', null];
        yield 'parameter over a slash' => ['GET', '/api/agent/bundle/a/b/c/src.tar.gz', 404, 'No route for GET /api/agent/bundle/a/b/c/src.tar.gz', null];
        yield 'empty parameter' => ['GET', '/api/agent/bundle//x/src.tar.gz', 404, 'No route for GET /api/agent/bundle//x/src.tar.gz', null];
        yield 'trailing slash' => ['POST', '/api/agent/heartbeat/', 404, 'No route for POST /api/agent/heartbeat/', null];
        yield 'wrong method' => ['GET', '/api/agent/heartbeat', 405, 'GET is not allowed on /api/agent/heartbeat', 'POST'];
        yield 'wrong method, several allowed' => ['PUT', '/api/ui/runs/latest', 405, 'PUT is not allowed on /api/ui/runs/latest', 'DELETE, GET'];
    }

    #[DataProvider('misses')]
    public function testMisses(string $method, string $path, int $status, string $message, ?string $allow): void
    {
        try {
            $this->router->match(new Request($method, $path));
            self::fail('No exception');
        } catch (HttpError $e) {
            self::assertSame([$status, $message], [$e->status, $e->getMessage()]);
            self::assertSame($allow, $e->headers['Allow'] ?? null);
            self::assertSame($status === 404 ? 'not_found' : 'method_not_allowed', $e->error);
        }
    }

    public function testRoutes(): void
    {
        self::assertSame(
            ['POST /api/agent/heartbeat', 'GET /api/agent/bundle/{project}/{code}/src.tar.gz', 'DELETE /api/ui/runs/{run}', 'GET /api/ui/runs/{run}', 'GET /api/ui/runs/latest'],
            array_map(static fn($r) => "{$r->method} {$r->pattern}", $this->router->routes()),
        );
    }

    public function testTwiceIsAnError(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('Route POST /api/agent/heartbeat is defined twice');
        $this->router->add('post', '/api/agent/heartbeat', Access::Public, self::reply('again'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function badPatterns(): iterable
    {
        yield 'relative' => ['api/x', 'A route pattern starts with /: api/x'];
        yield 'unclosed' => ['/a/{name', 'Bad parameter in route pattern /a/{name'];
        yield 'bad name' => ['/a/{1x}', 'Bad parameter in route pattern /a/{1x}'];
        yield 'twice' => ['/a/{x}/{x}', 'Parameter {x} twice in route pattern /a/{x}/{x}'];
    }

    #[DataProvider('badPatterns')]
    public function testBadPatterns(string $pattern, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        $this->router->get($pattern, Access::Public, self::reply('x'));
    }

    public function testRegexCharactersInPatternsAreLiteral(): void
    {
        $router = new Router();
        $router->get('/release/{version}.tar.gz', Access::Public, self::reply('release'));
        self::assertSame(['version' => '0.2.0'], $router->match(new Request('GET', '/release/0.2.0.tar.gz'))[1]);
        $this->expectException(HttpError::class);
        $router->match(new Request('GET', '/release/0.2.0Xtar.gz'));
    }
}
