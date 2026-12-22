<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Ui;

use Botfarm\Common\Log;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Tests\Server\Store\StoreTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class PagesTest extends StoreTestCase
{
    private function get(string $path, string $from = '127.0.0.1'): Response
    {
        return App::create($this->store, new Log(null, $this->clock), $this->clock)->handle(new Request('GET', $path, remoteAddr: $from));
    }

    public function testTheOverviewAnswersOnLocalhostAndTheTailnetOnly(): void
    {
        foreach (['127.0.0.1', '100.64.0.7'] as $from) {
            $response = $this->get('/', $from);
            self::assertSame([200, 'text/html; charset=utf-8'], [$response->status, $response->header('Content-Type')]);
            self::assertStringStartsWith('<!doctype html>', $response->body());
            self::assertStringContainsString('<title>Botfarm</title>', $response->body());
        }
        self::assertSame(403, $this->get('/', '192.168.1.20')->status, 'not from the LAN');
    }

    /** A typo in a file's name is a page that stays on "Loading…". */
    public function testEveryAssetThePageLoadsIsThere(): void
    {
        preg_match_all('#(?:src|href)="(/assets/[^"]+)"#', $this->get('/')->body(), $m);
        self::assertSame(['/assets/icon.svg', '/assets/app.css', '/assets/app.js'], $m[1]);

        $toCheck = $m[1];
        $seen = [];
        while (($path = array_pop($toCheck)) !== null) {
            if (isset($seen[$path])) {
                continue;
            }
            $seen[$path] = true;
            $response = $this->get($path);
            self::assertSame(200, $response->status, $path);
            preg_match_all("#from '\./([^']+)'#", $response->body(), $imports);
            foreach ($imports[1] as $file) {
                $toCheck[] = "/assets/{$file}";
            }
        }
        self::assertArrayHasKey('/assets/sparkline.js', $seen, 'the imports were followed');
    }

    /** `app.js` finds the page's elements by id: each one it asks for must be in the shell. */
    public function testTheShellHasEveryElementTheScriptFills(): void
    {
        $page = $this->get('/')->body();
        preg_match_all("/\\$\\('([a-z-]+)'\\)/", $this->get('/assets/app.js')->body(), $m);
        $ids = array_diff(array_unique($m[1]), ['env']); // inside the new-run dialog, which views.js draws
        self::assertContains('clients', $ids);
        foreach ($ids as $id) {
            self::assertStringContainsString("id=\"{$id}\"", $page);
        }
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function later(): iterable
    {
        yield 'run' => ['/runs/nemesis/20261205-120110', 'Run nemesis/20261205-120110', 'F3'];
        yield 'client' => ['/clients/2', 'Client 2', 'F4'];
        yield 'cluster' => ['/clusters/7', 'Failure cluster 7', 'G3'];
        yield 'escaped' => ['/clients/%3Cscript%3E', 'Client &lt;script&gt;', 'F4'];
    }

    #[DataProvider('later')]
    public function testThePagesTheOverviewLinksToArePlaceholders(string $path, string $title, string $commit): void
    {
        $response = $this->get($path);

        self::assertSame(200, $response->status);
        self::assertStringContainsString("<h1>{$title}</h1>", $response->body());
        self::assertStringContainsString("commit {$commit} of the plan", $response->body());
        self::assertStringNotContainsString('<script', $response->body());
    }
}
