<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

use Botfarm\Common\Json;
use Botfarm\Server\Store\Record\Client;

/**
 * One HTTP request: from PHP's globals under `php -S` ({@see fromGlobals()}), or built by hand in
 * tests. Immutable; the Kernel adds the authenticated client with {@see withClient()}.
 */
final readonly class Request
{
    /** @var array<string, string> by lower-case name */
    private array $headers;

    /**
     * @param string $path the URL's path, still percent-encoded (the Router decodes parameters)
     * @param array<int|string, mixed> $query as `parse_str` gives it
     * @param array<string, string> $headers any case; looked up case-insensitively
     */
    public function __construct(
        public string $method,
        public string $path,
        public array $query = [],
        array $headers = [],
        public string $body = '',
        public string $remoteAddr = '127.0.0.1',
        private ?Client $client = null,
    ) {
        $this->headers = array_change_key_case($headers, CASE_LOWER);
    }

    /**
     * @param array<string, mixed> $server `$_SERVER`
     * @param string $body `php://input`
     */
    public static function fromGlobals(array $server, string $body): self
    {
        $uri = self::string($server, 'REQUEST_URI') ?? '/';
        $path = parse_url($uri, PHP_URL_PATH);
        $queryString = self::string($server, 'QUERY_STRING') ?? (string) parse_url($uri, PHP_URL_QUERY);
        parse_str($queryString, $query);

        $headers = [];
        foreach ($server as $key => $value) {
            if (!is_string($value)) {
                continue;
            }
            if (str_starts_with($key, 'HTTP_')) {
                $headers[str_replace('_', '-', substr($key, 5))] = $value;
            } elseif ($key === 'CONTENT_TYPE' || $key === 'CONTENT_LENGTH') {
                // The CGI layer moves these two out of HTTP_*
                $headers[str_replace('_', '-', $key)] = $value;
            }
        }

        return new self(
            strtoupper(self::string($server, 'REQUEST_METHOD') ?? 'GET'),
            is_string($path) && $path !== '' ? $path : '/',
            $query,
            $headers,
            $body,
            self::string($server, 'REMOTE_ADDR') ?? '',
        );
    }

    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }

    /** @return array<string, string> by lower-case name */
    public function headers(): array
    {
        return $this->headers;
    }

    /** The token of `Authorization: Bearer <token>`, null when there is none. */
    public function bearer(): ?string
    {
        $value = $this->header('Authorization');
        if ($value === null || preg_match('/^Bearer\s+(\S+)\s*$/i', $value, $m) !== 1) {
            return null;
        }

        return $m[1];
    }

    /** A query parameter as text; null when missing or given as an array (`a[]=1`). */
    public function queryString(string $name): ?string
    {
        $value = $this->query[$name] ?? null;

        return is_string($value) ? $value : null;
    }

    /**
     * The body as a JSON object.
     *
     * @return array<string, mixed>
     * @throws HttpError 400 `bad_json` when it is empty, not JSON, or not an object
     */
    public function json(): array
    {
        if (trim($this->body) === '') {
            throw HttpError::badJson('The request body is empty; a JSON object was expected');
        }
        try {
            return Json::decodeObject($this->body, 'the request body');
        } catch (\JsonException $e) {
            throw HttpError::badJson($e->getMessage(), $e);
        }
    }

    public function withClient(Client $client): self
    {
        return new self($this->method, $this->path, $this->query, $this->headers, $this->body, $this->remoteAddr, $client);
    }

    /** @throws \LogicException on a route that is not `Access::Agent`, where nobody authenticated */
    public function client(): Client
    {
        return $this->client ?? throw new \LogicException("No authenticated client on {$this->method} {$this->path}: is the route Access::Agent?");
    }

    /** @param array<string, mixed> $server */
    private static function string(array $server, string $key): ?string
    {
        $value = $server[$key] ?? null;

        return is_string($value) ? $value : null;
    }
}
