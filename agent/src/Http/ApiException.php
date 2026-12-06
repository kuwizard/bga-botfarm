<?php

declare(strict_types=1);

namespace Botfarm\Agent\Http;

/**
 * The server's answer was an error (`{"error": code, "message": …}`, PLAN.md §4.3), or no answer
 * at all (`status` 0, code `unreachable`). The agent acts on the code, never on the message (§4.8).
 */
final class ApiException extends \RuntimeException
{
    public function __construct(public readonly int $status, public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }
}
