<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Ui;

use PHPUnit\Framework\TestCase;

/**
 * Runs the dashboard's JS tests (`js/*.test.js`) with Node's own test runner, so `composer test` covers
 * them too. Node is needed for nothing else (D-BF-1: no build step), so without it they are skipped.
 */
final class AssetsTest extends TestCase
{
    public function testTheJsTestsPass(): void
    {
        exec('command -v node', $found, $missing);
        if ($missing !== 0) {
            self::markTestSkipped('node is not on the PATH');
        }
        $files = glob(__DIR__ . '/js/*.test.js');
        self::assertIsArray($files);
        self::assertNotEmpty($files);

        // The assets are ES modules without a package.json to say so: Node detects that by itself from 22.7 on
        exec('node --test ' . implode(' ', array_map(escapeshellarg(...), $files)) . ' 2>&1', $output, $exit);

        self::assertSame(0, $exit, implode("\n", $output));
    }
}
