<?php

declare(strict_types=1);

namespace Botfarm\Server\Api;

use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Store;

/**
 * The bundle downloads of §4.3: the URLs the lease reply gives. The file is found through the
 * database (what was recorded when it was packed), never from the URL alone, and the `ETag` is its
 * sha256 so an agent that has it already gets a 304.
 */
final class BundleApi
{
    private const string TYPE = 'application/gzip';

    public static function register(Router $router, Store $store, BundleStore $bundles): void
    {
        $projects = new Projects($store);
        $codes = new Codes($store);

        $router->get('/api/agent/bundle/{project}/{code}/src.tar.gz', Access::Agent, static function (Request $r, array $params) use ($projects, $codes, $bundles): Response {
            $project = $projects->byName($params['project']);
            $code = $project === null ? null : $codes->find($project->id, $params['code']);
            if ($project === null || $code === null || $code->srcSha256 === null) {
                throw HttpError::notFound("No src bundle for {$params['project']}/{$params['code']}");
            }

            return self::send($r, $bundles->srcPath($project->name, $code->code), $code->srcSha256);
        });
        $router->get('/api/agent/bundle/vendor/{key}.tar.gz', Access::Agent, static function (Request $r, array $params) use ($codes, $bundles): Response {
            $vendor = preg_match('/^[0-9a-f]{40}$/D', $params['key']) === 1 ? $codes->vendor($params['key']) : null;
            if ($vendor === null) {
                throw HttpError::notFound("No vendor bundle {$params['key']}");
            }

            return self::send($r, $bundles->vendorPath($vendor->key), $vendor->sha256);
        });
    }

    /** A tarball with its sha256 as the `ETag`; the release download uses it too. */
    public static function send(Request $request, string $path, string $sha256): Response
    {
        if (!is_file($path)) {
            throw HttpError::notFound('The file was pruned or is missing on the server');
        }
        $etag = "\"{$sha256}\"";
        if ($request->header('If-None-Match') === $etag) {
            return Response::text('', 304, self::TYPE)->withHeader('ETag', $etag);
        }

        return Response::file($path, self::TYPE)->withHeader('ETag', $etag);
    }
}
