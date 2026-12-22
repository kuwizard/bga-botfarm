<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

/**
 * A request the server refuses. The Kernel turns it into §4.3's error reply,
 * `{"error": "<code>", "message": "…"}`, with this status.
 *
 * The codes are listed in PROTOCOL.md §4.8; an agent acts on the code, never on the message.
 */
final class HttpError extends \RuntimeException
{
    /** @param array<string, string> $headers sent with the error reply (`Allow` on a 405) */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        string $message,
        public readonly array $headers = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function badRequest(string $message, ?\Throwable $previous = null): self
    {
        return new self(400, 'bad_request', $message, [], $previous);
    }

    public static function badJson(string $message, ?\Throwable $previous = null): self
    {
        return new self(400, 'bad_json', $message, [], $previous);
    }

    public static function unauthorized(string $message): self
    {
        // RFC 9110: a 401 names the scheme it wants
        return new self(401, 'unauthorized', $message, ['WWW-Authenticate' => 'Bearer']);
    }

    public static function forbidden(string $message): self
    {
        return new self(403, 'forbidden', $message);
    }

    public static function notFound(string $message): self
    {
        return new self(404, 'not_found', $message);
    }

    /** A valid request that doesn't apply now: a finished run to pause, a retired client to command. */
    public static function refused(string $message, ?\Throwable $previous = null): self
    {
        return new self(409, 'refused', $message, [], $previous);
    }

    /** @param list<string> $allowed */
    public static function methodNotAllowed(string $method, string $path, array $allowed): self
    {
        return new self(405, 'method_not_allowed', "{$method} is not allowed on {$path}", ['Allow' => implode(', ', $allowed)]);
    }
}
