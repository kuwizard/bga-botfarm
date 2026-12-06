<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\System\Capture;
use Botfarm\Agent\System\System;

/** A computer made of text: files and command outputs the test sets. */
final class FakeSystem implements System
{
    public string $family = 'linux';
    public string $arch = 'x86_64';
    public string $hostname = 'attic';
    /** @var array<string, string> */
    public array $env = [];
    /** @var array<string, string> */
    public array $files = [];
    /** @var array<string, string> command line (joined by a space) → stdout; a missing one fails */
    public array $commands = [];
    /** @var list<int> */
    public array $alive = [];
    /** @var list<string> every command run or started */
    public array $ran = [];
    /** @var list<FakeCapture> */
    public array $captures = [];
    /** @var list<string> */
    public array $dirs = [];
    /** @var list<string> */
    public array $executables = [];
    /** @var list<string> */
    public array $deleted = [];
    /** @var list<array{int, int}> pid, signal */
    public array $killed = [];
    /** @var list<string> */
    public array $created = [];
    /** @var (\Closure(string): (array{0: ?string}|null))|null sees each command line first; an array answers it, null lets `commands` do */
    public ?\Closure $handler = null;
    public bool $ensureDirFails = false;

    public function family(): string
    {
        return $this->family;
    }

    public function arch(): string
    {
        return $this->arch;
    }

    public function hostname(): string
    {
        return $this->hostname;
    }

    public function env(string $name): ?string
    {
        return $this->env[$name] ?? null;
    }

    public function readFile(string $path): ?string
    {
        return $this->files[$path] ?? null;
    }

    public function run(array $command): ?string
    {
        $line = implode(' ', $command);
        $this->ran[] = $line;
        $answer = $this->handler === null ? null : ($this->handler)($line);
        if ($answer !== null) {
            return $answer[0];
        }

        return $this->commands[$line] ?? null;
    }

    public function start(array $command): Capture
    {
        $line = implode(' ', $command);
        $this->ran[] = $line;

        return $this->captures[] = new FakeCapture($this->commands[$line] ?? null);
    }

    public function alive(int $pid): bool
    {
        return in_array($pid, $this->alive, true);
    }

    public function kill(int $pid, int $signal): bool
    {
        $this->killed[] = [$pid, $signal];

        return true;
    }

    public function isDir(string $path): bool
    {
        return in_array($path, $this->dirs, true);
    }

    public function isExecutable(string $path): bool
    {
        return in_array($path, $this->executables, true);
    }

    public function ensureDir(string $path): bool
    {
        if ($this->ensureDirFails) {
            return false;
        }
        $this->created[] = $path;
        $this->dirs[] = $path;

        return true;
    }

    public function deleteFile(string $path): bool
    {
        $this->deleted[] = $path;
        unset($this->files[$path]);

        return true;
    }

    public static function fixture(string $path): string
    {
        return (string) file_get_contents(__DIR__ . '/fixtures/' . $path);
    }

    /** The Linux laptop of the fixtures. */
    public static function linux(): self
    {
        $s = new self();
        $s->env = ['HOME' => '/home/p'];
        $s->files = [
            '/proc/meminfo' => self::fixture('linux/meminfo.txt'),
            '/proc/stat' => self::fixture('linux/stat.txt'),
            '/proc/loadavg' => self::fixture('linux/loadavg.txt'),
            '/proc/cpuinfo' => self::fixture('linux/cpuinfo.txt'),
            '/proc/version' => self::fixture('linux/version.txt'),
        ];
        $s->commands = ['df -Pk /' => self::fixture('linux/df.txt')];

        return $s;
    }

    /** The Mac of the fixtures. */
    public static function mac(): self
    {
        $s = new self();
        $s->family = 'darwin';
        $s->arch = 'arm64';
        $s->hostname = 'mac';
        $s->env = ['HOME' => '/Users/p'];
        $s->commands = [
            'sysctl -n hw.memsize' => self::fixture('mac/memsize.txt'),
            'sysctl -n hw.ncpu' => "10\n",
            'sysctl -n hw.physicalcpu' => "10\n",
            'vm_stat' => self::fixture('mac/vm_stat.txt'),
            'sysctl -n vm.swapusage' => self::fixture('mac/swapusage.txt'),
            'sysctl -n vm.loadavg' => self::fixture('mac/loadavg.txt'),
            'ps -A -o %cpu=' => self::fixture('mac/ps_cpu.txt'),
            'df -Pk /' => self::fixture('mac/df.txt'),
        ];

        return $s;
    }
}
