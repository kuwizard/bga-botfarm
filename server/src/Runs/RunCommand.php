<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

use Botfarm\Server\Store\Record\Run;

/** The `farm run` command that creates a run again: the same games and settings, on the repo's code as it is then. */
final class RunCommand
{
    public static function of(Run $run, string $project): string
    {
        $args = ['bin/farm', 'run', $project, '--seeds', $run->seeds];
        foreach ($run->env as $key => $value) {
            array_push($args, '--env', "{$key}={$value}");
        }
        $options = [
            '--only' => $run->onlyFilter,
            '--clients' => $run->clients === null ? null : implode(',', $run->clients),
            '--priority' => $run->priority === 0 ? null : (string) $run->priority,
            '--weight' => $run->weight === 1.0 ? null : (string) $run->weight,
            '--offline-hours' => $run->offlineHours === null ? null : (string) $run->offlineHours,
            '--note' => $run->note,
        ];
        foreach ($options as $name => $value) {
            if ($value !== null) {
                array_push($args, $name, $value);
            }
        }

        return implode(' ', array_map(self::quote(...), $args));
    }

    /** Quotes only what a shell would read as more than text, so the usual command stays easy to read. */
    private static function quote(string $arg): string
    {
        return preg_match('#^[A-Za-z0-9_./:,=+-]+$#D', $arg) === 1 ? $arg : "'" . str_replace("'", "'\\''", $arg) . "'";
    }
}
