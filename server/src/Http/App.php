<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

use Botfarm\Common\Log;
use Botfarm\Common\SystemClock;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Migrator;
use Botfarm\Server\Store\Store;

/**
 * The server wired together: what `server/public/router.php` runs for each request.
 *
 * Its files live in the server home, `~/.botfarm/server` (D-BF-2), or `$BOTFARM_SERVER_HOME`
 * when set (tests, a second server for trying things out): `state.db` and `logs/server.log`.
 */
final class App
{
    public const string ASSETS = __DIR__ . '/../../assets';

    public function __construct(
        private readonly Kernel $kernel,
        private readonly StaticFiles $assets,
    ) {
    }

    /**
     * The app on a given store. Later commits register their endpoints here.
     *
     * @param ?\Closure(): string $requestId a fixed id in tests
     */
    public static function create(Store $store, Log $log, string $assetsDir = self::ASSETS, ?\Closure $requestId = null): self
    {
        $router = new Router();

        return new self(new Kernel($router, new Auth(new Clients($store)), $log, $requestId), new StaticFiles($assetsDir));
    }

    /**
     * Opens the server home's database, applying new migrations first (cheap when there are none).
     *
     * @param array<string, mixed> $env `getenv()`
     */
    public static function fromEnvironment(array $env): self
    {
        $home = self::home($env);
        $clock = new SystemClock();
        $store = Store::open("{$home}/state.db");
        (new Migrator($store, $clock))->migrate();

        return self::create($store, new Log("{$home}/logs/server.log", $clock));
    }

    /** @param array<string, mixed> $env */
    public static function home(array $env): string
    {
        $home = $env['BOTFARM_SERVER_HOME'] ?? null;
        if (is_string($home) && $home !== '') {
            return rtrim($home, '/');
        }
        $user = $env['HOME'] ?? null;
        if (!is_string($user) || $user === '') {
            throw new \RuntimeException('Neither BOTFARM_SERVER_HOME nor HOME is set: cannot find the server home');
        }

        return rtrim($user, '/') . '/.botfarm/server';
    }

    public function handle(Request $request): Response
    {
        return $this->assets->response($request) ?? $this->kernel->handle($request);
    }
}
