<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

use Botfarm\Common\Clock;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Record\Code;
use Botfarm\Server\Store\Record\Project;

/**
 * Everything C3 needs to start a run on the repo as it is now: a snapshot, its `codes` row, and the
 * two tarballs. After this the scheduler offers the code's jobs (it skips a code with no bundle).
 */
final class CodeBundles
{
    public function __construct(
        private readonly Snapshotter $snapshots,
        private readonly Bundler $bundler,
        private readonly Codes $codes,
        private readonly Clock $clock,
    ) {
    }

    /**
     * @throws BundleException
     */
    public function prepare(Project $project): Code
    {
        $snapshot = $this->snapshots->take($project->repoPath);
        $code = $snapshot->code->toString();
        $existing = $this->codes->find($project->id, $code);
        $id = $existing === null
            ? $this->codes->add($project->id, $code, $snapshot->commit, $snapshot->tree, $this->clock->now())
            : $existing->id;

        $src = $this->bundler->src($project->repoPath, $project->name, $snapshot, self::exclude($project));

        // Cached by key: a vendor tarball is tens of MB and changes only with composer.lock or the kit
        $key = $this->bundler->vendorKey($project->repoPath);
        $vendor = $this->codes->vendor($key);
        if ($vendor === null || !is_file($this->bundler->vendorFile($key))) {
            $packed = $this->bundler->vendor($project->repoPath, $key);
            $this->codes->addVendor($key, $packed->sha256, $packed->bytes, $this->clock->now());
        }
        $this->codes->setBundle($id, $src->sha256, $src->bytes, $key);

        return $this->codes->get($id) ?? throw new \LogicException("Code {$code} vanished after it was bundled");
    }

    /**
     * A code that was bundled before, to play it again. It can't be packed anew: the repo has moved on, and a dirty
     * code was never a commit.
     *
     * @throws BundleException when it has no bundle (any more)
     */
    public function existing(Project $project, string $code): Code
    {
        $bundled = [];
        foreach ($this->codes->bundled($project->id) as $known) {
            if ($known->code === $code) {
                return $known;
            }
            $bundled[] = $known->code;
        }

        throw new BundleException(
            "{$project->name} has no bundle of code {$code}; only the codes of its last " . Pruner::KEEP_RUNS . ' runs are kept'
            . ($bundled === [] ? '' : ' (' . implode(', ', $bundled) . ')'),
        );
    }

    /** @return list<string> */
    private static function exclude(Project $project): array
    {
        $bundle = $project->manifest['bundle'] ?? [];
        $exclude = is_array($bundle) ? ($bundle['exclude'] ?? []) : [];

        return is_array($exclude) ? array_values(array_filter($exclude, is_string(...))) : [];
    }
}
