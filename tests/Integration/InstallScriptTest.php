<?php

declare(strict_types=1);

namespace Botfarm\Tests\Integration;

use Botfarm\Common\Json;
use Botfarm\Common\SystemClock;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Http\App;
use Botfarm\Server\Releases\ReleaseStore;
use Botfarm\Server\Store\Clients;
use Botfarm\Tests\Server\Releases\FarmCheckoutTestCase;

/**
 * `agent/install/install.sh` (§9.2), piped into bash from a real server, with the real release, enroll,
 * launcher and agent. What only an Ubuntu has is a stub on the PATH that writes down how it was called:
 * sudo, apt, dpkg, systemctl, loginctl, ldconfig, tailscale, and curl for addresses that aren't the server's.
 * So this checks the script's own steps, not that Ubuntu's packages or systemd do what it expects.
 */
final class InstallScriptTest extends FarmCheckoutTestCase
{
    /** @var resource */
    private $server;
    private int $port;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->store = App::openStore(['BOTFARM_SERVER_HOME' => "{$this->dir}/server"], new SystemClock());
        $this->files = new ReleaseStore("{$this->dir}/server/release");
        $this->publisher()->publish(null, true);
        $this->token = $this->newToken();

        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", dirname(__DIR__, 2) . '/server/public/router.php'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->dir}/server.log", 'a'], 2 => ['file', "{$this->dir}/server.log", 'a']], $pipes, null, [
            'PATH' => (string) getenv('PATH'), 'HOME' => $this->dir, 'XDEBUG_MODE' => 'off', 'BOTFARM_SERVER_HOME' => "{$this->dir}/server",
        ]);
        self::assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 100 && !is_resource(@fsockopen('127.0.0.1', $this->port)); $i++) {
            usleep(50_000);
        }
        $this->fakeUbuntu();
    }

    protected function tearDown(): void
    {
        $this->shell('[ ! -f "$HOME/service.pid" ] || kill "$(cat "$HOME/service.pid")" 2>/dev/null; for i in 1 2 3 4 5 6 7 8 9 10 11 12 13 14 15 16 17 18 19 20; do kill -0 "$(cat "$HOME/service.pid" 2>/dev/null)" 2>/dev/null || break; sleep 0.25; done');
        proc_terminate($this->server);
        proc_close($this->server);
        parent::tearDown();
    }

    private function newToken(): string
    {
        return (new Enrollment($this->store, new SystemClock()))->createToken(3600)['token'];
    }

    private function fakeUbuntu(): void
    {
        $this->write($this->dir, [
            'home/.keep' => '',
            'root/etc/os-release' => "PRETTY_NAME=\"Ubuntu 24.04\"\nVERSION_CODENAME=noble\n",
            'root/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources' => "URIs: https://ppa.launchpadcontent.net/ondrej/php/ubuntu/\n",
            'root/etc/apt/sources.list.d/other.list' => "deb https://example.test stable main\n",
            'root/proc/version' => "Linux version 6.6 (Microsoft)\n",
            'root/run/systemd/system/.keep' => '',
            // The MySQL "tarball": two programs that know their version
            'mysql/mysql-8.4.4/bin/mysqld' => "#!/bin/sh\necho \"\$0  Ver 8.4.4 for Linux on aarch64\"\n",
            'mysql/mysql-8.4.4/bin/mysql' => "#!/bin/sh\necho \"\$0  Ver 8.4.4 for Linux on aarch64\"\n",
        ]);
        Command::run(['chmod', '+x', "{$this->dir}/mysql/mysql-8.4.4/bin/mysqld", "{$this->dir}/mysql/mysql-8.4.4/bin/mysql"]);
        Command::run(['tar', '-cJf', "{$this->dir}/mysql.tar.xz", '-C', "{$this->dir}/mysql", 'mysql-8.4.4']);

        $curl = trim(Command::run(['sh', '-c', 'command -v curl']));
        $note = 'echo "${0##*/} $*" >>"$HOME/calls"' . "\n";
        $stubs = [
            'uname' => 'if [ "$1" = -m ]; then echo aarch64; else exec /usr/bin/uname "$@"; fi',
            'hostname' => 'echo Attic_PC.local',
            'sudo' => $note . 'case "$1" in -n|-v) exit 0 ;; esac; exec env "$@"',
            'apt-get' => $note,
            'apt-cache' => 'if [ "$1" = policy ]; then echo "  Candidate: ${FAKE_PHP:-2:8.3+93ubuntu2}"; fi',
            'dpkg' => $note,
            'dpkg-query' => 'exit 1',
            'ldconfig' => 'printf "\tlibaio.so.1t64 (libc6,AArch64) => /lib/aarch64-linux-gnu/libaio.so.1t64\n"',
            'loginctl' => $note,
            'tailscale' => $note,
            'curl' => "case \"\$*\" in\n*mysql.com*) echo \"curl \$*\" >>\"\$HOME/calls\"; cat '{$this->dir}/mysql.tar.xz' ;;\n*sury.org*) echo \"curl \$*\" >>\"\$HOME/calls\" ;;\n*) exec '{$curl}' \"\$@\" ;;\nesac",
            // systemd: `restart` runs the launcher, `stop` ends it and waits
            'systemctl' => $note . <<<'SH'
                pid=$(cat "$HOME/service.pid" 2>/dev/null)
                case "$2" in stop|restart)
                    [ -n "$pid" ] && kill "$pid" 2>/dev/null
                    while [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null; do sleep 0.1; done ;;
                esac
                if [ "$2" = restart ]; then
                    nohup "$HOME/.botfarm/agent/bin/launcher" >>"$HOME/agent.log" 2>&1 </dev/null &
                    echo $! >"$HOME/service.pid"
                fi
                SH,
        ];
        foreach ($stubs as $name => $script) {
            $this->write($this->dir, ["bin/{$name}" => "#!/bin/sh\n{$script}\n"]);
            chmod("{$this->dir}/bin/{$name}", 0755);
        }
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string} exit code; stdout and stderr
     */
    private function shell(string $command, array $env = []): array
    {
        $log = "{$this->dir}/shell.log";
        // In a session of its own there is no terminal to ask on, whoever runs the tests
        $process = proc_open([PHP_BINARY, '-r', 'posix_setsid(); pcntl_exec("/bin/bash", ["-c", $argv[1]]);', $command], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, null, [
            'PATH' => "{$this->dir}/bin:" . dirname(PHP_BINARY) . ':' . getenv('PATH'), 'HOME' => "{$this->dir}/home", 'XDEBUG_MODE' => 'off',
            'BOTFARM_INSTALL_SYSROOT' => "{$this->dir}/root", 'BOTFARM_MYSQLD' => '/nonexistent/mysqld', ...$env,
        ]);
        self::assertIsResource($process);
        $code = proc_close($process);

        return [$code, (string) file_get_contents($log)];
    }

    /**
     * @param array<string, string> $env
     * @return array{int, string}
     */
    private function install(string $args = '', array $env = [], ?string $token = null): array
    {
        return $this->shell("set -o pipefail; curl -fsSL 'http://127.0.0.1:{$this->port}/install.sh?token=" . ($token ?? $this->token) . "' | bash -s -- {$args}", $env);
    }

    private function calls(): string
    {
        $calls = (string) @file_get_contents("{$this->dir}/home/calls");
        @unlink("{$this->dir}/home/calls");

        return $calls;
    }

    public function testAFreshComputerThenTheSameCommandAgainThenANewRelease(): void
    {
        $agent = "{$this->dir}/home/.botfarm/agent";
        [$code, $out] = $this->install('--name attic --location "The attic"');
        self::assertSame(0, $code, $out . @file_get_contents("{$this->dir}/home/agent.log"));

        $client = (new Clients($this->store))->byName('attic');
        self::assertNotNull($client);
        self::assertSame('The attic', $client->location);
        self::assertNotNull($client->lastSeen, 'it waited for the first heartbeat');
        self::assertStringContainsString("attic plays for the farm: http://127.0.0.1:{$this->port}/clients/{$client->id}\n", $out);
        self::assertStringContainsString('wsl.exe --exec sleep infinity', $out);
        self::assertStringNotContainsString($this->token, $out);

        $calls = $this->calls();
        self::assertFileDoesNotExist("{$this->dir}/root/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources");
        self::assertFileExists("{$this->dir}/root/etc/apt/sources.list.d/other.list");
        self::assertStringContainsString("URIs: https://packages.sury.org/php/\nSuites: noble\n", (string) file_get_contents("{$this->dir}/root/etc/apt/sources.list.d/php.sources"));
        self::assertStringContainsString('install -y -qq php8.4-cli php8.4-curl php8.4-mysql php8.4-mbstring php8.4-xml php8.4-pcov libaio1t64 libnuma1 libncurses6', $calls);
        self::assertStringContainsString('mysql-8.4.4-linux-glibc2.28-aarch64.tar.xz', $calls);
        self::assertStringContainsString("tailscale set --hostname=attic\n", $calls);
        self::assertStringContainsString('loginctl enable-linger ', $calls);
        self::assertStringContainsString("systemctl --user enable botfarm-agent.service\n", $calls);
        // Named to be read after Ubuntu's own timeout.conf, which would overrule it
        $dropIn = "{$this->dir}/root/etc/systemd/system/user@" . posix_getuid() . '.service.d/zz-botfarm.conf';
        self::assertStringContainsString("[Unit]\nAfter=tailscaled.service\n[Service]\nTimeoutStopSec=20\n", (string) file_get_contents($dropIn));
        self::assertStringContainsString("[Unit]\nAfter=network.target\n", (string) file_get_contents("{$this->dir}/root/etc/systemd/system/tailscaled.service.d/botfarm.conf"));
        self::assertStringContainsString("sudo systemctl daemon-reload\n", $calls);
        self::assertFileDoesNotExist("{$this->dir}/root/etc/sudoers.d/botfarm-power", 'WSL cannot start itself');
        self::assertLessThan(strpos($calls, 'mysql.com'), strrpos($calls, 'sudo '), 'no password is wanted after the long download');
        self::assertSame('/lib/aarch64-linux-gnu/libaio.so.1t64', readlink("{$this->dir}/home/.botfarm/mysql/lib/libaio.so.1"));
        self::assertFileEquals("{$agent}/current/agent/install/botfarm-agent.service", "{$this->dir}/home/.config/systemd/user/botfarm-agent.service");
        self::assertSame(['0755', '0600'], [substr(sprintf('%o', fileperms("{$agent}/bin/launcher")), -4), substr(sprintf('%o', fileperms("{$agent}/agent.json")), -4)]);

        // The same command: nothing is fetched or enrolled again
        $first = readlink("{$agent}/current");
        [$code, $out] = $this->install();
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('Enrolled already as attic', $out);
        $calls = $this->calls();
        self::assertStringNotContainsString('mysql.com', $calls);
        self::assertStringNotContainsString('sury.org', $calls);
        self::assertStringContainsString('install -y -qq php8.4-cli', $calls);
        self::assertSame([$first, false], [readlink("{$agent}/current"), @readlink("{$agent}/previous")]);

        // A newer release, and a token that the server no longer knows
        $this->shell('systemctl --user stop botfarm-agent.service'); // or it would update itself first
        $this->write($this->checkout, ['agent/note.txt' => 'second']);
        $this->commit('second');
        [$second] = $this->publisher()->publish(null, true);
        $config = Json::decodeObject((string) file_get_contents("{$agent}/agent.json"));
        file_put_contents("{$agent}/agent.json", Json::encode(['token' => 'gone'] + $config, 'agent.json'));
        [$code, $out] = $this->install('', [], $this->newToken());
        self::assertSame(0, $code, $out);
        self::assertStringContainsString('enrolling again', $out);
        self::assertSame(["releases/{$second->version}", $first], [readlink("{$agent}/current"), readlink("{$agent}/previous")]);
        self::assertSame([$client->id, $second->version], [(new Clients($this->store))->byName('attic')?->id, (new Clients($this->store))->byName('attic')?->agentVersion]);
    }

    public function testARealComputerMaySwitchItselfOff(): void
    {
        // Stops at the MySQL that isn't one: far enough
        $this->write($this->dir, [
            'empty/x' => '', 'root/proc/version' => "Linux version 7\n", 'root/sys/class/rtc/rtc0/wakealarm' => '', 'root/etc/sudoers.d/README' => '',
            'bin/systemd-detect-virt' => "#!/bin/sh\necho \"\${FAKE_VIRT:-none}\"\n[ -n \"\$FAKE_VIRT\" ]\n",
            'bin/visudo' => "#!/bin/sh\necho \"visudo \$*\" >>\"\$HOME/calls\"\nexit \${FAKE_VISUDO:-0}\n",
        ]);
        chmod("{$this->dir}/bin/systemd-detect-virt", 0755);
        chmod("{$this->dir}/bin/visudo", 0755);
        Command::run(['tar', '-cJf', "{$this->dir}/mysql.tar.xz", '-C', "{$this->dir}/empty", '.']);
        $script = "{$this->dir}/root/usr/local/sbin/botfarm-power";
        $rule = "{$this->dir}/root/etc/sudoers.d/botfarm-power";

        $this->install('', ['FAKE_VIRT' => 'kvm']);
        self::assertFileDoesNotExist($script, 'a rented server');
        self::assertStringContainsString('the sudo rule for botfarm-power is not valid here', $this->install('', ['FAKE_VISUDO' => '1'])[1]);
        self::assertSame([false, false], [is_file($rule), is_file("{$rule}.new")]);

        [, $out] = $this->install();
        self::assertStringContainsString('mysqld does not run', $out);
        self::assertStringContainsString('Can it? this computer has no clock that can start it', $out, 'it ran: the test has no /sys');
        self::assertStringStartsWith("#!/bin/bash\n# Botfarm: switches", (string) file_get_contents($script));
        self::assertStringContainsString(" ALL=(root) NOPASSWD: /usr/local/sbin/botfarm-power\n", (string) file_get_contents($rule));
        self::assertSame([0755, 0440], [fileperms($script) & 0777, fileperms($rule) & 0777]);
    }

    public function testUbuntusOwnPhpIsTakenWhenItIsNewEnough(): void
    {
        unlink("{$this->dir}/root/etc/apt/sources.list.d/ondrej-ubuntu-php-noble.sources");
        // Stops at the MySQL that isn't one: far enough
        $this->write($this->dir, ['empty/x' => '']);
        Command::run(['tar', '-cJf', "{$this->dir}/mysql.tar.xz", '-C', "{$this->dir}/empty", '.']);
        [$code, $out] = $this->install('', ['FAKE_PHP' => '2:8.5+99ubuntu1']);

        self::assertSame(1, $code);
        self::assertStringContainsString('mysqld does not run', $out);
        $calls = $this->calls();
        self::assertStringContainsString('install -y -qq php-cli php-curl', $calls);
        self::assertStringNotContainsString('sury.org', $calls);
        self::assertStringContainsString('tailscale set --hostname=attic-pc', $calls, 'without a terminal the name comes from the hostname');
        self::assertSame([], (new Clients($this->store))->all(), 'not enrolled');
    }

    public function testWhatStopsIt(): void
    {
        self::assertStringContainsString("a client's name is made of a-z, 0-9 and -, got 'My PC'", $this->install("--name 'My PC'")[1]);
        self::assertStringContainsString('unknown argument: --nmae', $this->install('--nmae x')[1]);
        self::assertStringContainsString('--name needs a value', $this->install('--name')[1]);
        [$code, $out] = $this->install('', [], 'wrong');
        self::assertSame([1, true], [$code, str_contains($out, 'Unknown enroll token')]);

        $this->write($this->dir, ['bin/uname' => "#!/bin/sh\necho riscv64\n"]);
        self::assertStringContainsString('no MySQL build for riscv64', $this->install()[1]);
        self::assertSame('', $this->calls(), 'nothing was changed by then');
    }

    public function testSystemdIsTurnedOnInWsl(): void
    {
        Command::run(['rm', '-r', "{$this->dir}/root/run"]);
        $conf = "{$this->dir}/root/etc/wsl.conf";
        foreach ([
            [null, "\n[boot]\nsystemd=true\n"],
            ["[boot]\ncommand=x\n[user]\ndefault=p\n", "[boot]\nsystemd=true\ncommand=x\n[user]\ndefault=p\n"],
            ["[boot]\nsystemd = false\n", "[boot]\nsystemd=true\n"],
        ] as [$before, $after]) {
            @unlink($conf);
            if ($before !== null) {
                file_put_contents($conf, $before);
            }
            [$code, $out] = $this->install();
            self::assertSame([1, true], [$code, str_contains($out, 'wsl --shutdown')], $out);
            self::assertSame($after, file_get_contents($conf));
        }

        $this->write($this->dir, ['root/proc/version' => "Linux version 6.8\n"]);
        self::assertStringContainsString('systemd does not run here', $this->install()[1]);
    }
}
