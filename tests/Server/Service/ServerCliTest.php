<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Service;

use Botfarm\Common\Json;
use Botfarm\Server\Service\Launchd;
use Botfarm\Server\Service\Serve;
use Botfarm\Server\Service\ServerCli;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Meta;
use Botfarm\Tests\Server\Store\StoreTestCase;

final class ServerCliTest extends StoreTestCase
{
    private const string ROOT = '/Users/p/BGA/bga-botfarm';

    private string $dir;
    private FakeOs $os;
    private Meta $meta;
    /** @var array<string, mixed> */
    private array $env;
    /** @var array<string, ?int> launchd jobs loaded, with their pid (null: not running) */
    private array $loaded = [];
    /** @var list<string> labels whose bootstrap fails */
    private array $failing = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/botfarm-cli-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->os = new FakeOs($this->clock);
        $this->os->runner = $this->launchctl(...);
        $this->meta = new Meta($this->store);
        $this->env = ['HOME' => $this->dir, 'BOTFARM_SERVER_HOME' => "{$this->dir}/home", 'BOTFARM_SERVER_PORT' => '18787', 'PATH' => '/usr/bin', 'ODD' => 7];
    }

    protected function tearDown(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->dir);
    }

    /**
     * A fake launchctl over {@see $loaded}.
     *
     * @param list<string> $command
     * @return array{int, string}
     */
    private function launchctl(array $command): array
    {
        $label = basename($command[2] ?? '', '.plist');
        switch ($command[1] ?? null) {
            case 'print':
                if (!array_key_exists($label, $this->loaded)) {
                    return [113, "Could not find service \"{$label}\"\n"];
                }

                return [0, "{$command[2]} = {\n\tstate = running\n" . ($this->loaded[$label] === null ? '' : "\tpid = {$this->loaded[$label]}\n") . "}\n"];
            case 'bootstrap':
                $label = basename($command[3], '.plist');
                if (in_array($label, $this->failing, true)) {
                    return [5, "Bootstrap failed: 5: Input/output error\n"];
                }
                $this->loaded[$label] = 500 + count($this->loaded);

                return [0, ''];
            case 'bootout':
                unset($this->loaded[$label]);

                return [0, ''];
            case 'kickstart':
                $this->loaded[$label] ??= 600;

                return [0, ''];
        }

        return [1, 'unexpected'];
    }

    /** @return array{int, string, string} exit code, stdout, stderr */
    private function cli(string ...$args): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        $code = (new ServerCli($this->store, $this->clock, $this->os, $this->env, self::ROOT, $out, $err))->run(array_values($args));
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    private function plist(string $label): string
    {
        return "{$this->dir}/Library/LaunchAgents/{$label}.plist";
    }

    public function testUsage(): void
    {
        [$code, $out, $err] = $this->cli();
        self::assertSame([ServerCli::USAGE, ''], [$code, $out]);
        self::assertStringStartsWith('Usage: botfarm-server <command>', $err);

        [$code, $out] = $this->cli('help');
        self::assertSame(ServerCli::OK, $code);
        self::assertStringContainsString('install-launchd', $out);

        foreach ([['bogus', 'Unknown command: bogus'], ['start --now', 'Unexpected argument: --now'], ['status --bogus', 'Unexpected argument: --bogus'], ['doctor --bogus', 'Unexpected argument: --bogus']] as [$args, $message]) {
            [$code, , $err] = $this->cli(...explode(' ', $args));
            self::assertSame(ServerCli::USAGE, $code);
            self::assertStringStartsWith("botfarm-server: {$message}\n\nUsage:", $err);
        }
    }

    public function testDoctor(): void
    {
        [$code, $out] = $this->cli('doctor');
        self::assertSame(ServerCli::FAILED, $code);
        self::assertStringContainsString("FAIL  tailscale  not installed on this Mac", $out);
        self::assertStringContainsString("FAIL  addresses  the server isn't running", $out);
        self::assertStringContainsString("ok    clients    none enrolled yet", $out);

        // A listener whose process is gone doesn't count
        $this->os->alive = [71 => true];
        $this->meta->set(Serve::LISTEN_KEY, '{"127.0.0.1:18787": 71, "100.101.102.103:18787": 72}');
        $this->os->programs['tailscale'] = '/usr/local/bin/tailscale';
        $this->os->runner = static fn(array $command): array => [0, (string) file_get_contents(__DIR__ . '/fixtures/tailscale-status.json')];
        [$code, $out] = $this->cli('doctor', '--json');
        self::assertSame(ServerCli::FAILED, $code);
        $json = Json::decodeObject($out);
        self::assertFalse($json['ok']);
        self::assertIsArray($json['checks']);
        self::assertContains(['check' => 'addresses', 'level' => 'ok', 'text' => '127.0.0.1:18787 answers'], $json['checks']);

        $this->os->alive[72] = true;
        [$code, $out] = $this->cli('doctor');
        self::assertSame(ServerCli::OK, $code, $out);
        self::assertStringContainsString('ok    addresses  100.101.102.103:18787 answers', $out);
    }

    public function testStartWithPidFiles(): void
    {
        [$code, $out] = $this->cli('start');

        self::assertSame(ServerCli::OK, $code, $out);
        self::assertSame([
            [PHP_BINARY, self::ROOT . '/bin/botfarm-server', 'serve'],
            [PHP_BINARY, self::ROOT . '/bin/botfarm-server', 'tick'],
        ], array_column($this->os->spawned, 'command'));
        self::assertSame(["{$this->dir}/home/logs/server.out", "{$this->dir}/home/logs/ticker.out"], array_column($this->os->spawned, 'log'));
        self::assertSame(self::ROOT, $this->os->spawned[0]['cwd']);
        self::assertSame(['HOME', 'BOTFARM_SERVER_HOME', 'BOTFARM_SERVER_PORT', 'PATH'], array_keys($this->os->spawned[0]['env']), 'strings only');
        self::assertSame("1000\n", file_get_contents("{$this->dir}/home/run/server.pid"));
        self::assertSame("1001\n", file_get_contents("{$this->dir}/home/run/ticker.pid"));
        self::assertStringStartsWith("server      running (pid 1000)\nticker      running (pid 1001), never ticked\nhttp        http://127.0.0.1:18787/ answers 200\n", $out);
        self::assertStringEndsWith("managed by  pid files\n", $out);

        // Again: nothing new
        [$code, $out] = $this->cli('start');
        self::assertSame(ServerCli::OK, $code);
        self::assertStringStartsWith("server is already running (pid 1000)\nticker is already running (pid 1001)\n", $out);
        self::assertCount(2, $this->os->spawned);

        // A stale pid file is no process
        $this->os->exit(1001);
        $this->cli('start');
        self::assertCount(3, $this->os->spawned);
        self::assertSame("1002\n", file_get_contents("{$this->dir}/home/run/ticker.pid"));
    }

    public function testStartWaitsTenSecondsForTheServerToAnswer(): void
    {
        $this->os->http = null;

        [$code, $out] = $this->cli('start');

        self::assertSame(ServerCli::FAILED, $code);
        self::assertStringContainsString('http        http://127.0.0.1:18787/ does not answer', $out);
        self::assertSame(10.0, $this->os->slept);
    }

    public function testStopWithPidFiles(): void
    {
        [$code, $out] = $this->cli('stop');
        self::assertSame([ServerCli::OK, "server was not running\nticker was not running\n"], [$code, $out]);

        $this->cli('start');
        $this->os->stubborn[1001] = true;
        // A php -S whose serve was killed, and one already gone
        $this->meta->set(Serve::LISTEN_KEY, '{"127.0.0.1:18787":2000,"100.64.0.5:18787":2001,"bad":"x"}');
        $this->os->alive[2000] = true;
        $this->os->slept = 0.0;

        [$code, $out] = $this->cli('stop');

        self::assertSame(ServerCli::OK, $code);
        self::assertSame("server stopped (pid 1000)\nticker stopped (pid 1001)\nstopped a leftover php -S on 127.0.0.1:18787 (pid 2000)\n", $out);
        self::assertSame([[1000, SIGTERM, true], [1001, SIGTERM, true], [1001, SIGKILL, true], [2000, SIGTERM, true]], $this->os->signals);
        self::assertEqualsWithDelta(5.0, $this->os->slept, 0.15, 'the stubborn ticker had 5 s');
        self::assertFileDoesNotExist("{$this->dir}/home/run/server.pid");
        self::assertNull($this->meta->get(Serve::LISTEN_KEY));
    }

    public function testStatus(): void
    {
        $this->cli('start');
        $this->meta->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
        $this->meta->set(Ticker::LAST_TICK_KEY, '2026-12-05T11:59:57Z');
        $this->meta->set(Ticker::CAFFEINATE_KEY, '3000');
        $this->os->alive[3000] = true;
        $this->meta->set(Serve::LISTEN_KEY, '{"127.0.0.1:18787":2000,"100.64.0.5:18787":2001}');

        [$code, $out] = $this->cli('status');
        self::assertSame(ServerCli::OK, $code);
        self::assertSame(<<<TXT
            server      running (pid 1000), listening on 127.0.0.1:18787, 100.64.0.5:18787
            ticker      running (pid 1001), last tick 3 s ago
            http        http://127.0.0.1:18787/ answers 200
            started at  2026-12-05T11:00:00Z
            caffeinate  held (pid 3000)
            managed by  pid files

            TXT, $out);

        [$code, $out] = $this->cli('status', '--json');
        self::assertSame(ServerCli::OK, $code);
        self::assertSame([
            'managed_by' => 'pid files',
            'server' => ['running' => true, 'pid' => 1000, 'listen' => ['127.0.0.1:18787', '100.64.0.5:18787']],
            'ticker' => ['running' => true, 'pid' => 1001, 'last_tick' => '2026-12-05T11:59:57Z', 'last_tick_age_s' => 3],
            'http' => ['url' => 'http://127.0.0.1:18787/', 'status' => 200],
            'started_at' => '2026-12-05T11:00:00Z',
            'caffeinate_pid' => 3000,
            'ok' => true,
        ], Json::decodeObject($out));

        // The server is down, the server answers something else, caffeinate is gone
        $this->os->exit(1000);
        $this->os->exit(3000);
        $this->os->http = 500;
        [$code, $out] = $this->cli('status', '--json');
        $status = Json::decodeObject($out);
        self::assertSame(ServerCli::FAILED, $code);
        self::assertSame([['running' => false, 'pid' => null, 'listen' => []], 500, null, false], [$status['server'], $status['http']['status'] ?? null, $status['caffeinate_pid'], $status['ok']]);

        [, $out] = $this->cli('status');
        self::assertStringContainsString("server      not running\n", $out);
        self::assertStringContainsString("caffeinate  not held\n", $out);
    }

    public function testInstallLaunchd(): void
    {
        [$code, $out, $err] = $this->cli('install-launchd');

        self::assertSame(ServerCli::OK, $code, $err);
        self::assertStringStartsWith("installed {$this->plist(Launchd::SERVER)}\ninstalled {$this->plist(Launchd::TICKER)}\n", $out);
        self::assertStringContainsString("server      running (pid 500)\nticker      running (pid 501)", $out);
        self::assertStringEndsWith("managed by  launchd\n", $out);
        self::assertSame([], $this->os->spawned, 'launchd starts them, not us');

        $plist = (string) file_get_contents($this->plist(Launchd::TICKER));
        self::assertStringContainsString('<string>' . PHP_BINARY . '</string>', $plist, 'no php on the PATH');
        foreach ([
            '<string>' . self::ROOT . '/bin/botfarm-server</string>', '<string>tick</string>',
            "<key>BOTFARM_SERVER_HOME</key>\n        <string>{$this->dir}/home</string>",
            "<key>BOTFARM_SERVER_PORT</key>\n        <string>18787</string>",
            "<key>HOME</key>\n        <string>{$this->dir}</string>",
            '<string>' . Launchd::PATH . '</string>',
            "<string>{$this->dir}/home/logs/ticker.out</string>",
        ] as $needle) {
            self::assertStringContainsString($needle, $plist);
        }
        self::assertDirectoryExists("{$this->dir}/home/logs");

        // Installing again unloads the old ones first; the php on the PATH survives `brew upgrade`
        $before = count($this->os->ran);
        $this->os->programs['php'] = '/opt/homebrew/bin/php';
        $this->cli('install-launchd');
        self::assertStringContainsString('<string>/opt/homebrew/bin/php</string>', (string) file_get_contents($this->plist(Launchd::SERVER)));
        $verbs = array_map(static fn(array $c): string => $c[1] . ' ' . basename($c[3] ?? $c[2], '.plist'), array_slice($this->os->ran, $before));
        self::assertSame(['print dev.botfarm.server', 'bootout dev.botfarm.server', 'bootstrap dev.botfarm.server'], array_slice($verbs, 0, 3));
    }

    public function testInstallLaunchdRefusals(): void
    {
        $this->cli('start');
        [$code, , $err] = $this->cli('install-launchd');
        self::assertSame(ServerCli::FAILED, $code);
        self::assertSame("botfarm-server: server is running from `start` (pid 1000); run `botfarm-server stop` first\n", $err);
        self::assertFileDoesNotExist($this->plist(Launchd::SERVER));

        $this->cli('stop');
        $this->failing = [Launchd::SERVER];
        [$code, , $err] = $this->cli('install-launchd');
        self::assertSame(ServerCli::FAILED, $code);
        self::assertSame("botfarm-server: launchctl could not load dev.botfarm.server: Bootstrap failed: 5: Input/output error\n", $err);
    }

    public function testStartStopAndUninstallThroughLaunchd(): void
    {
        $this->cli('install-launchd');

        // stop unloads them
        [$code, $out] = $this->cli('stop');
        self::assertSame(ServerCli::OK, $code);
        self::assertSame("server stopped\nticker stopped\nThey start again at login; `botfarm-server uninstall-launchd` removes them for good.\n", $out);
        self::assertSame([], $this->loaded);
        [, $out] = $this->cli('stop');
        self::assertStringStartsWith("server was not running\nticker was not running\n", $out);

        // start loads what isn't loaded, and kickstarts what is
        $this->loaded = [Launchd::TICKER => null];
        $this->failing = [Launchd::SERVER];
        [$code, $out, $err] = $this->cli('start');
        self::assertSame("botfarm-server: launchctl could not start dev.botfarm.server: Bootstrap failed: 5: Input/output error\n", $err);
        self::assertSame(ServerCli::FAILED, $code);
        self::assertStringContainsString("server      not running\nticker      running (pid 600)", $out);
        self::assertContains(['launchctl', 'kickstart', 'gui/501/dev.botfarm.ticker'], $this->os->ran);

        // uninstall unloads and removes them, and stops leftover listeners
        $this->meta->set(Serve::LISTEN_KEY, '{"127.0.0.1:18787":2000}');
        $this->os->alive[2000] = true;
        [$code, $out] = $this->cli('uninstall-launchd');
        self::assertSame(ServerCli::OK, $code);
        self::assertSame("removed {$this->plist(Launchd::SERVER)}\nremoved {$this->plist(Launchd::TICKER)}\nstopped a leftover php -S on 127.0.0.1:18787 (pid 2000)\n", $out);
        self::assertSame([], $this->loaded);
        self::assertFileDoesNotExist($this->plist(Launchd::TICKER));
        [, $out] = $this->cli('uninstall-launchd');
        self::assertSame('', $out);
    }

    public function testServeAndTickRunInTheForeground(): void
    {
        $this->env['BOTFARM_SERVER_BIND'] = '127.0.0.1';
        $this->os->stopOnSleep = 1;
        [$code] = $this->cli('serve');
        self::assertSame(ServerCli::OK, $code);
        self::assertSame('127.0.0.1:18787', $this->os->children[0]['command'][7]);
        self::assertSame("{$this->dir}/home/logs/http.out", $this->os->children[0]['log']);

        $os = new FakeOs($this->clock);
        $os->stopOnSleep = 1;
        $this->os = $os;
        [$code] = $this->cli('tick');
        self::assertSame(ServerCli::OK, $code);
        self::assertSame('2026-12-05T12:00:01Z', $this->meta->get(Ticker::LAST_TICK_KEY));
        self::assertStringContainsString('"kind":"ticker_stopped"', (string) file_get_contents("{$this->dir}/home/logs/server.log"));
    }

    public function testMain(): void
    {
        $out = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        self::assertSame(ServerCli::OK, ServerCli::main(['botfarm-server', 'help'], $this->env, $out, $out));
        self::assertFileExists("{$this->dir}/home/state.db");
    }
}
