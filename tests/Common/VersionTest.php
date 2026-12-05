<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common;

use Botfarm\Common\Version;
use PHPUnit\Framework\TestCase;

/** Smoke test: the autoloader, PHPUnit and the Common namespace are wired up. */
final class VersionTest extends TestCase
{
    public function testVersionIsSemver(): void
    {
        self::assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', Version::CURRENT);
    }
}
