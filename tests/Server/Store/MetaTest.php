<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Server\Store\Meta;

final class MetaTest extends StoreTestCase
{
    public function testGetSetDeleteAndPrefix(): void
    {
        $meta = new Meta($this->store);
        self::assertNull($meta->get('started_at'));
        $meta->set('started_at', '2026-12-05T12:00:00Z');
        $meta->set('started_at', '2026-12-05T13:00:00Z');
        $meta->set('look.theme', null);
        $meta->set('look_x', 'not under look.');
        self::assertSame('2026-12-05T13:00:00Z', $meta->get('started_at'));
        self::assertSame(['look.theme' => null], $meta->withPrefix('look.'));
        $meta->delete('started_at');
        self::assertNull($meta->get('started_at'));
    }
}
