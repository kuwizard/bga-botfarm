<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Server\Store\Releases;

final class ReleasesTest extends StoreTestCase
{
    public function testReleasesAreNumberedInTheOrderTheyWereFirstPublished(): void
    {
        $releases = new Releases($this->store);
        $releases->put('ffffffffff', str_repeat('1', 64), 10, $this->clock->now(), 'first');
        $releases->put('aaaaaaaaaa', str_repeat('2', 64), 20, $this->clock->now()); // within the same second
        $this->clock->advance(60);
        $releases->put('cccccccccc+01234567', str_repeat('3', 64), 30, $this->clock->now());

        // Its file was lost and built again: still the first
        $this->clock->advance(60);
        $releases->put('ffffffffff', str_repeat('4', 64), 40, $this->clock->now(), 'again');

        self::assertSame(
            ['v1 (ffffffffff)', 'v2 (aaaaaaaaaa)', 'v3 (cccccccccc+01234567)', '0.1.0'],
            array_map($releases->label(...), ['ffffffffff', 'aaaaaaaaaa', 'cccccccccc+01234567', '0.1.0']),
        );
        $first = $releases->get('ffffffffff');
        self::assertNotNull($first);
        self::assertSame([str_repeat('4', 64), 40, 'again'], [$first->sha256, $first->bytes, $first->note]);
    }
}
