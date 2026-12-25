<?php

declare(strict_types=1);

namespace Botfarm\Tests\Integration;

use PHPUnit\Framework\TestCase;

/**
 * `botfarm-power`, the script that `install.sh` writes for root (§9.3, H6), run for real. Only its three fixed
 * places (`/sys`, `/proc`, PATH) are moved to the test's directory, where rtcwake and journalctl are stubs.
 */
final class PowerScriptTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/botfarm-power-script-' . bin2hex(random_bytes(4));
        mkdir("{$this->dir}/bin", 0700, true);
        $installer = (string) file_get_contents(dirname(__DIR__, 2) . '/agent/install/install.sh');
        self::assertSame(1, preg_match("/<<'POWER'\n(.*?)^POWER$/ms", $installer, $script));
        $moved = str_replace(
            ['PATH=/usr/sbin', '/sys/class/rtc/rtc0', '/proc/uptime'],
            ["PATH={$this->dir}/bin:/usr/sbin", $this->dir, "{$this->dir}/uptime"],
            $script[1] ?? '',
            $count,
        );
        self::assertSame(3, $count);
        $this->file('power', $moved);
        $this->file('uptime', "3600.55 1.00\n");
        $this->file('since_epoch', (string) time());
        $this->file('wakealarm', '');
        $this->bootedAt(time() - 3600);
        // Sets the alarm as the real one does, and notes how it was called
        $this->file('bin/rtcwake', "#!/bin/sh\necho \"\$*\" >>'{$this->dir}/calls'\necho \"\$4\" >'{$this->dir}/wakealarm'\n");
    }

    protected function tearDown(): void
    {
        foreach ([...(array) glob("{$this->dir}/bin/*"), ...(array) glob("{$this->dir}/*")] as $file) {
            is_file((string) $file) && unlink((string) $file);
        }
        rmdir("{$this->dir}/bin");
        rmdir($this->dir);
    }

    private function file(string $name, string $text): void
    {
        file_put_contents("{$this->dir}/{$name}", $text);
        chmod("{$this->dir}/{$name}", 0755);
    }

    private function bootedAt(int $time): void
    {
        $this->file('bin/journalctl', "#!/bin/sh\necho 'Linux version 7'\necho 'rtc_cmos PNP0B00:00: setting system clock to 2026-12-25T08:00:44 UTC ({$time})'\n");
    }

    private function run_(string ...$args): string
    {
        $process = proc_open(['/bin/bash', "{$this->dir}/power", ...array_values($args)], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $out = trim((string) stream_get_contents($pipes[1]));
        self::assertSame(0, proc_close($process));

        return $out;
    }

    private function calls(): string
    {
        return (string) @file_get_contents("{$this->dir}/calls");
    }

    public function testSetOffAndSleep(): void
    {
        $at = (string) (time() + 3600);
        self::assertSame('ok', $this->run_('check'));
        self::assertSame('', $this->calls());
        self::assertSame('ok', $this->run_('set', $at));
        self::assertSame("-m no -t {$at}\n", $this->calls());
        self::assertSame(['ok', 'ok'], [$this->run_('off', $at), $this->run_('sleep', $at)]);
        self::assertSame("-m no -t {$at}\n-m no -t {$at}\n-m off -t {$at}\n-m no -t {$at}\n-m mem -t {$at}\n", $this->calls());
    }

    public function testATimeItDoesNotTake(): void
    {
        foreach (['', '12', '$(reboot)', "1\n2", '-1'] as $bad) {
            self::assertSame('a time is needed, in seconds since 1970', $this->run_('off', $bad));
        }
        foreach ([time() - 5, time() + 60, time() + 31 * 86400] as $bad) {
            self::assertSame('the time must be 2 minutes to 30 days from now', $this->run_('off', (string) $bad));
        }
        self::assertSame('check, set, off or sleep', $this->run_('reboot'));
        self::assertSame('check, set, off or sleep', $this->run_());
        self::assertSame('', $this->calls());
    }

    public function testAClockThatCannotBeTrusted(): void
    {
        $this->bootedAt(1420070400); // 2015, as `msi` after it was taken apart
        self::assertStringContainsString('was wrong at the last start', $this->run_('check'));
        $this->bootedAt(time() - 7200);
        self::assertStringContainsString('was wrong at the last start', $this->run_('set', (string) (time() + 3600)));
        $this->file('bin/journalctl', "#!/bin/sh\nexit 1\n");
        self::assertSame('ok', $this->run_('check'), 'a journal without that line proves nothing');

        $this->file('since_epoch', (string) (time() - 3600));
        self::assertStringContainsString('its built-in clock is wrong', $this->run_('check'));
        unlink("{$this->dir}/since_epoch");
        self::assertSame('this computer has no clock that can start it', $this->run_('check'));
        self::assertSame('', $this->calls());
    }

    public function testRtcwakeFailsOrTheAlarmIsNotKept(): void
    {
        $at = (string) (time() + 3600);
        $this->file('bin/rtcwake', "#!/bin/sh\necho 'assuming UTC'\necho 'set rtc wake alarm failed' >&2\nexit 1\n");
        self::assertSame('rtcwake: set rtc wake alarm failed', $this->run_('off', $at));
        $this->file('bin/rtcwake', "#!/bin/sh\nexit 0\n");
        self::assertSame('the clock did not keep the time it was given', $this->run_('off', $at));
    }
}
