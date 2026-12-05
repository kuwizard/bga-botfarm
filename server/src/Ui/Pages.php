<?php

declare(strict_types=1);

namespace Botfarm\Server\Ui;

use Botfarm\Common\Clock;
use Botfarm\Common\Time;
use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Store;

/**
 * The dashboard's pages (§8). Until F2, `/` is a placeholder that shows the server answers, and
 * since when; `botfarm-server status` probes it.
 */
final class Pages
{
    public static function register(Router $router, Store $store, Clock $clock): void
    {
        $meta = new Meta($store);
        $router->get('/', Access::Ui, static function () use ($meta, $clock): Response {
            $h = static fn(?string $s): string => htmlspecialchars($s ?? 'unknown', ENT_QUOTES, 'UTF-8');
            $started = $h($meta->get(Ticker::STARTED_KEY));
            $tick = $h($meta->get(Ticker::LAST_TICK_KEY) ?? 'never');
            $now = $h(Time::format($clock->now()));

            return Response::html(<<<HTML
                <!doctype html>
                <html lang="en">
                <head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Botfarm</title></head>
                <body>
                <h1>Botfarm</h1>
                <p>The server is running. The dashboard comes in F2.</p>
                <p>Server time {$now}; started or woke at {$started}; last tick {$tick}.</p>
                </body>
                </html>

                HTML);
        });
    }
}
