<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

/** A run can't be created or changed; the message says why and is shown as it is. */
final class RunError extends \RuntimeException
{
}
