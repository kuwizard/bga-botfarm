<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Cli;

use Botfarm\Common\Json;
use Botfarm\Common\Time;
use Botfarm\Server\Cli\Farm;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Notify\Channel;
use Botfarm\Server\Store\EnrollTokens;
use Botfarm\Server\Store\Store;
use Botfarm\Tests\Server\Projects\ManifestFixtures;
use Botfarm\Tests\Server\Service\FakeOs;
use Botfarm\Tests\Server\Store\StoreTestCase;

final class FarmTest extends StoreTestCase
{
    /** @var resource */
    private $out;
    /** @var resource */
    private $err;

    /** @var list<string> */
    private array $repos = [];

    protected function tearDown(): void
    {
        foreach ($this->repos as $dir) {
            @unlink("{$dir}/botfarm.json");
            @rmdir($dir);
        }
    }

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
    private function farm(array $args, array $env = ['BOTFARM_SERVER_URL' => 'http://mac.tail1234.ts.net:8787'], ?FakeOs $os = null): array
    {
        $code = (new Farm($this->store, $this->clock, $env, $this->out, $this->err, os: $os ?? new FakeOs($this->clock)))->run($args);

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
        self::assertSame("farm: no --server or BOTFARM_SERVER_URL, and Tailscale isn't up; using http://localhost:8787, which only this Mac can reach\n", $err);
    }

    public function testWithoutAServerUrlItUsesTheMacsAddressOnTheTailnet(): void
    {
        $os = new FakeOs($this->clock);
        $os->programs['tailscale'] = '/usr/local/bin/tailscale';
        $os->runner = static fn(array $command): array => [0, (string) file_get_contents(__DIR__ . '/../Service/fixtures/tailscale-status.json')];

        [$code, $out, $err] = $this->farm(['enroll-token'], ['BOTFARM_SERVER_PORT' => '18787'], $os);

        self::assertSame([0, ''], [$code, $err]);
        self::assertStringContainsString("curl -fsSL 'http://100.101.102.103:18787/install.sh?token=", $out);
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

    /**
     * A directory with a botfarm.json in it.
     *
     * @param array<string, mixed> $manifest
     */
    private function repo(array $manifest): string
    {
        $dir = sys_get_temp_dir() . '/botfarm-farm-repo-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents("{$dir}/botfarm.json", Json::encode($manifest));
        $this->repos[] = $dir;

        return (string) realpath($dir);
    }

    public function testProjectAddThenShowListAndRefresh(): void
    {
        $repo = $this->repo(ManifestFixtures::nemesis());

        [$code, $out, $err] = $this->farm(['project', 'add', $repo]);
        self::assertSame([0, ''], [$code, $err]);
        self::assertSame(<<<TXT
            nemesis · Nemesis: Retaliation
              repo      {$repo}
              added     2026-12-05T12:00:00Z
              requires  php >=8.4; mysql 8.4; extensions mysqli, mbstring
              list      php vendor/bin/botfarm-kit list --test BgaTools\\Tests\\Game\\RandomPlayTest --provider games --seed-arg 2
              worker    php vendor/bin/phpunit -c tools/tests/phpunit.xml --group bot --filter RandomPlayTest --do-not-cache-result --no-progress
              batch     10 games, 1800 s per game, ~300 MB per worker
              schema    bga_harness_nemesis_bot
              export    tools/bot-runs
              tally     round, end

            TXT, $out);

        $this->out = self::memory();
        [$code, $out] = $this->farm(['project', 'list']);
        self::assertSame(0, $code);
        self::assertSame(sprintf("%-20s %-32s %s\n", 'nemesis', 'Nemesis: Retaliation', $repo), $out);

        $this->out = self::memory();
        [$code, $out] = $this->farm(['project', 'show', 'nemesis']);
        self::assertSame(0, $code);
        self::assertStringStartsWith("nemesis · Nemesis: Retaliation\n", $out);

        file_put_contents("{$repo}/botfarm.json", Json::encode(['title' => 'Nemesis'] + ManifestFixtures::nemesis()));
        $this->out = self::memory();
        [$code, $out] = $this->farm(['project', 'refresh', 'nemesis']);
        self::assertSame(0, $code);
        self::assertStringStartsWith("Refreshed (title): nemesis · Nemesis\n", $out);

        $this->out = self::memory();
        [, $out] = $this->farm(['project', 'refresh', 'nemesis']);
        self::assertStringStartsWith("Unchanged: nemesis · Nemesis\n", $out);
    }

    public function testProjectRefreshWithPathFollowsAMovedRepo(): void
    {
        $this->farm(['project', 'add', $this->repo(ManifestFixtures::nemesis())]);
        $new = $this->repo(ManifestFixtures::nemesis());

        $this->out = self::memory();
        [$code, $out] = $this->farm(['project', 'refresh', 'nemesis', '--path', $new]);

        self::assertSame(0, $code);
        self::assertStringStartsWith("Refreshed (repo_path): nemesis · Nemesis: Retaliation\n  repo      {$new}\n", $out);
    }

    public function testProjectShowOfAMinimalManifest(): void
    {
        $repo = $this->repo(ManifestFixtures::minimal());
        $this->farm(['project', 'add', $repo]);

        $this->out = self::memory();
        [, $out] = $this->farm(['project', 'show', 'tiny']);

        self::assertSame(<<<TXT
            tiny
              repo      {$repo}
              added     2026-12-05T12:00:00Z
              requires  nothing
              list      php list.php
              worker    php work.php
              batch     10 games, 1800 s per game, ~300 MB per worker
              schema    tiny_bot
              export    off
              tally     round, end (default)

            TXT, $out);
    }

    public function testProjectJson(): void
    {
        $repo = $this->repo(ManifestFixtures::nemesis());

        [$code, $out] = $this->farm(['project', 'add', $repo, '--json']);
        $added = Json::decodeObject($out);
        self::assertSame(0, $code);
        self::assertSame(['name', 'title', 'repo_path', 'added_at', 'manifest'], array_keys($added));
        self::assertSame([$repo, '2026-12-05T12:00:00Z', ManifestFixtures::nemesis()], [$added['repo_path'], $added['added_at'], $added['manifest']]);

        $this->out = self::memory();
        [, $out] = $this->farm(['project', 'list', '--json']);
        self::assertSame([$added], Json::decode($out));

        $this->out = self::memory();
        [, $out] = $this->farm(['project', 'show', 'nemesis', '--json']);
        self::assertSame($added, Json::decodeObject($out));

        $this->out = self::memory();
        [, $out] = $this->farm(['project', 'refresh', 'nemesis', '--json']);
        self::assertSame($added + ['changed' => []], Json::decodeObject($out));
    }

    public function testProjectListWithNoProjects(): void
    {
        [$code, $out] = $this->farm(['project', 'list']);
        self::assertSame([0, "No projects. Register one with `farm project add <path>`.\n"], [$code, $out]);
    }

    public function testAProjectProblemExits1WithJustTheMessage(): void
    {
        $manifest = ManifestFixtures::nemesis();
        $manifest['bot']['batch_size'] = 0;
        $repo = $this->repo($manifest);

        [$code, $out, $err] = $this->farm(['project', 'add', $repo]);
        self::assertSame([1, ''], [$code, $out]);
        self::assertSame("farm: Invalid manifest in {$repo}: botfarm.json.bot.batch_size: expected at least 1, got 0\n", $err);
        self::assertSame(0, $this->store->value('SELECT COUNT(*) FROM projects'));

        $this->err = self::memory();
        [$code, , $err] = $this->farm(['project', 'show', 'nope']);
        self::assertSame([1, "farm: No project named \"nope\" (none registered; `farm project add <path>`)\n"], [$code, $err]);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function badProjectLines(): iterable
    {
        yield 'no subcommand' => [['project'], 'project needs add, list, show, refresh or remove'];
        yield 'unknown subcommand' => [['project', 'delete', 'x'], 'Unknown project command: delete'];
        yield 'add without a path' => [['project', 'add'], 'project add needs a path'];
        yield 'show without a name' => [['project', 'show', '--json'], 'project show needs a name'];
        yield 'refresh without a name' => [['project', 'refresh'], 'project refresh needs a name'];
        yield 'remove without a name' => [['project', 'remove', '--yes'], 'project remove needs a name'];
        yield 'yes only on remove' => [['project', 'show', 'x', '--yes'], 'Unknown option: --yes'];
        yield 'list with an argument' => [['project', 'list', 'x'], 'Unexpected argument: x'];
        yield 'path only on refresh' => [['project', 'show', 'x', '--path', '/tmp'], 'Unknown option: --path'];
        yield 'path without a value' => [['project', 'refresh', 'x', '--path'], '--path needs a value'];
        yield 'show with an unknown option' => [['project', 'show', 'x', '--all'], 'Unknown option: --all'];
    }

    /** @param list<string> $args */
    #[\PHPUnit\Framework\Attributes\DataProvider('badProjectLines')]
    public function testBadProjectLinesExit2WithTheUsage(array $args, string $message): void
    {
        [$code, $out, $err] = $this->farm($args);

        self::assertSame([2, ''], [$code, $out]);
        self::assertStringStartsWith("farm: {$message}", $err);
        self::assertStringContainsString('project add <path>', $err);
    }

    public function testAlertsListsAndSwitchesKinds(): void
    {
        [$code, $out] = $this->farm(['alerts']);
        self::assertSame(0, $code);
        self::assertStringStartsWith("client_lost        on   a client has been silent for over 2 min\n", $out);
        self::assertSame(9, substr_count($out, ' on   '));

        [, $out] = $this->farm(['alerts', 'off', 'run_finished']);
        self::assertStringContainsString('run_finished       off  every game', $out);

        $this->out = self::memory();
        [, $out] = $this->farm(['alerts', '--json']);
        $on = Json::decodeObject($out);
        self::assertSame(['client_lost', 'client_back', 'memory_kill', 'memory_paused', 'previous_boot_oom', 'rollback', 'run_finished', 'new_cluster', 'cluster_regressed'], array_keys($on));
        self::assertSame(['run_finished'], array_keys($on, false, true));

        $this->out = self::memory();
        [, $out] = $this->farm(['alerts', 'on', 'run_finished', '--json']);
        self::assertNotContains(false, Json::decodeObject($out));
    }

    public function testAlertsUsage(): void
    {
        foreach ([
            [['alerts', 'mute'], 'Unknown alerts command: mute'],
            [['alerts', 'off'], 'alerts off needs a kind: client_lost, client_back,'],
            [['alerts', 'on', 'bogus'], 'alerts on needs a kind: client_lost,'],
            [['alerts', 'test', 'now'], 'Unexpected argument: now'],
            [['alerts', 'off', 'rollback', 'memory_kill'], 'Unexpected argument: memory_kill'],
            [['alerts', 'off', 'rollback', '--bogus'], 'Unknown option: --bogus'],
        ] as [$args, $message]) {
            $this->err = self::memory();
            [$code, , $err] = $this->farm($args);
            self::assertSame(Farm::USAGE, $code);
            self::assertStringStartsWith("farm: {$message}", $err);
        }
        [, $out] = $this->farm(['alerts', '--json']);
        self::assertNotContains(false, Json::decodeObject($out), 'a refused command changes nothing');
    }

    public function testAlertsTestSendsASample(): void
    {
        $channel = new class () implements Channel {
            /** @var list<string> */
            public array $sent = [];
            public ?string $why = null;

            public function send(string $title, string $message): ?string
            {
                $this->sent[] = "{$title}: {$message}";

                return $this->why;
            }
        };
        $farm = new Farm($this->store, $this->clock, [], $this->out, $this->err, alertChannel: $channel);

        self::assertSame(Farm::OK, $farm->run(['alerts', 'test']));
        self::assertSame(['Test: Alerts from the farm look like this'], $channel->sent);
        self::assertStringStartsWith('Sent.', self::read($this->out));

        $channel->why = 'no osascript on this machine';
        self::assertSame(Farm::FAILED, $farm->run(['alerts', 'test']));
        self::assertSame("farm: could not send it: no osascript on this machine\n", self::read($this->err));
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
