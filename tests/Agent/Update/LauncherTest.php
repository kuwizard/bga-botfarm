<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Update;

use PHPUnit\Framework\TestCase;

/** `agent/bin/launcher`, run for real on fake releases that are one-line shell scripts (§7.7). */
final class LauncherTest extends TestCase
{
    private const string GOOD = 'aaaaaaaaaa';
    private const string BAD = 'bbbbbbbbbb';

    private string $home;

    protected function setUp(): void
    {
        $this->home = sys_get_temp_dir() . '/botfarm-launcher-' . bin2hex(random_bytes(4));
        mkdir($this->home);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
    }

    private function release(string $version, string $script): void
    {
        mkdir("{$this->home}/releases/{$version}/bin", 0700, true);
        file_put_contents("{$this->home}/releases/{$version}/bin/botfarm-agent", "#!/bin/sh\n{$script}\n");
        chmod("{$this->home}/releases/{$version}/bin/botfarm-agent", 0755);
    }

    private function link(string $name, string $version): void
    {
        symlink("releases/{$version}", "{$this->home}/{$name}");
    }

    /** @return resource */
    private function start()
    {
        $process = proc_open([dirname(__DIR__, 3) . '/agent/bin/launcher'], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->home}/out", 'a'], 2 => ['file', "{$this->home}/out", 'a']], $pipes, null, [
            'BOTFARM_AGENT_HOME' => $this->home, 'PATH' => (string) getenv('PATH'),
        ]);
        self::assertIsResource($process);

        return $process;
    }

    private function launch(): int
    {
        return proc_close($this->start());
    }

    private function out(): string
    {
        return (string) file_get_contents("{$this->home}/out");
    }

    public function testThreeQuickFailuresGoBackToThePreviousRelease(): void
    {
        $this->release(self::GOOD, 'echo "good $1 $BOTFARM_LAUNCHER"');
        $this->release(self::BAD, 'exit 1');
        $this->link('current', self::BAD);
        $this->link('previous', self::GOOD);

        self::assertSame([1, 1], [$this->launch(), $this->launch()]);
        self::assertSame('releases/' . self::BAD, readlink("{$this->home}/current"), 'not yet');
        self::assertSame(1, $this->launch());

        self::assertSame('releases/' . self::GOOD, readlink("{$this->home}/current"));
        self::assertSame(self::BAD . "\n", file_get_contents("{$this->home}/rollback"));
        self::assertFileDoesNotExist("{$this->home}/current.new");
        self::assertDirectoryExists("{$this->home}/releases/" . self::BAD . '/bin');
        self::assertSame(['bin'], array_values(array_diff((array) scandir("{$this->home}/releases/" . self::BAD), ['.', '..'])), 'the link was replaced, not followed');

        self::assertSame(0, $this->launch());
        self::assertStringContainsString("good run 1\n", $this->out());
    }

    public function testAFailingReleaseWithNothingToGoBackToStays(): void
    {
        $this->release(self::BAD, 'exit 1');
        $this->link('current', self::BAD);
        for ($i = 0; $i < 4; $i++) {
            self::assertSame(1, $this->launch());
        }
        $this->link('previous', self::BAD); // after a rollback both name the same one
        for ($i = 0; $i < 4; $i++) {
            self::assertSame(1, $this->launch());
        }
        self::assertSame('releases/' . self::BAD, readlink("{$this->home}/current"));
        self::assertFileDoesNotExist("{$this->home}/rollback");
    }

    public function testExitsThatAreNoFailuresStartTheCountAgain(): void
    {
        foreach ([0, 75, 78] as $code) {
            exec('rm -rf ' . escapeshellarg($this->home) . '/*');
            $this->release(self::GOOD, 'exit 0');
            $this->release(self::BAD, 'exit "$(cat "$BOTFARM_AGENT_HOME/code")"');
            $this->link('current', self::BAD);
            $this->link('previous', self::GOOD);
            foreach ([1, 1, $code, 1, 1] as $exit) {
                file_put_contents("{$this->home}/code", (string) $exit);
                self::assertSame($exit, $this->launch());
            }
            self::assertSame('releases/' . self::BAD, readlink("{$this->home}/current"), "exit {$code}");
        }
    }

    public function testAStopSignalReachesTheAgentAndItsGoodbyeIsWaitedFor(): void
    {
        // launchd signals only the launcher
        $this->release(self::GOOD, "trap 'sleep 0.5; echo goodbye; exit 0' TERM\necho started\nwhile :; do sleep 0.05; done");
        $this->link('current', self::GOOD);
        $process = $this->start();
        for ($i = 0; $i < 100 && !str_contains($this->out(), 'started'); $i++) {
            usleep(50_000);
        }
        proc_terminate($process, SIGTERM);

        self::assertSame(0, proc_close($process));
        self::assertStringContainsString('goodbye', $this->out());
        self::assertFileDoesNotExist("{$this->home}/launcher.failures");
    }

    public function testNoHome(): void
    {
        exec('rm -rf ' . escapeshellarg($this->home));
        $process = proc_open([dirname(__DIR__, 3) . '/agent/bin/launcher'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, ['BOTFARM_AGENT_HOME' => $this->home, 'PATH' => (string) getenv('PATH')]);
        self::assertIsResource($process);
        self::assertSame(78, proc_close($process));
    }

    public function testALinkLeftByAnInterruptedSwitchDoesNotStopTheRollback(): void
    {
        $this->release(self::GOOD, 'exit 0');
        $this->release(self::BAD, 'exit 1');
        $this->link('current', self::BAD);
        $this->link('previous', self::GOOD);
        $this->link('current.new', self::BAD);

        self::assertSame([1, 1, 1], [$this->launch(), $this->launch(), $this->launch()]);
        self::assertSame('releases/' . self::GOOD, readlink("{$this->home}/current"));
        self::assertSame(['bin'], array_values(array_diff((array) scandir("{$this->home}/releases/" . self::BAD), ['.', '..'])));
    }
}
