<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

/** Another run took a `new:` seed between picking it and storing the run; {@see RunService::create()} picks again. */
final class SeedsTaken extends RunError
{
}
