<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Http;

use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Store;
use PHPUnit\Framework\TestCase;

final class AppTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-app-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    public function testHome(): void
    {
        self::assertSame('/srv/farm', App::home(['BOTFARM_SERVER_HOME' => '/srv/farm/', 'HOME' => '/Users/p']));
        self::assertSame('/Users/p/.botfarm/server', App::home(['BOTFARM_SERVER_HOME' => '', 'HOME' => '/Users/p/']));
        self::assertSame('/Users/p/.botfarm/server', App::home(['HOME' => '/Users/p']));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Neither BOTFARM_SERVER_HOME nor HOME is set');
        App::home(['HOME' => '']);
    }

    public function testFromEnvironmentOpensAndMigratesTheHome(): void
    {
        $app = App::fromEnvironment(['BOTFARM_SERVER_HOME' => $this->dir]);
        self::assertFileExists("{$this->dir}/state.db");
        self::assertNotNull((new Meta(Store::open("{$this->dir}/state.db")))->get('migration.001_init'));

        // Errors are logged to the home's log
        $response = $app->handle(new Request('POST', '/api/agent/nothing'));
        self::assertSame([404, '{"error":"not_found","message":"No route for POST /api/agent/nothing"}'], [$response->status, $response->body()]);
        $log = (string) file_get_contents("{$this->dir}/logs/server.log");
        self::assertStringContainsString('"kind":"http_refused"', $log);
        self::assertStringContainsString('"request":"' . $response->header('X-Request-Id') . '"', $log);

        // A second start applies nothing new
        App::fromEnvironment(['BOTFARM_SERVER_HOME' => $this->dir]);
    }

    public function testAssetsBeforeTheKernel(): void
    {
        mkdir("{$this->dir}/assets", 0777, true);
        file_put_contents("{$this->dir}/assets/app.css", 'body{}');
        $app = App::create(Store::memory(), new Log(null, new FrozenClock()), new FrozenClock(), "{$this->dir}/assets", static fn(): string => 'r');

        $asset = $app->handle(new Request('GET', '/assets/app.css'));
        self::assertSame([200, 'body{}', null], [$asset->status, $asset->body(), $asset->header('X-Request-Id')]);

        $other = $app->handle(new Request('GET', '/nothing'));
        self::assertSame([404, 'r'], [$other->status, $other->header('X-Request-Id')]);
    }

    public function testTheDefaultAssetsDirectoryExists(): void
    {
        self::assertDirectoryExists(App::ASSETS);
    }
}
