<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * The farm's log: one JSON line per record, `{time, level, kind, text, context?}`. Use it instead
 * of `error_log()` everywhere.
 *
 * `kind` is a short machine-readable tag (`mysql_restart`, `lease_failed`), the same as a heartbeat
 * event's. Listeners see every record that passes the level: the agent registers one that
 * forwards warnings and errors to the server as heartbeat events (PLAN.md §7.2).
 */
final class Log
{
    /** @var list<\Closure(array{time: string, level: string, kind: string, text: string, context?: array<string, mixed>}): void> */
    private array $listeners = [];

    /** @var resource where a line goes when the file can't be written */
    private $fallback;

    /**
     * @param ?string $file null writes no file, records only reach the listeners
     * @param ?resource $fallback stderr unless a test gives another stream
     */
    public function __construct(
        private readonly ?string $file,
        private readonly Clock $clock,
        private readonly LogLevel $minLevel = LogLevel::Info,
        $fallback = null,
    ) {
        $this->fallback = $fallback ?? self::stderr();
    }

    /**
     * The STDERR constant exists only in the `cli` SAPI: under `php -S` (`cli-server`), where the
     * server runs, using it is a fatal error on every request. php://stderr works in both.
     *
     * @return resource
     */
    private static function stderr()
    {
        $stream = fopen('php://stderr', 'w');

        return $stream !== false ? $stream : throw new \RuntimeException('Cannot open php://stderr');
    }

    /** @param \Closure(array{time: string, level: string, kind: string, text: string, context?: array<string, mixed>}): void $listener */
    public function onRecord(\Closure $listener): void
    {
        $this->listeners[] = $listener;
    }

    /** @param array<string, mixed> $context */
    public function debug(string $kind, string $text, array $context = []): void
    {
        $this->log(LogLevel::Debug, $kind, $text, $context);
    }

    /** @param array<string, mixed> $context */
    public function info(string $kind, string $text, array $context = []): void
    {
        $this->log(LogLevel::Info, $kind, $text, $context);
    }

    /** @param array<string, mixed> $context */
    public function warn(string $kind, string $text, array $context = []): void
    {
        $this->log(LogLevel::Warn, $kind, $text, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $kind, string $text, array $context = []): void
    {
        $this->log(LogLevel::Error, $kind, $text, $context);
    }

    /**
     * A Throwable anywhere in `$context` is written as its class, message and place.
     *
     * @param array<string, mixed> $context
     */
    public function log(LogLevel $level, string $kind, string $text, array $context = []): void
    {
        if (!$level->atLeast($this->minLevel)) {
            return;
        }
        $record = [
            'time' => Time::format($this->clock->now()),
            'level' => $level->value,
            'kind' => $kind,
            'text' => $text,
        ];
        if ($context !== []) {
            $record['context'] = self::plain($context);
        }
        if ($this->file !== null) {
            $this->write($record);
        }
        foreach ($this->listeners as $listener) {
            $listener($record);
        }
    }

    /** @param array<string, mixed> $record */
    private function write(array $record): void
    {
        // A log line must never be lost to a bad byte in a game's output
        $line = json_encode($record, Json::ENCODE_FLAGS | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n";
        $dir = dirname((string) $this->file);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        if (@file_put_contents((string) $this->file, $line, FILE_APPEND | LOCK_EX) === false) {
            // The log itself is broken: stderr is all that is left (the service manager keeps it)
            fwrite($this->fallback, "Cannot write to log {$this->file}: {$line}");
        }
    }

    /**
     * @param array<mixed> $context
     * @return array<mixed>
     */
    private static function plain(array $context): array
    {
        foreach ($context as $key => $value) {
            if ($value instanceof \Throwable) {
                $context[$key] = [
                    'class' => $value::class,
                    'message' => $value->getMessage(),
                    'at' => $value->getFile() . ':' . $value->getLine(),
                ];
            } elseif (is_array($value)) {
                $context[$key] = self::plain($value);
            }
        }

        return $context;
    }
}
