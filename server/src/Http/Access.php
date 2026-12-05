<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

/** Who may call a route; the Kernel checks it through {@see Auth} before the handler runs. */
enum Access
{
    /** An enrolled, not retired client: `Authorization: Bearer <token>` (§4.3). */
    case Agent;

    /** The dashboard and the CLI: from localhost or the tailnet only, no password (Q-BF-5). */
    case Ui;

    /** No check: enroll and the installers carry an enroll token of their own (§4.3). */
    case Public;
}
