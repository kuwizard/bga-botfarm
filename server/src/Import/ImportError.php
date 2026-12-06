<?php

declare(strict_types=1);

namespace Botfarm\Server\Import;

/** A project's history can't be imported; the message says why and is shown as it is. */
final class ImportError extends \RuntimeException
{
}
