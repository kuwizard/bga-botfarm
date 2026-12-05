<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Http;

use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\StaticFiles;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StaticFilesTest extends TestCase
{
    private string $dir;
    private StaticFiles $files;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-static-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/assets/img", 0777, true);
        file_put_contents("{$this->dir}/assets/app.css", 'body{}');
        file_put_contents("{$this->dir}/assets/APP.JS", 'go()');
        file_put_contents("{$this->dir}/assets/img/my logo.svg", '<svg/>');
        file_put_contents("{$this->dir}/assets/data.bin", "\0\1");
        file_put_contents("{$this->dir}/secret.txt", 'outside');
        symlink("{$this->dir}/secret.txt", "{$this->dir}/assets/link.txt");
        $this->files = new StaticFiles("{$this->dir}/assets");
    }

    protected function tearDown(): void
    {
        foreach (['assets/link.txt', 'assets/app.css', 'assets/APP.JS', 'assets/img/my logo.svg', 'assets/data.bin', 'secret.txt'] as $file) {
            @unlink("{$this->dir}/{$file}");
        }
        @rmdir("{$this->dir}/assets/img");
        @rmdir("{$this->dir}/assets");
        @rmdir($this->dir);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function served(): iterable
    {
        yield 'css' => ['/assets/app.css', 'text/css; charset=utf-8', 'body{}'];
        yield 'extension in upper case' => ['/assets/APP.JS', 'text/javascript; charset=utf-8', 'go()'];
        yield 'encoded name in a subdirectory' => ['/assets/img/my%20logo.svg', 'image/svg+xml', '<svg/>'];
        yield 'unknown type' => ['/assets/data.bin', 'application/octet-stream', "\0\1"];
        yield 'dot segments that stay inside' => ['/assets/img/../app.css', 'text/css; charset=utf-8', 'body{}'];
    }

    #[DataProvider('served')]
    public function testServed(string $path, string $type, string $body): void
    {
        $response = $this->files->response(new Request('GET', $path));
        self::assertNotNull($response);
        self::assertSame([200, $type, 'no-cache', $body], [$response->status, $response->header('Content-Type'), $response->header('Cache-Control'), $response->body()]);
    }

    /** @return iterable<string, array{string}> */
    public static function missing(): iterable
    {
        yield 'no such file' => ['/assets/nope.css'];
        yield 'a directory' => ['/assets/img'];
        yield 'the root itself' => ['/assets/'];
        yield 'climbing out' => ['/assets/../secret.txt'];
        yield 'climbing out, encoded' => ['/assets/%2e%2e/secret.txt'];
        yield 'a symlink out' => ['/assets/link.txt'];
    }

    #[DataProvider('missing')]
    public function testMissing(string $path): void
    {
        $response = $this->files->response(new Request('GET', $path));
        self::assertNotNull($response);
        self::assertSame([404, '{"error":"not_found","message":"No asset ' . $path . '"}'], [$response->status, $response->body()]);
    }

    public function testOnlyGet(): void
    {
        $response = $this->files->response(new Request('POST', '/assets/app.css'));
        self::assertNotNull($response);
        self::assertSame([405, 'GET'], [$response->status, $response->header('Allow')]);
    }

    public function testOtherPathsAreTheKernels(): void
    {
        self::assertNull($this->files->response(new Request('GET', '/api/ui/state')));
        self::assertNull($this->files->response(new Request('GET', '/assets')));
    }

    public function testMissingRoot(): void
    {
        $response = (new StaticFiles('/nonexistent/assets'))->response(new Request('GET', '/assets/app.css'));
        self::assertSame(404, $response?->status);
    }
}
