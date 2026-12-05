<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

/**
 * One method + pattern → handler. A pattern is a path whose `{name}` parts match one segment each
 * (`/api/agent/bundle/{project}/{code}/src.tar.gz`).
 */
final readonly class Route
{
    public string $regex;

    /**
     * @param \Closure(Request, array<string, string>): Response $handler gets the decoded `{name}` parameters
     */
    public function __construct(
        public string $method,
        public string $pattern,
        public Access $access,
        public \Closure $handler,
    ) {
        if (!str_starts_with($pattern, '/')) {
            throw new \InvalidArgumentException("A route pattern starts with /: {$pattern}");
        }
        $parts = preg_split('/\{([a-z_][a-z0-9_]*)\}/i', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        $regex = '';
        $names = [];
        foreach ($parts === false ? [$pattern] : $parts as $i => $part) {
            if ($i % 2 === 0) {
                if (str_contains($part, '{') || str_contains($part, '}')) {
                    throw new \InvalidArgumentException("Bad parameter in route pattern {$pattern}");
                }
                $regex .= preg_quote($part, '#');
            } else {
                if (in_array($part, $names, true)) {
                    throw new \InvalidArgumentException("Parameter {{$part}} twice in route pattern {$pattern}");
                }
                $names[] = $part;
                $regex .= "(?P<{$part}>[^/]+)";
            }
        }
        $this->regex = "#^{$regex}$#";
    }

    /** @return ?array<string, string> the decoded parameters when `$path` matches, else null */
    public function match(string $path): ?array
    {
        if (preg_match($this->regex, $path, $m) !== 1) {
            return null;
        }
        $params = [];
        foreach ($m as $key => $value) {
            if (is_string($key)) {
                $params[$key] = rawurldecode($value);
            }
        }

        return $params;
    }
}
