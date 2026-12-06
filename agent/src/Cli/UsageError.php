<?php

declare(strict_types=1);

namespace Botfarm\Agent\Cli;

/** A command line the agent CLI can't run: the message and the usage go to stderr, exit 2. */
final class UsageError extends \RuntimeException
{
}
