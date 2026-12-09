<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workers;

use Botfarm\Agent\Workspace\WorkspaceException;
use Botfarm\Common\Json;

/**
 * How to start a worker, from the `botfarm.json` of the bundle itself (§4.1, §4.2): the lease reply
 * doesn't carry it, and the code being played says it best.
 */
final readonly class WorkerSpec
{
    /**
     * @param non-empty-list<string> $command `bot.worker`
     * @param array<string, string> $env `bot.env`
     */
    public function __construct(public array $command, public array $env, public string $schemaPrefix)
    {
    }

    /** @throws WorkspaceException not retryable */
    public static function fromDir(string $dir): self
    {
        $text = @file_get_contents("{$dir}/botfarm.json");
        try {
            $manifest = $text === false ? [] : Json::decodeObject($text, 'botfarm.json');
        } catch (\JsonException $e) {
            throw new WorkspaceException($e->getMessage(), false);
        }
        $bot = is_array($manifest['bot'] ?? null) ? $manifest['bot'] : [];
        $command = $bot['worker'] ?? null;
        $prefix = $bot['schema_prefix'] ?? null;
        $env = $bot['env'] ?? [];
        if (!is_array($command) || $command === [] || !array_is_list($command) || array_filter($command, is_string(...)) !== $command
            || !is_string($prefix) || !is_array($env) || array_filter($env, is_string(...)) !== $env) {
            throw new WorkspaceException("{$dir}/botfarm.json has no usable bot.worker, bot.schema_prefix and bot.env", false);
        }

        /** @var non-empty-list<string> $command */
        /** @var array<string, string> $env */
        return new self($command, $env, $prefix);
    }
}
