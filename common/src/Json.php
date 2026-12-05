<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * JSON with the flags the farm uses everywhere, and errors that say what was being read.
 *
 * No JSON_PRESERVE_ZERO_FRACTION: the game repos' `runs.jsonl` is written without it
 * (`BotRuns::record`), and the export (C4) must stay byte-identical to it.
 */
final class Json
{
    public const int ENCODE_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    /** @throws \JsonException with `$context` in front of the message */
    public static function encode(mixed $value, string $context = 'value', bool $pretty = false): string
    {
        try {
            return json_encode($value, self::ENCODE_FLAGS | ($pretty ? JSON_PRETTY_PRINT : 0));
        } catch (\JsonException $e) {
            throw new \JsonException("Cannot encode {$context} as JSON: {$e->getMessage()}", $e->getCode(), $e);
        }
    }

    /**
     * Objects become associative arrays.
     *
     * @throws \JsonException with `$context` and the start of the text in the message
     */
    public static function decode(string $json, string $context = 'value'): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            throw new \JsonException(
                "Cannot decode {$context} as JSON: {$e->getMessage()} in " . self::excerpt($json),
                $e->getCode(),
                $e,
            );
        }
    }

    /**
     * A JSON object, as an associative array (`{}` and `[]` both give `[]`).
     *
     * @return array<string, mixed>
     * @throws \JsonException when the text is not JSON or not an object
     */
    public static function decodeObject(string $json, string $context = 'value'): array
    {
        $value = self::decode($json, $context);
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new \JsonException("Expected a JSON object for {$context}, got " . self::excerpt($json));
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    private static function excerpt(string $json): string
    {
        $flat = preg_replace('/\s+/', ' ', $json) ?? $json;

        return '"' . (mb_strlen($flat) > 80 ? mb_substr($flat, 0, 80) . '…' : $flat) . '"';
    }
}
