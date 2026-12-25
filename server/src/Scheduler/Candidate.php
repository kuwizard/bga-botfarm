<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

use Botfarm\Common\Protocol\Bundle;
use Botfarm\Server\Store\Record\Run;

/** A run a client may lease from, during one lease (§4.5). */
final class Candidate
{
    /** Jobs of the run leased right now, by any client, counting this lease's. */
    public int $leased = 0;

    public function __construct(
        public readonly Run $run,
        public readonly string $project,
        public readonly string $code,
        public readonly ProjectRules $rules,
        /** The manifest's, or the client's `batch_size_override` */
        public readonly int $batchSize,
        public readonly Bundle $bundle,
        /** The run's, or {@see Away}'s; null = an ordinary run */
        public readonly ?float $offlineHours,
    ) {
    }

    /** Fair share (§4.5 step 2): jobs leased per unit of weight. A weight of 0 or less goes last. */
    public function share(): float
    {
        return $this->run->weight > 0 ? $this->leased / $this->run->weight : INF;
    }
}
