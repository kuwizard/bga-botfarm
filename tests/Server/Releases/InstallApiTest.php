<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Releases;

use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\EnrollRequest;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Releases\ReleaseStore;
use Botfarm\Server\Releases\TargetVersion;
use Botfarm\Server\Store\Migrator;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Bundles\TempDirTestCase;

/** `GET /install.sh` and the release it downloads (§4.3, §9.2). InstallScriptTest runs the script. */
final class InstallApiTest extends TempDirTestCase
{
    private const string VERSION = '0123456789+89abcdef';

    private Store $store;
    private FrozenClock $clock;
    private ReleaseStore $files;
    private App $app;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clock = new FrozenClock('2026-12-23T12:00:00Z');
        $this->store = Store::memory();
        (new Migrator($this->store, $this->clock))->migrate();
        $this->files = new ReleaseStore($this->dir);
        $this->app = App::create($this->store, new Log(null, $this->clock), $this->clock, releases: $this->files);
        $this->token = (new Enrollment($this->store, $this->clock))->createToken(3600)['token'];
    }

    private function publish(): string
    {
        file_put_contents($this->files->path(self::VERSION), 'the release');
        $releases = new Releases($this->store);
        $releases->add(self::VERSION, hash('sha256', 'the release'), 11, $this->clock->now());
        (new TargetVersion($this->store, $this->clock))->set($releases->get(self::VERSION));

        return hash('sha256', 'the release');
    }

    /** @param array<string, string> $query */
    private function script(array $query, string $host = 'mac.tail1234.ts.net:8787'): Response
    {
        return $this->app->handle(new Request('GET', '/install.sh', $query, ['Host' => $host]));
    }

    private function refusal(Response $reply): string
    {
        self::assertSame(200, $reply->status, 'curl -f would hide the reason');
        file_put_contents("{$this->dir}/refusal.sh", $reply->body());
        $output = Command::run(['sh', '-c', 'bash "$0" 2>&1; echo "exit $?"', "{$this->dir}/refusal.sh"]);
        self::assertStringEndsWith("\nexit 1", rtrim($output));

        return $output;
    }

    private function download(string $version, string $token): Response
    {
        return $this->app->handle(new Request('GET', '/install/release/' . rawurlencode($version) . '.tar.gz', ['token' => $token]));
    }

    public function testTheScriptIsFilledIn(): void
    {
        $sha256 = $this->publish();
        $reply = $this->script(['token' => $this->token]);

        self::assertSame([200, 'text/x-shellscript; charset=utf-8', 'no-store'], [$reply->status, $reply->header('Content-Type'), $reply->header('Cache-Control')]);
        $script = $reply->body();
        self::assertStringStartsWith("#!/bin/bash\n", $script);
        self::assertStringContainsString("\nSERVER='http://mac.tail1234.ts.net:8787'\nTOKEN='{$this->token}'\nVERSION='" . self::VERSION . "'\nSHA256='{$sha256}'\n", $script);
        self::assertDoesNotMatchRegularExpression('/@[A-Z0-9]+@/', $script);
    }

    public function testARefusalIsAScriptThatSaysWhy(): void
    {
        self::assertStringContainsString('install.sh: No agent is published yet: run `farm agent publish`', $this->refusal($this->script(['token' => $this->token])));
        $this->publish();
        self::assertStringContainsString('install.sh: Unknown enroll token', $this->refusal($this->script([])));
        self::assertStringContainsString('install.sh: Unknown enroll token', $this->refusal($this->script(['token' => "'; touch /tmp/x; '"])));
        // The header would end up in the script
        self::assertStringContainsString('no usable Host header', $this->refusal($this->script(['token' => $this->token], "mac'; touch x; '")));

        unlink($this->files->path(self::VERSION));
        self::assertStringContainsString('No agent is published yet', $this->refusal($this->script(['token' => $this->token])));
        $this->clock->advance(3600);
        self::assertStringContainsString('expired at 2026-12-23T13:00:00Z', $this->refusal($this->script(['token' => $this->token])));
    }

    public function testTheReleaseComesWithTheEnrollToken(): void
    {
        $sha256 = $this->publish();
        $reply = $this->download(self::VERSION, $this->token);

        self::assertSame([200, "\"{$sha256}\"", 'the release'], [$reply->status, $reply->header('ETag'), $reply->body()]);
        self::assertSame(401, $this->download(self::VERSION, 'wrong')->status);
        self::assertSame(401, $this->app->handle(new Request('GET', '/install/release/' . rawurlencode(self::VERSION) . '.tar.gz'))->status);
        self::assertSame(404, $this->download('0123456789', $this->token)->status);
        self::assertSame(404, $this->download('../../state', $this->token)->status);
    }

    public function testAUsedTokenStillInstallsUntilItExpires(): void
    {
        $this->publish();
        (new Enrollment($this->store, $this->clock))->enroll(EnrollRequest::fromArray(['enroll_token' => $this->token] + Fixtures::enroll()));

        self::assertStringContainsString("TOKEN='{$this->token}'", $this->script(['token' => $this->token])->body());
        self::assertSame(200, $this->download(self::VERSION, $this->token)->status);
        $this->clock->advance(3600);
        self::assertSame(401, $this->download(self::VERSION, $this->token)->status);
    }
}
