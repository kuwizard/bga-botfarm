<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

use Botfarm\Server\Runs\RunCommand;

/**
 * The command that plays one failed game again on this Mac, from the manifest's `replay` template (§4.1):
 * `BOT_SEEDS={seed} {env} composer bot -- --filter '{name}'`.
 *
 * `{name}` stands inside single quotes in the template, so a quote in the name is escaped for there. With no
 * environment, the space after `{env}` goes too.
 */
final class ReplayCommand
{
    /** @param array<string, mixed> $env the run's, when the game failed */
    public static function of(string $template, int $seed, string $name, array $env): string
    {
        $set = [];
        foreach ($env as $key => $value) {
            $set[] = $key . '=' . RunCommand::quote(is_scalar($value) ? (string) $value : '');
        }

        return strtr($set === [] ? str_replace('{env} ', '', $template) : $template, [
            '{seed}' => (string) $seed,
            '{env}' => implode(' ', $set),
            '{name}' => str_replace("'", "'\\''", $name),
        ]);
    }
}
