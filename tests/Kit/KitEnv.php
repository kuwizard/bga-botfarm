<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit;

use Botfarm\Kit\FarmResults;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;

/** Environment and temp files for the kit's tests, put back after each test. */
trait KitEnv
{
    /** @var array<string, string|false> */
    private array $savedEnv = [];

    private ?string $tmp = null;

    #[Before]
    protected function cleanFarmEnv(): void
    {
        foreach (['BOTFARM_JOBS', 'BOTFARM_RESULTS', 'BOT_SEEDS'] as $name) {
            $this->env($name, null);
        }
        FarmResults::forget();
    }

    #[After]
    protected function restoreFarmEnv(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
        $this->savedEnv = [];
        FarmResults::forget();
        if ($this->tmp !== null) {
            $this->removeTree($this->tmp);
            $this->tmp = null;
        }
    }

    private function removeTree(string $dir): void
    {
        foreach (array_diff(scandir($dir) === false ? [] : scandir($dir), [".", ".."]) as $name) {
            if ($name === '.' || $name === '..') {
                continue;
            }
            if (is_dir("{$dir}/{$name}")) {
                $this->removeTree("{$dir}/{$name}");
            } else {
                unlink("{$dir}/{$name}");
            }
        }
        rmdir($dir);
    }

    private function env(string $name, ?string $value): void
    {
        $this->savedEnv[$name] ??= getenv($name);
        putenv($value === null ? $name : "{$name}={$value}");
    }

    private function dir(): string
    {
        if ($this->tmp === null) {
            $this->tmp = sys_get_temp_dir() . '/botfarm-kit-' . bin2hex(random_bytes(4));
            mkdir($this->tmp);
        }

        return $this->tmp;
    }

    /** @param list<string> $lines */
    private function jobsFile(array $lines): string
    {
        $file = $this->dir() . '/jobs-' . bin2hex(random_bytes(3)) . '.jsonl';
        file_put_contents($file, implode("\n", $lines) . "\n");

        return $file;
    }
}
