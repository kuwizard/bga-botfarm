<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\System;

use Botfarm\Agent\Runtime\SystemRuntime;
use Botfarm\Agent\System\LocalSystem;
use Botfarm\Agent\System\ProcessCapture;
use PHPUnit\Framework\TestCase;

/** The real computer, briefly. */
final class SystemTest extends TestCase
{
    public function testFacts(): void
    {
        $system = new LocalSystem();

        self::assertContains($system->family(), ['linux', 'darwin']);
        self::assertNotSame('', $system->arch());
        self::assertNotSame('', $system->hostname());
        self::assertNotNull($system->env('PATH'));
        self::assertNull($system->env('BOTFARM_SURELY_NOT_SET'));
    }

    public function testFiles(): void
    {
        $system = new LocalSystem();

        self::assertStringContainsString('LocalSystem', (string) $system->readFile(__DIR__ . '/../../../agent/src/System/LocalSystem.php'));
        self::assertNull($system->readFile('/nonexistent/file'));
    }

    public function testCommands(): void
    {
        $system = new LocalSystem();

        self::assertSame("hello\n", $system->run(['echo', 'hello']));
        self::assertNull($system->run(['false']));
        self::assertNull($system->run(['/nonexistent/program']));
    }

    public function testALargeOutputIsReadWhole(): void
    {
        $out = (new LocalSystem())->run([PHP_BINARY, '-r', 'echo str_repeat("x", 300000);']);

        self::assertSame(300000, strlen((string) $out));
    }

    public function testABackgroundCommandDoesNotBlock(): void
    {
        $capture = new ProcessCapture([PHP_BINARY, '-r', 'usleep(300000); echo "late";']);

        self::assertFalse($capture->finished());
        self::assertNull($capture->output());
        self::assertSame('late', $this->wait($capture));
    }

    private function wait(ProcessCapture $capture): ?string
    {
        $deadline = microtime(true) + 5;
        while (!$capture->finished() && microtime(true) < $deadline) {
            usleep(10_000);
        }

        return $capture->output();
    }

    public function testAskingAFinishedCommandAgainIsHarmless(): void
    {
        $capture = new ProcessCapture(['echo', 'x']);

        self::assertSame("x\n", $this->wait($capture));
        self::assertTrue($capture->finished());
        self::assertSame("x\n", $capture->output());
    }

    public function testAliveAndPid(): void
    {
        $system = new LocalSystem();

        self::assertTrue($system->alive((int) getmypid()));
        self::assertFalse($system->alive(0));
        self::assertFalse($system->alive(PHP_INT_MAX >> 40));
        self::assertTrue($system->alive(1)); // init/launchd: exists, but belongs to root (EPERM)
        self::assertSame((int) getmypid(), (new SystemRuntime())->pid());
    }

    public function testRuntimeSleepsAndHandlesSignals(): void
    {
        $runtime = new SystemRuntime();
        $stopped = 0;
        $runtime->onStop(function () use (&$stopped): void {
            $stopped++;
        });

        $start = microtime(true);
        $runtime->sleep(0.05);
        self::assertGreaterThanOrEqual(0.04, microtime(true) - $start);

        posix_kill((int) getmypid(), SIGTERM);
        usleep(10_000);
        self::assertSame(1, $stopped);

        posix_kill((int) getmypid(), SIGINT);
        usleep(10_000);
        self::assertSame(2, $stopped);

        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
    }

    public function testFilesAndDirectories(): void
    {
        $system = new LocalSystem();
        $dir = sys_get_temp_dir() . '/botfarm-system-' . bin2hex(random_bytes(4));

        self::assertFalse($system->isDir("{$dir}/a/b"));
        self::assertTrue($system->ensureDir("{$dir}/a/b"));
        self::assertTrue($system->ensureDir("{$dir}/a/b"), 'again is fine');
        self::assertTrue($system->isDir("{$dir}/a/b"));

        file_put_contents("{$dir}/a/tool", '#!/bin/sh');
        self::assertFalse($system->isExecutable("{$dir}/a/tool"));
        chmod("{$dir}/a/tool", 0755);
        self::assertTrue($system->isExecutable("{$dir}/a/tool"));
        self::assertFalse($system->isExecutable("{$dir}/a"), 'a directory is not a program');

        self::assertTrue($system->deleteFile("{$dir}/a/tool"));
        self::assertTrue($system->deleteFile("{$dir}/a/tool"), 'already gone');
        self::assertFileDoesNotExist("{$dir}/a/tool");
        rmdir("{$dir}/a/b");
        rmdir("{$dir}/a");
        rmdir($dir);
    }

    public function testKill(): void
    {
        $system = new LocalSystem();
        $process = proc_open(['sleep', '30'], [], $pipes);
        self::assertIsResource($process);
        $pid = proc_get_status($process)['pid'];

        self::assertTrue($system->kill($pid, SIGTERM));
        proc_close($process);

        self::assertFalse($system->kill(0, SIGTERM));
        self::assertFalse($system->kill(PHP_INT_MAX >> 40, SIGTERM));
    }

    public function testNumbersHaveADecimalPointWhateverTheLocale(): void
    {
        // macOS's ps and sysctl print `0,1` in a Russian or German one; names stay UTF-8 (LC_CTYPE), for tar
        $before = ['LC_ALL' => getenv('LC_ALL'), 'LC_NUMERIC' => getenv('LC_NUMERIC')];
        $show = ['sh', '-c', 'echo "[$LC_ALL] [$LC_NUMERIC] [$LC_CTYPE]"'];
        try {
            putenv('LC_ALL=ru_RU.UTF-8');
            self::assertSame("[] [C] [ru_RU.UTF-8]\n", (new LocalSystem())->run($show));
            putenv('LC_ALL');
            putenv('LC_NUMERIC=de_DE.UTF-8');
            self::assertStringStartsWith('[] [C] ', (new LocalSystem())->run($show));
        } finally {
            foreach ($before as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }
}
