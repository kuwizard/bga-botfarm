<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

/** Triage that can't be done as asked; the message says why and is shown as it is. */
final class TriageError extends \RuntimeException
{
}
