<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\SystemClock;
use Botfarm\Server\Api\AgentApi;
use Botfarm\Server\Api\BundleApi;
use Botfarm\Server\Api\InstallApi;
use Botfarm\Server\Api\ReleaseApi;
use Botfarm\Server\Api\TriageApi;
use Botfarm\Server\Api\UiApi;
use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Failures\GitHistory;
use Botfarm\Server\Failures\History;
use Botfarm\Server\Failures\Replays;
use Botfarm\Server\Releases\ReleaseStore;
use Botfarm\Server\Runs\GameLister;
use Botfarm\Server\Runs\ProcessGameLister;
use Botfarm\Server\Runs\RunService;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Migrator;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Ui\Pages;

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
     * @param ?BundleStore $bundles where the tarballs are; without it the download endpoints and the UI API aren't there
     * @param ?ReleaseStore $releases the same for the agent releases
     */
    public static function create(Store $store, Log $log, Clock $clock, string $assetsDir = self::ASSETS, ?\Closure $requestId = null, ?BundleStore $bundles = null, ?ReleaseStore $releases = null, GameLister $lister = new ProcessGameLister(), History $history = new GitHistory()): self
    {
        $router = new Router();
        AgentApi::register($router, $store, $clock);
        if ($bundles !== null) {
            BundleApi::register($router, $store, $bundles);
            $runs = RunService::on($store, $clock, $bundles, $lister);
            UiApi::register($router, $store, $clock, $log, $runs);
            TriageApi::registerReplay($router, $store, new Replays($store, $runs));
        }
        if ($releases !== null) {
            ReleaseApi::register($router, $store, $releases);
            InstallApi::register($router, $store, $clock, $releases);
        }
        TriageApi::register($router, $store, $clock, $history);
        Pages::register($router);

        return new self(new Kernel($router, new Auth(new Clients($store)), $log, $requestId), new StaticFiles($assetsDir));
    }

    /**
     * Opens the server home's database, applying new migrations first (cheap when there are none).
     *
     * @param array<string, mixed> $env `getenv()`
     */
    public static function fromEnvironment(array $env): self
    {
        $clock = new SystemClock();
        $store = self::openStore($env, $clock);
        $home = self::home($env);

        return self::create($store, new Log("{$home}/logs/server.log", $clock), $clock, bundles: new BundleStore(self::bundlesDir($env)), releases: new ReleaseStore(self::releasesDir($env)));
    }

    /**
     * The server home's database, with new migrations applied: for the server and the `farm` CLI,
     * which works on the same file directly, so it works while the server is stopped.
     *
     * @param array<string, mixed> $env `getenv()`
     */
    public static function openStore(array $env, Clock $clock): Store
    {
        $store = Store::open(self::home($env) . '/state.db');
        (new Migrator($store, $clock))->migrate();

        return $store;
    }

    /** @param array<string, mixed> $env */
    public static function bundlesDir(array $env): string
    {
        return self::home($env) . '/bundles';
    }

    /** @param array<string, mixed> $env */
    public static function releasesDir(array $env): string
    {
        return self::home($env) . '/release';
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
