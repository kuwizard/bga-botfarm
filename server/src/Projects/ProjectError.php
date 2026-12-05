<?php

declare(strict_types=1);

namespace Botfarm\Server\Projects;

/** A project can't be added, refreshed or found; the message says why and is shown as it is. */
final class ProjectError extends \RuntimeException
{
}
