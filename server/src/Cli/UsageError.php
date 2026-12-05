<?php

declare(strict_types=1);

namespace Botfarm\Server\Cli;

/** A command line `farm` can't run: the message and the usage go to stderr, exit 2. */
final class UsageError extends \RuntimeException
{
}
