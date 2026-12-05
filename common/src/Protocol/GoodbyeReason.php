<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/** Why the agent says goodbye (§4.3, "The goodbye"). */
enum GoodbyeReason: string
{
    /**
     * A signal from outside: the service was stopped, Windows or WSL is going down. The server
     * returns the client's leases to `pending` at once and shows it `offline`.
     */
    case Shutdown = 'shutdown';

    /**
     * A self-update, `restart_agent`, the launcher's rollback: the agent is back within seconds and
     * resumes what it holds, so the server keeps its leases and shows it `restarting`.
     */
    case Restart = 'restart';
}
