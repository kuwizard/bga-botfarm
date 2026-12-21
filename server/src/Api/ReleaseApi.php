<?php

declare(strict_types=1);

namespace Botfarm\Server\Api;

use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use Botfarm\Server\Releases\ReleaseStore;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;

/** `GET /api/agent/release/{version}.tar.gz` (§4.3, §7.7): only versions that were published. */
final class ReleaseApi
{
    public static function register(Router $router, Store $store, ReleaseStore $files): void
    {
        $releases = new Releases($store);
        $router->get('/api/agent/release/{version}.tar.gz', Access::Agent, static function (Request $r, array $params) use ($releases, $files): Response {
            $release = $releases->get($params['version']) ?? throw HttpError::notFound("No agent release {$params['version']}");

            return BundleApi::send($r, $files->path($release->version), $release->sha256);
        });
    }
}
