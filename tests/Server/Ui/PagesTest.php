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

    /** @return iterable<string, array{string, string, string}> path, its script, a module only imports lead to */
    public static function pages(): iterable
    {
        yield 'overview' => ['/', '/assets/app.js', '/assets/sparkline.js'];
        yield 'run' => ['/runs/nemesis/20261205-120110', '/assets/run.js', '/assets/html.js'];
        yield 'client' => ['/clients/2', '/assets/client.js', '/assets/charts.js'];
    }

    /** A typo in a file's name is a page that stays on "Loading…". */
    #[DataProvider('pages')]
    public function testEveryAssetThePageLoadsIsThere(string $path, string $script, string $imported): void
    {
        preg_match_all('#(?:src|href)="(/assets/[^"]+)"#', $this->get($path)->body(), $m);
        self::assertSame(['/assets/icon.svg', '/assets/app.css', $script], $m[1]);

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
        self::assertArrayHasKey($imported, $seen, 'the imports were followed');
    }

    /** The scripts find the page's elements by id: each one they ask for must be in the shell. */
    #[DataProvider('pages')]
    public function testTheShellHasEveryElementTheScriptFills(string $path, string $script, string $imported): void
    {
        $page = $this->get($path)->body();
        preg_match_all("/\\$\\('([a-z-]+)'\\)/", $this->get($script)->body() . $this->get('/assets/page.js')->body(), $m);
        // Drawn by the views: the new-run dialog's fields, the command to copy
        $ids = array_diff(array_unique($m[1]), ['env', 'command']);
        self::assertContains('problem', $ids);
        self::assertSame(200, $this->get($imported)->status);
        self::assertGreaterThan(5, count($ids));
        foreach ($ids as $id) {
            self::assertStringContainsString("id=\"{$id}\"", $page);
        }
    }

    public function testTheRunPageNamesItsRun(): void
    {
        $page = $this->get('/runs/nemesis/%22%3E%3Cb%3E')->body();

        self::assertStringContainsString('<main data-run="nemesis/&quot;&gt;&lt;b&gt;">', $page);
        self::assertStringNotContainsString('<b>', $page);
    }

    public function testTheClientPageNamesItsClient(): void
    {
        $page = $this->get('/clients/%22%3E%3Cb%3E')->body();

        self::assertStringContainsString('<main data-client="&quot;&gt;&lt;b&gt;">', $page);
        self::assertStringNotContainsString('<b>', $page);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function later(): iterable
    {
        yield 'cluster' => ['/clusters/7', 'Failure cluster 7', 'G3'];
        yield 'failure' => ['/failures/7', 'Failure 7', 'G3'];
        yield 'escaped' => ['/clusters/%3Cscript%3E', 'Failure cluster &lt;script&gt;', 'G3'];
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
