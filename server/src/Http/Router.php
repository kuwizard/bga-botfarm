<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

/**
 * Method + pattern → handler. Routes are tried in the order added; the first whose pattern and
 * method match wins. A path that some route matches with another method is a 405 with `Allow`,
 * not a 404, so a client sending GET where POST is wanted learns why.
 */
final class Router
{
    /** @var list<Route> */
    private array $routes = [];

    /** @param \Closure(Request, array<string, string>): Response $handler */
    public function add(string $method, string $pattern, Access $access, \Closure $handler): void
    {
        $method = strtoupper($method);
        foreach ($this->routes as $route) {
            if ($route->method === $method && $route->pattern === $pattern) {
                throw new \LogicException("Route {$method} {$pattern} is defined twice");
            }
        }
        $this->routes[] = new Route($method, $pattern, $access, $handler);
    }

    /** @param \Closure(Request, array<string, string>): Response $handler */
    public function get(string $pattern, Access $access, \Closure $handler): void
    {
        $this->add('GET', $pattern, $access, $handler);
    }

    /** @param \Closure(Request, array<string, string>): Response $handler */
    public function post(string $pattern, Access $access, \Closure $handler): void
    {
        $this->add('POST', $pattern, $access, $handler);
    }

    /**
     * @return array{Route, array<string, string>} the route and its decoded parameters
     * @throws HttpError 404 when no route has the path, 405 when none has it with this method
     */
    public function match(Request $request): array
    {
        $allowed = [];
        foreach ($this->routes as $route) {
            $params = $route->match($request->path);
            if ($params === null) {
                continue;
            }
            if ($route->method === $request->method) {
                return [$route, $params];
            }
            $allowed[] = $route->method;
        }
        if ($allowed !== []) {
            throw HttpError::methodNotAllowed($request->method, $request->path, array_values(array_unique($allowed)));
        }

        throw HttpError::notFound("No route for {$request->method} {$request->path}");
    }

    /** @return list<Route> */
    public function routes(): array
    {
        return $this->routes;
    }
}
