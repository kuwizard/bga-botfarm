<?php

declare(strict_types=1);

namespace Botfarm\Common\Protocol;

/**
 * A game's `entry`: today's `runs.jsonl` line (Nemesis `BotRuns::record`). Opaque to the agent and
 * the server except `seed` and `result` (§4.2), which are checked here.
 */
final class Entry
{
    /**
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     * @throws ProtocolException
     */
    public static function check(array $entry, string $path, KitStatus|ResultStatus $status): array
    {
        Reader::checkInt($entry['seed'] ?? null, "{$path}.seed");
        if (($entry['result'] ?? null) !== $status->value) {
            throw new ProtocolException("{$path}.result: expected \"{$status->value}\" as the status says, got " . Reader::describe($entry['result'] ?? null));
        }

        return $entry;
    }
}
