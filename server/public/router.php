<?php

/**
 * The `php -S` entry (D-BF-3, B5): `php -S 127.0.0.1:8787 server/public/router.php`.
 *
 * Everything is in Botfarm\Server\Http\App, which the tests drive in-process; this file only
 * connects it to PHP's globals and output. It returns nothing, so `php -S` never serves a file
 * from its document root on its own: `/assets/` is served by App, with the path checked.
 */

declare(strict_types=1);

use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Request;

require __DIR__ . '/../../vendor/autoload.php';

App::fromEnvironment(getenv())
    ->handle(Request::fromGlobals($_SERVER, (string) file_get_contents('php://input')))
    ->send();
