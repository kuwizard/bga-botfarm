<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Projects;

use Botfarm\Common\Json;
use Botfarm\Server\Projects\Manifest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/** `doc/ADDING_A_PROJECT.md` is copied from by hand, so its manifest must stay one the server takes. */
#[CoversNothing]
final class AddingAProjectTest extends TestCase
{
    public function testTheExampleManifestIsValid(): void
    {
        $doc = (string) file_get_contents(dirname(__DIR__, 3) . '/doc/ADDING_A_PROJECT.md');
        if (preg_match('/^```json\n(\{\n.*?^\})\n```$/ms', $doc, $m) !== 1) {
            self::fail('no whole manifest in the document');
        }

        $manifest = Manifest::parse(Json::decode($m[1], 'the example'));

        self::assertSame('bombbusters', $manifest['name']);
    }
}
