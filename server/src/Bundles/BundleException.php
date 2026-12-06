<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

/** A snapshot or a tarball could not be made: git or tar failed, or the repo is not ready (C2). */
final class BundleException extends \RuntimeException
{
}
