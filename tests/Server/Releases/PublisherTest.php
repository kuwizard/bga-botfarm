<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Releases;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Cli\Farm;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Releases;
use Botfarm\Tests\Common\Protocol\Fixtures;

/** `farm agent publish` and the release download (§7.7), with the real git, Composer and tar. */
final class PublisherTest extends FarmCheckoutTestCase
{
    private function target(): ?string
    {
        return (new Meta($this->store))->get(Heartbeats::TARGET_KEY);
    }

    public function testAReleaseIsTheAgentWithItsVersionAndNoDevPackages(): void
    {
        [$release, $built] = $this->publisher()->publish('first', true);

        self::assertTrue($built);
        self::assertMatchesRegularExpression('/^[0-9a-f]{10}$/D', $release->version);
        self::assertSame(['first', $release->version], [$release->note, $this->target()]);
        $file = $this->files->path($release->version);
        self::assertSame([hash_file('sha256', $file), filesize($file)], [$release->sha256, $release->bytes]);

        $names = $this->listTar($file);
        self::assertContains('bin/botfarm-agent', $names);
        self::assertContains('agent/bin/launcher', $names);
        self::assertSame([], array_filter($names, static fn(string $n): bool => str_contains($n, 'phpunit') || str_contains($n, 'doc/') || str_contains($n, '/._')));

        mkdir("{$this->dir}/out");
        Command::run(['tar', '-xzf', $file, '-C', "{$this->dir}/out"]);
        self::assertStringContainsString('Usage: botfarm-agent', Command::run(["{$this->dir}/out/bin/botfarm-agent", 'help']));
        self::assertStringContainsString("CURRENT = '{$release->version}'", (string) file_get_contents("{$this->dir}/out/common/src/Version.php"));
        self::assertSame([], $this->glob("{$this->dir}/release/.work-*"), 'the work directory is gone');
    }

    public function testTheSameCodeIsPublishedOnceAndChangedCodeIsAnotherVersion(): void
    {
        [$first] = $this->publisher()->publish(null, false);
        self::assertNull($this->target(), '--no-target');
        $this->clock->advance(60);

        [$again, $built] = $this->publisher()->publish('later', true);
        self::assertFalse($built);
        self::assertEquals($first, $again);
        self::assertSame($first->version, $this->target());

        $this->write($this->checkout, ['agent/src/Extra.php' => "<?php\n"]); // untracked is shipped, so it counts
        [$dirty] = $this->publisher()->publish(null, true);
        self::assertStringStartsWith("{$first->version}+", $dirty->version);
        self::assertContains('agent/src/Extra.php', $this->listTar($this->files->path($dirty->version)));
        self::assertSame($dirty->version, $this->target());
    }

    public function testAChangeOutsideTheReleaseIsNoNewVersion(): void
    {
        [$first] = $this->publisher()->publish(null, true);
        $this->write($this->checkout, ['stray.log' => 'noise', 'doc/new.md' => 'x', 'server/new.php' => "<?php\n"]);

        [$again, $built] = $this->publisher()->publish(null, true);

        self::assertFalse($built);
        self::assertSame($first->version, $again->version);
    }

    public function testAReleaseWhoseFileWasLostIsBuiltAgain(): void
    {
        [$first] = $this->publisher()->publish(null, true);
        unlink($this->files->path($first->version));

        [$again, $built] = $this->publisher()->publish(null, true);

        self::assertTrue($built);
        self::assertSame(hash_file('sha256', $this->files->path($first->version)), $again->sha256);
    }

    public function testNothingIsRegisteredWhenItCannotBePacked(): void
    {
        $this->write($this->checkout, ['common/src/Version.php' => "<?php\n"]);
        try {
            $this->publisher()->publish(null, true);
            self::fail('No exception');
        } catch (BundleException $e) {
            self::assertStringContainsString('Version::CURRENT', $e->getMessage());
        }
        self::assertNull($this->target());
        self::assertSame([], [...$this->glob("{$this->dir}/release/*"), ...$this->glob("{$this->dir}/release/.work-*")]);

        file_put_contents("{$this->dir}/file", '');
        $this->files = new \Botfarm\Server\Releases\ReleaseStore("{$this->dir}/file/release");
        $this->expectException(BundleException::class);
        $this->expectExceptionMessage('Cannot create');
        $this->publisher()->publish(null, true);
    }

    public function testTheVersionIsCheckedBeforeItIsAPath(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->files->path('../state');
    }

    public function testTheDownload(): void
    {
        $this->write($this->checkout, ['agent/new.txt' => 'x']); // a version with a + in it
        [$release] = $this->publisher()->publish(null, true);
        $app = App::create($this->store, new Log(null, $this->clock), $this->clock, App::ASSETS, static fn(): string => 'req', null, $this->files);
        $info = array_diff_key(Fixtures::enroll(), array_flip(['enroll_token', 'name', 'location', 'agent_version']));
        (new Clients($this->store))->add('attic', null, Auth::hashToken('secret'), $info, Enrollment::DEFAULT_SETTINGS, $this->clock->now());
        $get = static fn(string $version, string $token = 'secret'): Response => $app->handle(
            new Request('GET', '/api/agent/release/' . rawurlencode($version) . '.tar.gz', [], ['Authorization' => "Bearer {$token}"], ''),
        );

        $reply = $get($release->version);
        self::assertSame([200, "\"{$release->sha256}\""], [$reply->status, $reply->header('ETag')]);
        self::assertSame($release->sha256, hash('sha256', $reply->body()));
        self::assertSame(401, $get($release->version, 'wrong')->status);
        self::assertSame(404, $get('0123456789')->status);
        self::assertSame(404, $get('../../state')->status);

        unlink($this->files->path($release->version));
        self::assertSame(404, $get($release->version)->status, 'the file went missing');
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function farm(array $args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertIsResource($out);
        self::assertIsResource($err);
        $code = (new Farm($this->store, $this->clock, ['HOME' => $this->dir], $out, $err, publisher: $this->publisher()))->run($args);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testTheCommand(): void
    {
        [$code, $out] = $this->farm(['agent', 'publish', '--note', 'try', '--no-target', '--json']);
        $json = Json::decodeObject($out);
        self::assertSame([0, true, false], [$code, $json['built'], $json['target']]);
        self::assertIsString($json['version']);
        self::assertSame("v1 ({$json['version']})", $json['label']);
        self::assertSame('try', (new Releases($this->store))->get($json['version'])?->note);

        [$code, $out] = $this->farm(['agent', 'publish']);
        self::assertSame(0, $code);
        self::assertStringContainsString("Already published: agent v1 ({$json['version']}), ", $out);
        self::assertStringContainsString('It is the target', $out);

        $this->write($this->checkout, ['agent/new.txt' => 'x']);
        [, $out] = $this->farm(['agent', 'publish', '--no-target']);
        self::assertStringContainsString("Published agent v2 ({$json['version']}+", $out);
        self::assertStringContainsString('The target is unchanged', $out);

        self::assertSame(2, $this->farm(['agent'])[0]);
        self::assertStringContainsString('Unknown agent command: list', $this->farm(['agent', 'list'])[2]);
    }

    public function testAFailedPublishExits1(): void
    {
        $this->write($this->checkout, ['common/src/Version.php' => "<?php\n"]);
        [$code, , $err] = $this->farm(['agent', 'publish']);
        self::assertSame(1, $code);
        self::assertStringContainsString('farm: Cannot find Version::CURRENT', $err);
    }
}
