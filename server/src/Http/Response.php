<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\ErrorResponse;

/**
 * One HTTP reply: a body in memory (JSON, HTML, text), a file sent from disk (bundles, assets), or
 * a stream written by a callback. Immutable; {@see send()} is the only part that talks to PHP's
 * output.
 */
final readonly class Response
{
    /**
     * @param array<string, string> $headers
     * @param ?\Closure(): void $stream writes the body with echo
     */
    private function __construct(
        public int $status,
        private array $headers,
        private string $body = '',
        private ?string $file = null,
        private ?\Closure $stream = null,
    ) {
    }

    /** JSON, never cached: every JSON reply is state that changes. Pass `new \stdClass()` for `{}`. */
    public static function json(mixed $data, int $status = 200): self
    {
        return new self($status, [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store',
        ], Json::encode($data, 'the reply'));
    }

    /** §4.3's error reply. */
    public static function error(int $status, string $error, string $message): self
    {
        return self::json((new ErrorResponse($error, $message))->toArray(), $status);
    }

    public static function html(string $html, int $status = 200): self
    {
        return new self($status, ['Content-Type' => 'text/html; charset=utf-8'], $html);
    }

    public static function text(string $text, int $status = 200, string $contentType = 'text/plain; charset=utf-8'): self
    {
        return new self($status, ['Content-Type' => $contentType], $text);
    }

    /**
     * A file from disk, read only when sent: a vendor bundle is tens of MB.
     *
     * @throws \InvalidArgumentException when it isn't a readable file
     */
    public static function file(string $path, string $contentType): self
    {
        if (!is_file($path) || !is_readable($path)) {
            throw new \InvalidArgumentException("Not a readable file: {$path}");
        }

        return new self(200, ['Content-Type' => $contentType, 'Content-Length' => (string) filesize($path)], '', $path);
    }

    /** @param \Closure(): void $writer echoes the body */
    public static function stream(\Closure $writer, string $contentType, int $status = 200): self
    {
        return new self($status, ['Content-Type' => $contentType], '', null, $writer);
    }

    /** Replaces a header of the same name, whatever its case. */
    public function withHeader(string $name, string $value): self
    {
        $headers = [];
        foreach ($this->headers as $key => $old) {
            if (strcasecmp($key, $name) !== 0) {
                $headers[$key] = $old;
            }
        }
        $headers[$name] = $value;

        return new self($this->status, $headers, $this->body, $this->file, $this->stream);
    }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        $response = $this;
        foreach ($headers as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }

    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    /** The whole body as text, whatever its kind; for tests and small replies. */
    public function body(): string
    {
        ob_start();
        try {
            $this->writeBody();
        } finally {
            $body = (string) ob_get_clean();
        }

        return $body;
    }

    /** Writes the status, headers and body to PHP's output. */
    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        $this->writeBody();
    }

    private function writeBody(): void
    {
        if ($this->stream !== null) {
            ($this->stream)();
        } elseif ($this->file !== null) {
            readfile($this->file);
        } else {
            echo $this->body;
        }
    }
}
