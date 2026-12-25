<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Games with other developers carry a copy of the kit (Q-BF-12), as their `composer install` can't need
 * this repository. After a change to `packages/bot-kit`, copy `src/` and `bin/` there again.
 */
#[CoversNothing]
final class CopiesTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function games(): iterable
    {
        yield 'Trickerion' => ['bga-trickerion'];
    }

    #[DataProvider('games')]
    public function testTheCopyIsTheKit(string $repo): void
    {
        $root = dirname(__DIR__, 2);
        $copy = dirname($root) . "/{$repo}/tools/botfarm-kit";
        if (!is_dir($copy)) {
            self::markTestSkipped("no {$copy} on this computer");
        }

        foreach (['src', 'bin'] as $dir) {
            self::assertSame(self::files("{$root}/packages/bot-kit/{$dir}"), self::files("{$copy}/{$dir}"), "copy packages/bot-kit/{$dir} to {$copy}/{$dir}");
        }
    }

    /** @return array<string, string> file name => its content's hash; both folders are flat */
    private static function files(string $dir): array
    {
        $files = [];
        foreach (new \FilesystemIterator($dir) as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[$file->getFilename()] = (string) sha1_file($file->getPathname());
            }
        }
        ksort($files);

        return $files;
    }
}
