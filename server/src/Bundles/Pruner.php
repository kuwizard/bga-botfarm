<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Runs;

/**
 * Deletes tarballs nobody can need any more (C2): a project keeps the codes of its last 10 runs,
 * and a vendor tarball stays while a kept code points at it. Run it after a run was created (C3),
 * so the new code is already kept by its run.
 */
final class Pruner
{
    public const int KEEP_RUNS = 10;

    public function __construct(
        private readonly BundleStore $store,
        private readonly Codes $codes,
        private readonly Runs $runs,
    ) {
    }

    /** @return int how many src tarballs were deleted */
    public function prune(Project $project): int
    {
        $keep = $this->runs->recentCodeIds($project->id, self::KEEP_RUNS);
        $pruned = 0;
        foreach ($this->codes->bundled($project->id) as $code) {
            if (in_array($code->id, $keep, true)) {
                continue;
            }
            // The row goes first: a download of a code with a row but no file is a 404 either way,
            // but a row without a file must never be offered to an agent
            $this->codes->clearBundle($code->id);
            $this->store->removeCode($project->name, $code->code);
            $pruned++;
        }
        $this->pruneVendors();

        return $pruned;
    }

    /** Deletes the vendor tarballs no code points at. */
    public function pruneVendors(): void
    {
        foreach ($this->codes->unusedVendors() as $vendor) {
            $this->codes->deleteVendor($vendor->key);
            $this->store->removeVendor($vendor->key);
        }
    }
}
