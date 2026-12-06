<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

use Botfarm\Common\CodeId;

/** The working tree of a repo at one moment, as git sees it (C2). */
final readonly class Snapshot
{
    public function __construct(
        /** Full hash of HEAD */
        public string $commit,
        /** Full hash of the tree of the working tree, untracked files included, ignored ones left out */
        public string $tree,
        public CodeId $code,
        /** HEAD's commit time, the mtime of every file in the tarball: the same tree gives the same bytes */
        public \DateTimeImmutable $commitTime,
    ) {
    }
}
