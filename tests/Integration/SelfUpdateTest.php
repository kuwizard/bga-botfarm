<?php

declare(strict_types=1);

namespace Botfarm\Tests\Integration;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\SystemClock;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Http\App;
use Botfarm\Server\Releases\Publisher;
use Botfarm\Server\Releases\ReleaseStore;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Meta;
use Botfarm\Tests\Server\Releases\FarmCheckoutTestCase;

/**
 * §7.7 with nothing faked but systemd: a real server, real releases, the launcher, the agent's own
 * download, self-test and switch. Then a release that dies at its start, and the way back from it.
 *
 * MySQL is kept out of it: BOTFARM_MYSQLD names no file, so the agent starts none.
 */
final class SelfUpdateTest extends FarmCheckoutTestCase
{
    /** @var list<resource> */
    private array $processes = [];
    private int $port;
    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->home = "{$this->dir}/agent";
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe);
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->store = App::openStore(['BOTFARM_SERVER_HOME' => "{$this->dir}/server"], new SystemClock());
        $this->files = new ReleaseStore("{$this->dir}/server/release");
        $this->spawn([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", dirname(__DIR__, 2) . '/server/public/router.php'], 'server');
        $this->until(fn(): bool => is_resource(@fsockopen('127.0.0.1', $this->port)), 'the server listens');
    }

    protected function tearDown(): void
    {
        foreach (array_reverse($this->processes) as $process) {
            proc_terminate($process);
            proc_close($process);
        }
        parent::tearDown();
    }

    /**
     * @param list<string> $command
     * @return resource
     */
    private function spawn(array $command, string $log)
    {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->dir}/{$log}.log", 'a'], 2 => ['file', "{$this->dir}/{$log}.log", 'a']], $pipes, null, [
            'PATH' => (string) getenv('PATH'), 'HOME' => $this->dir, 'XDEBUG_MODE' => 'off',
            'BOTFARM_SERVER_HOME' => "{$this->dir}/server", 'BOTFARM_AGENT_HOME' => $this->home, 'BOTFARM_MYSQLD' => '/nonexistent/mysqld',
        ]);
        self::assertIsResource($process);

        return $this->processes[] = $process;
    }

    /** What systemd's Restart=always does: start it again whenever it ends. @return int its exit code */
    private function launch(): int
    {
        return $this->exitCode($this->spawn(["{$this->home}/bin/launcher"], 'agent'));
    }

    /** @param resource $process */
    private function exitCode($process): int
    {
        $code = null;
        $this->until(static function () use ($process, &$code): bool {
            $status = proc_get_status($process);
            $code = $status['exitcode'];

            return !$status['running'];
        }, 'the agent exits');

        return (int) $code;
    }

    /** @param \Closure(): bool $condition */
    private function until(\Closure $condition, string $what): void
    {
        for ($end = microtime(true) + 20; microtime(true) < $end; usleep(50_000)) {
            if ($condition()) {
                return;
            }
        }
        self::fail("Not in 20 s: {$what}\n" . @file_get_contents("{$this->dir}/agent.log") . @file_get_contents("{$this->dir}/server.log"));
    }

    private function running(): ?string
    {
        return (new Clients($this->store))->byName('attic')?->agentVersion;
    }

    /** @return list<string> kinds */
    private function events(): array
    {
        return array_map(static fn(array $row): string => is_string($row['kind']) ? $row['kind'] : '', $this->store->all('SELECT kind FROM events ORDER BY id'));
    }

    public function testAnUpdateThenARollback(): void
    {
        $publisher = new Publisher($this->checkout, $this->files, $this->store, new SystemClock());
        [$first] = $publisher->publish(null, false);

        // What the installer (H2) will do
        mkdir("{$this->home}/releases/{$first->version}", 0700, true);
        mkdir("{$this->home}/bin");
        Command::run(['tar', '-xzf', $this->files->path($first->version), '-C', "{$this->home}/releases/{$first->version}"]);
        symlink("releases/{$first->version}", "{$this->home}/current");
        copy("{$this->home}/current/agent/bin/launcher", "{$this->home}/bin/launcher");
        chmod("{$this->home}/bin/launcher", 0755);
        $token = (new Enrollment($this->store, new SystemClock()))->createToken(3600)['token'];
        proc_close($this->spawn(["{$this->home}/current/bin/botfarm-agent", 'enroll', '--server', "http://127.0.0.1:{$this->port}", '--token', $token, '--name', 'attic'], 'enroll'));
        array_pop($this->processes);

        // A new version is published: the agent hands over by itself
        $this->write($this->checkout, ['agent/note.txt' => 'second']);
        $this->commit('second');
        [$second] = $publisher->publish(null, true);
        self::assertSame(75, $this->launch());
        self::assertSame(["releases/{$second->version}", "releases/{$first->version}"], [readlink("{$this->home}/current"), readlink("{$this->home}/previous")]);
        self::assertSame($first->version, $this->running());
        self::assertContains('client_restarting', $this->events());

        // The next one passes its self-test, and dies when it is run
        $cli = (string) file_get_contents("{$this->checkout}/agent/src/Cli/AgentCli.php");
        $broken = str_replace("'run' => \$this->agent(", "'run' => throw new \\RuntimeException('broken') ?? \$this->agent(", $cli);
        self::assertNotSame($cli, $broken);
        file_put_contents("{$this->checkout}/agent/src/Cli/AgentCli.php", $broken);
        $this->commit('broken');
        [$third] = $publisher->publish(null, true);
        self::assertSame(75, $this->launch());
        self::assertSame($second->version, $this->running());
        self::assertSame("releases/{$third->version}", readlink("{$this->home}/current"));
        self::assertSame([1, 1, 1], [$this->launch(), $this->launch(), $this->launch()]);
        self::assertSame("releases/{$second->version}", readlink("{$this->home}/current"));

        // Back on the second, which says so and stays, although the target is still the broken one
        self::assertSame($third->version, (new Meta($this->store))->get(Heartbeats::TARGET_KEY));
        $agent = $this->spawn(["{$this->home}/bin/launcher"], 'agent');
        $this->until(fn(): bool => in_array('rollback', $this->events(), true), 'the rollback event');
        self::assertTrue(proc_get_status($agent)['running']);
        $row = $this->store->one("SELECT level, text FROM events WHERE kind = 'rollback'");
        self::assertSame(EventLevel::Error->value, $row['level'] ?? null);
        proc_terminate($agent);
        self::assertSame(0, $this->exitCode($agent));
        self::assertContains('client_stopped', $this->events());
        self::assertSame('stopping', Json::decodeObject((string) file_get_contents("{$this->home}/status.json"))['state']);
    }
}
