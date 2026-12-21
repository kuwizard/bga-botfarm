<?php

declare(strict_types=1);

namespace Botfarm\Server\Releases;

use Botfarm\Common\CodeId;

/** Where the agent releases live: `<dir>/<version>.tar.gz` (the server home's `release/`, §7.7). */
final readonly class ReleaseStore
{
    public function __construct(public string $dir)
    {
    }

    /** The version reaches this from a URL too, so it is checked before it becomes a path. */
    public function path(string $version): string
    {
        if (!CodeId::isValid($version)) {
            throw new \InvalidArgumentException("Not an agent version: \"{$version}\"");
        }

        return "{$this->dir}/{$version}.tar.gz";
    }
}
