<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workspace;

/**
 * A code's workspace could not be made ready (PLAN.md §7.2 E3). The jobs of that code get no game
 * played: the pool (E4) answers each with a `setup` error carrying this message.
 */
final class WorkspaceException extends \RuntimeException
{
    /** @param bool $retryable whether the same bundle may work later (a broken line, a full disk); false when it never will on this computer (PHP too old, no `botfarm.json`) */
    public function __construct(string $message, public readonly bool $retryable = true)
    {
        parent::__construct($message);
    }
}
