<?php

declare(strict_types=1);

namespace Botfarm\Tests\Integration;

use PHPUnit\Framework\TestCase;

/** `bin/botfarm-agent` as a process: the autoload path and the real streams (the unit tests drive AgentCli directly). */
final class AgentScriptTest extends TestCase
{
    /** @return array{int, string, string} exit code, stdout, stderr */
    private function script(string ...$args): array
    {
        $root = dirname(__DIR__, 2);
        $home = sys_get_temp_dir() . '/botfarm-agent-script-' . bin2hex(random_bytes(4));
        $env = ['BOTFARM_AGENT_HOME' => $home, 'PATH' => (string) getenv('PATH'), 'XDEBUG_MODE' => 'off'];
        $process = proc_open([PHP_BINARY, "{$root}/agent/bin/botfarm-agent", ...array_values($args)], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, $env);
        self::assertIsResource($process);
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $out, $err];
    }

    public function testHelp(): void
    {
        [$code, $out] = $this->script('help');

        self::assertSame(0, $code);
        self::assertStringContainsString('Usage: botfarm-agent', $out);
    }

    public function testStatusBeforeEnrolling(): void
    {
        [$code, , $err] = $this->script('status');

        self::assertSame(1, $code);
        self::assertStringContainsString('Not enrolled', $err);
    }
}
