<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

use Botfarm\Server\Store\Record\Run;

/** The result of {@see RunService::create()}. */
final readonly class CreatedRun
{
    /** @param list<string> $replaced the runs `replace` stopped */
    public function __construct(
        public Run $run,
        public string $code,
        public array $replaced,
    ) {
    }
}
