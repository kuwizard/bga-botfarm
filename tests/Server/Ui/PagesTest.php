<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Ui;

use Botfarm\Common\Log;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Meta;
use Botfarm\Tests\Server\Store\StoreTestCase;

final class PagesTest extends StoreTestCase
{
    public function testThePlaceholderAnswersOnLocalhostAndTheTailnet(): void
    {
        $app = App::create($this->store, new Log(null, $this->clock), $this->clock);

        $response = $app->handle(new Request('GET', '/'));
        self::assertSame([200, 'text/html; charset=utf-8'], [$response->status, $response->header('Content-Type')]);
        self::assertStringContainsString('Server time 2026-12-05T12:00:00Z; started or woke at unknown; last tick never.', $response->body());

        $meta = new Meta($this->store);
        $meta->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
        $meta->set(Ticker::LAST_TICK_KEY, '2026-12-05T11:59:55Z');
        $response = $app->handle(new Request('GET', '/', remoteAddr: '100.64.0.7'));
        self::assertSame(200, $response->status);
        self::assertStringContainsString('started or woke at 2026-12-05T11:00:00Z; last tick 2026-12-05T11:59:55Z.', $response->body());

        self::assertSame(403, $app->handle(new Request('GET', '/', remoteAddr: '192.168.1.20'))->status, 'not from the LAN');
    }
}
