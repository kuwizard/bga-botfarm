<?php

declare(strict_types=1);

namespace Botfarm\Server\Api;

use Botfarm\Common\Clock;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use Botfarm\Server\Releases\ReleaseStore;
use Botfarm\Server\Releases\TargetVersion;
use Botfarm\Server\Store\Record\Release;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;

/**
 * What a new client downloads before it has a token of its own (§4.3, §9.2): the installer, and the
 * release it installs. The enroll token in the query lets it in.
 *
 * `/install.sh` is piped into bash by `curl -f`, which shows nothing of an error reply but its number.
 * So a refusal is a 200 too: a script that says what is wrong and exits 1.
 */
final class InstallApi
{
    public const string SCRIPT = __DIR__ . '/../../../agent/install/install.sh';

    public static function register(Router $router, Store $store, Clock $clock, ReleaseStore $files): void
    {
        $enrollment = new Enrollment($store, $clock);
        $target = new TargetVersion($store, $clock);
        $releases = new Releases($store);

        $router->get('/install.sh', Access::Public, static function (Request $r) use ($enrollment, $target, $files): Response {
            try {
                $token = $r->queryString('token') ?? '';
                $enrollment->checkInstaller($token);
                $release = $target->get();
                if ($release === null || !is_file($files->path($release->version))) {
                    throw HttpError::refused('No agent is published yet: run `farm agent publish` on the Mac, then this command again');
                }
                $script = self::script(self::server($r), $token, $release);
            } catch (HttpError $e) {
                $script = "#!/bin/bash\nprintf 'install.sh: %s\\n' " . escapeshellarg($e->getMessage()) . " >&2\nexit 1\n";
            }

            // The token is in it
            return Response::text($script, 200, 'text/x-shellscript; charset=utf-8')->withHeader('Cache-Control', 'no-store');
        });
        $router->get('/install/release/{version}.tar.gz', Access::Public, static function (Request $r, array $params) use ($enrollment, $releases, $files): Response {
            $enrollment->checkInstaller($r->queryString('token') ?? '');
            $release = $releases->get($params['version']) ?? throw HttpError::notFound("No agent release {$params['version']}");

            return BundleApi::send($r, $files->path($release->version), $release->sha256);
        });
    }

    /** The server as this client reached it. The header ends up in a shell script, so it is checked. */
    private static function server(Request $request): string
    {
        $host = $request->header('Host') ?? '';
        if (preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/D', $host) !== 1) {
            throw HttpError::badRequest('The request has no usable Host header');
        }

        return "http://{$host}";
    }

    /** The token was found by its hash, and a version and its sha256 are the server's own: all are safe between quotes. */
    private static function script(string $server, string $token, Release $release): string
    {
        return strtr((string) file_get_contents(self::SCRIPT), [
            '@SERVER@' => $server, '@TOKEN@' => $token, '@VERSION@' => $release->version, '@SHA256@' => $release->sha256,
        ]);
    }
}
