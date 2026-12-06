<?php

declare(strict_types=1);

namespace Botfarm\Agent\Http;

/** The server could not be reached. The agent backs off and tries again; the games go on. */
final class TransportError extends \RuntimeException
{
}
