<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Http;

use Botfarm\Server\Http\Response;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    public function testJson(): void
    {
        $response = Response::json(['path' => 'a/b', 'name' => 'Ünïcode', 'n' => 1.0], 201);
        self::assertSame(201, $response->status);
        self::assertSame(['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store'], $response->headers());
        self::assertSame('{"path":"a/b","name":"Ünïcode","n":1}', $response->body());
        self::assertSame('{}', Response::json(new \stdClass())->body());
    }

    public function testError(): void
    {
        $response = Response::error(401, 'unauthorized', 'No token');
        self::assertSame(401, $response->status);
        self::assertSame('{"error":"unauthorized","message":"No token"}', $response->body());
    }

    public function testHtmlAndText(): void
    {
        $html = Response::html('<p>hi</p>', 404);
        self::assertSame([404, 'text/html; charset=utf-8', '<p>hi</p>'], [$html->status, $html->header('content-type'), $html->body()]);

        $text = Response::text('#!/bin/sh', 200, 'text/x-shellscript');
        self::assertSame(['text/x-shellscript', '#!/bin/sh'], [$text->header('Content-Type'), $text->body()]);
        self::assertSame('text/plain; charset=utf-8', Response::text('x')->header('Content-Type'));
    }

    public function testFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'botfarm-response-');
        self::assertIsString($file);
        try {
            file_put_contents($file, 'tarball bytes');
            $response = Response::file($file, 'application/gzip');
            self::assertSame(['Content-Type' => 'application/gzip', 'Content-Length' => '13'], $response->headers());
            // Read when sent, not when built
            file_put_contents($file, 'changed bytes');
            self::assertSame('changed bytes', $response->body());
        } finally {
            unlink($file);
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Not a readable file: /nonexistent/file');
        Response::file('/nonexistent/file', 'text/plain');
    }

    public function testStream(): void
    {
        $response = Response::stream(static function (): void {
            echo 'one,';
            echo 'two';
        }, 'text/csv', 206);
        self::assertSame([206, 'text/csv', 'one,two'], [$response->status, $response->header('Content-Type'), $response->body()]);
    }

    public function testBodyCleansUpOutputWhenTheStreamThrows(): void
    {
        $level = ob_get_level();
        $response = Response::stream(static function (): never {
            echo 'partial';
            throw new \RuntimeException('disk gone');
        }, 'text/plain');
        try {
            $response->body();
            self::fail('No exception');
        } catch (\RuntimeException $e) {
            self::assertSame('disk gone', $e->getMessage());
        }
        self::assertSame($level, ob_get_level());
    }

    public function testHeaders(): void
    {
        $response = Response::json([])->withHeader('content-type', 'text/plain')->withHeaders(['X-A' => '1', 'X-B' => '2']);
        self::assertSame(['Cache-Control' => 'no-store', 'content-type' => 'text/plain', 'X-A' => '1', 'X-B' => '2'], $response->headers());
        self::assertSame('2', $response->header('x-b'));
        self::assertNull($response->header('X-C'));
    }

    public function testSend(): void
    {
        // In the CLI, header() and http_response_code() are no-ops; the body is what can be seen
        ob_start();
        Response::json(['ok' => true])->send();
        self::assertSame('{"ok":true}', ob_get_clean());
    }
}
