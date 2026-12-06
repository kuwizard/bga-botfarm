<?php

declare(strict_types=1);

namespace Botfarm\Agent\Config;

use Botfarm\Common\Json;

/**
 * `status.json`: what `botfarm-agent status` prints, rewritten after every heartbeat. A second
 * process can read it without asking the running one (PLAN.md §7.2 `status` prints the local state).
 *
 * @phpstan-type Status array{pid: int, version: string, started_at: string, state: string, last_heartbeat_at: ?string, last_ok_at: ?string, last_error: ?string, settings: ?array<string, mixed>, metrics: ?array<string, mixed>, unreadable: list<string>}
 */
final readonly class StatusFile
{
    public function __construct(private string $file)
    {
    }

    /** @param Status $status */
    public function write(array $status): void
    {
        $dir = dirname($this->file);
        if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new \RuntimeException("Cannot create {$dir}"); // @codeCoverageIgnore
        }
        // Renamed into place: `status` never reads half a file
        $tmp = "{$this->file}.tmp";
        file_put_contents($tmp, Json::encode($status, 'status.json', pretty: true) . "\n");
        rename($tmp, $this->file);
    }

    /** @return array<string, mixed>|null null when the agent never ran, or the file is damaged */
    public function read(): ?array
    {
        $text = @file_get_contents($this->file);
        if ($text === false) {
            return null;
        }
        try {
            return Json::decodeObject($text, $this->file);
        } catch (\JsonException) {
            return null;
        }
    }
}
