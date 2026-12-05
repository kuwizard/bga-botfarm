<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

/**
 * The dashboard's CSS, JS and images, from `server/assets/` under `/assets/` (D-BF-9).
 *
 * `php -S` could serve them itself when the router script returns false, but only from its
 * document root (the directory it was started in), so the server serves them here, with the path
 * checked to stay inside the directory.
 */
final class StaticFiles
{
    public const string PREFIX = '/assets/';

    private const array TYPES = [
        'css' => 'text/css; charset=utf-8',
        'js' => 'text/javascript; charset=utf-8',
        'json' => 'application/json; charset=utf-8',
        'html' => 'text/html; charset=utf-8',
        'txt' => 'text/plain; charset=utf-8',
        'svg' => 'image/svg+xml',
        'png' => 'image/png',
        'ico' => 'image/x-icon',
        'woff2' => 'font/woff2',
    ];

    public function __construct(private readonly string $root)
    {
    }

    /** null when the path isn't under `/assets/`: the Kernel's turn. */
    public function response(Request $request): ?Response
    {
        if (!str_starts_with($request->path, self::PREFIX)) {
            return null;
        }
        if ($request->method !== 'GET') {
            return Response::error(405, 'method_not_allowed', "{$request->method} is not allowed on {$request->path}")
                ->withHeader('Allow', 'GET');
        }
        $root = realpath($this->root);
        $file = realpath($this->root . '/' . rawurldecode(substr($request->path, strlen(self::PREFIX))));
        // realpath resolves `..` and symlinks, so a file outside the root shows up as one
        if ($root === false || $file === false || !str_starts_with($file, $root . DIRECTORY_SEPARATOR) || !is_file($file)) {
            return Response::error(404, 'not_found', "No asset {$request->path}");
        }
        $type = self::TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? 'application/octet-stream';

        // Assets change when the server is updated; revalidating is cheap on localhost
        return Response::file($file, $type)->withHeader('Cache-Control', 'no-cache');
    }
}
