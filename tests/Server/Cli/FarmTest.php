<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Cli;

use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Cli\Farm;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Store\EnrollTokens;
use Botfarm\Server\Store\Store;
use Botfarm\Tests\Server\Store\StoreTestCase;

final class FarmTest extends StoreTestCase
{
    /** @var resource */
    private $out;
    /** @var resource */
    private $err;

    protected function setUp(): void
    {
        parent::setUp();
        $this->out = self::memory();
        $this->err = self::memory();
    }

    /** @return resource */
    private static function memory()
    {
        $stream = fopen('php://memory', 'w+');

        return $stream !== false ? $stream : throw new \RuntimeException('php://memory');
    }

    /** @param resource $stream */
    private static function read($stream): string
    {
        rewind($stream);

        return (string) stream_get_contents($stream);
    }

    /**
     * @param list<string> $args
     * @param array<string, mixed> $env
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function farm(array $args, array $env = ['BOTFARM_SERVER_URL' => 'http://mac.tail1234.ts.net:8787']): array
    {
        $code = (new Farm($this->store, $this->clock, $env, $this->out, $this->err))->run($args);

        return [$code, self::read($this->out), self::read($this->err)];
    }

    private function storedToken(string $token): \DateTimeImmutable
    {
        $record = (new EnrollTokens($this->store))->get(Auth::hashToken($token)) ?? throw new \LogicException('token not stored');
        self::assertNull($record->usedBy);

        return $record->expiresAt;
    }

    public function testEnrollTokenPrintsTheTokenAndTheInstallLine(): void
    {
        [$code, $out, $err] = $this->farm(['enroll-token']);

        self::assertSame([0, ''], [$code, $err]);
        self::assertSame(1, preg_match('/^  ([0-9a-f]{32})$/m', $out, $m));
        $token = $m[1] ?? '';
        self::assertSame(<<<TXT
            Enroll token, valid once until 2026-12-06T12:00:00Z:
              {$token}

            Install and enroll a Linux or WSL client:
              curl -fsSL 'http://mac.tail1234.ts.net:8787/install.sh?token={$token}' | bash

            Or enroll an agent that is already installed:
              botfarm-agent enroll --server http://mac.tail1234.ts.net:8787 --token {$token} --name <name> [--location <where>]

            TXT, $out);
        self::assertSame('2026-12-06T12:00:00Z', Time::format($this->storedToken($token)));
    }

    public function testEnrollTokenAsJsonWithOptions(): void
    {
        [$code, $out] = $this->farm(['enroll-token', '--ttl=90m', '--server', 'http://100.101.102.103:8787/', '--json'], []);

        self::assertSame(0, $code);
        $json = Json::decodeObject($out);
        self::assertIsString($json['token']);
        self::assertSame([
            'token' => $json['token'],
            'expires_at' => '2026-12-05T13:30:00Z',
            'install' => "curl -fsSL 'http://100.101.102.103:8787/install.sh?token={$json['token']}' | bash",
            'enroll' => "botfarm-agent enroll --server http://100.101.102.103:8787 --token {$json['token']} --name <name> [--location <where>]",
        ], $json);
        self::assertSame('2026-12-05T13:30:00Z', Time::format($this->storedToken($json['token'])));
    }

    public function testTtlUnits(): void
    {
        foreach (['45s' => '2026-12-05T12:00:45Z', '2h' => '2026-12-05T14:00:00Z', '7d' => '2026-12-12T12:00:00Z'] as $ttl => $expires) {
            $this->out = self::memory();
            [, $out] = $this->farm(['enroll-token', '--ttl', $ttl, '--json']);
            self::assertSame($expires, Json::decodeObject($out)['expires_at'], $ttl);
        }
    }

    public function testWithoutAServerUrlItWarnsAndUsesLocalhost(): void
    {
        [$code, $out, $err] = $this->farm(['enroll-token'], ['BOTFARM_SERVER_URL' => '']);

        self::assertSame(0, $code);
        self::assertStringContainsString("curl -fsSL 'http://localhost:8787/install.sh?token=", $out);
        self::assertSame("farm: no --server or BOTFARM_SERVER_URL; using http://localhost:8787, which only this Mac can reach\n", $err);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function badCommandLines(): iterable
    {
        yield 'unknown command' => [['enroll'], 'Unknown command: enroll'];
        yield 'bad ttl' => [['enroll-token', '--ttl', '24'], '--ttl must be like 30m, 24h or 7d, got "24"'];
        yield 'zero ttl' => [['enroll-token', '--ttl', '0h'], '--ttl must be like 30m, 24h or 7d, got "0h"'];
        yield 'missing value' => [['enroll-token', '--ttl'], '--ttl needs a value'];
        yield 'unknown option' => [['enroll-token', '--force'], 'Unknown option: --force'];
        yield 'a flag with a value' => [['enroll-token', '--json=yes'], 'Unknown option: --json'];
        yield 'not an option' => [['enroll-token', 'attic'], 'Unexpected argument: attic'];
        yield 'bad server' => [['enroll-token', '--server', 'mac:8787'], '--server must be like http://mac.tailnet.ts.net:8787, got "mac:8787"'];
        yield 'server with a path' => [['enroll-token', '--server', 'http://mac:8787/api'], '--server must be like'];
    }

    /** @param list<string> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('badCommandLines')]
    public function testBadCommandLinesExit2WithTheUsage(array $args, string $message): void
    {
        [$code, $out, $err] = $this->farm($args);

        self::assertSame([2, ''], [$code, $out]);
        self::assertStringStartsWith("farm: {$message}", $err);
        self::assertStringContainsString('Usage: farm <command>', $err);
        self::assertSame(0, $this->store->value('SELECT COUNT(*) FROM enroll_tokens'));
    }

    public function testHelp(): void
    {
        [$code, $out, $err] = $this->farm(['help']);
        self::assertSame([0, ''], [$code, $err]);
        self::assertStringStartsWith('Usage: farm <command>', $out);

        $this->out = self::memory();
        [$code, $out, $err] = $this->farm([]);
        self::assertSame([2, ''], [$code, $out]);
        self::assertStringStartsWith('Usage: farm <command>', $err);
    }

    private static function removeHome(string $home): void
    {
        $files = glob("{$home}/*");
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        if (is_dir($home)) {
            rmdir($home);
        }
    }

    public function testMainOpensTheHomesDatabase(): void
    {
        $home = sys_get_temp_dir() . '/botfarm-farm-' . bin2hex(random_bytes(4));
        try {
            $code = Farm::main(['bin/farm', 'enroll-token', '--json'], ['BOTFARM_SERVER_HOME' => $home, 'BOTFARM_SERVER_URL' => 'http://mac:8787'], $this->out, $this->err);

            self::assertSame(0, $code);
            $token = Json::decodeObject(self::read($this->out))['token'];
            self::assertIsString($token);
            $store = Store::open("{$home}/state.db");
            self::assertNotNull((new EnrollTokens($store))->get(Auth::hashToken($token)));
        } finally {
            self::removeHome($home);
        }
    }

    public function testTheScriptRuns(): void
    {
        $home = sys_get_temp_dir() . '/botfarm-farm-' . bin2hex(random_bytes(4));
        try {
            $command = [PHP_BINARY, __DIR__ . '/../../../bin/farm', 'help'];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['BOTFARM_SERVER_HOME' => $home] + getenv());
            self::assertIsResource($process);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($process), $err);
            self::assertStringStartsWith('Usage: farm <command>', $out);
        } finally {
            self::removeHome($home);
        }
    }
}
