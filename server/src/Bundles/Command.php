<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

/** Runs `git` and `tar` for the bundler: an argv list (never a shell string), with the output captured. */
final class Command
{
    /**
     * @param list<string> $argv
     * @param array<string, string> $env added to this process's environment
     * @return string stdout, without the trailing newline
     * @throws BundleException when the command can't start or exits non-zero; the message has its stderr
     */
    public static function run(array $argv, ?string $cwd = null, array $env = []): string
    {
        // A command that isn't there is a false return plus a warning: the exception is the report
        $process = @proc_open(
            $argv,
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
            $env === [] ? null : [...self::environment(), ...$env],
        );
        if (!is_resource($process)) {
            throw new BundleException('Cannot start ' . implode(' ', $argv));
        }
        // stderr is drained after stdout: both are small for these commands (git archive and tar write to a file)
        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);
        if ($status !== 0) {
            throw new BundleException(implode(' ', array_slice($argv, 0, 3)) . " failed (exit {$status}): " . trim($err));
        }

        return rtrim($out, "\n");
    }

    /** @return array<string, string> */
    private static function environment(): array
    {
        return array_filter(getenv(), is_string(...));
    }
}
