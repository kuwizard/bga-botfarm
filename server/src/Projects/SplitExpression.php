<?php

declare(strict_types=1);

namespace Botfarm\Server\Projects;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\ProtocolException;

/**
 * The tiny expression language of a manifest's `results.splits` (§4.1):
 * `key.path (==|!=) (null|true|false|number|"string")`, joined by `&&`. The server evaluates it
 * itself, never with PHP's `eval`. This class reads and validates it (C1); the run page (F3)
 * evaluates the parsed conditions against a result's `entry` with {@see matches()}.
 */
final class SplitExpression
{
    private const string CONDITION = '/\G\s*([A-Za-z_][A-Za-z0-9_]*(?:\.[A-Za-z0-9_]+)*)\s*(==|!=)\s*'
        . '(null|true|false|-?\d+(?:\.\d+)?|"(?:[^"\\\\\x00-\x1f]|\\\\["\\\\\/bfnrt]|\\\\u[0-9a-fA-F]{4})*")/A';

    /**
     * @return non-empty-list<array{path: list<string>, op: '=='|'!=', value: null|bool|int|float|string}>
     * @throws ProtocolException saying what is wrong, starting with `$where`
     */
    public static function parse(string $text, string $where): array
    {
        $conditions = [];
        $pos = 0;
        while (true) {
            if (preg_match(self::CONDITION, $text, $m, 0, $pos) !== 1) {
                $rest = trim(substr($text, $pos));
                throw new ProtocolException(
                    "{$where}: expected `key.path == value` or `key.path != value` (value: null, true, false, a number or a \"string\") at "
                    . ($rest === '' ? 'the end' : '"' . mb_substr($rest, 0, 30) . '"') . " in \"{$text}\"",
                );
            }
            $pos += strlen($m[0]);
            /** @var '=='|'!=' $op */
            $op = $m[2];
            $conditions[] = ['path' => explode('.', $m[1]), 'op' => $op, 'value' => self::literal($m[3])];

            if (preg_match('/\G\s*$/A', $text, $_, 0, $pos) === 1) {
                return $conditions;
            }
            if (preg_match('/\G\s*&&/A', $text, $and, 0, $pos) !== 1) {
                throw new ProtocolException("{$where}: expected && between conditions at \"" . mb_substr(trim(substr($text, $pos)), 0, 30) . "\" in \"{$text}\"");
            }
            $pos += strlen($and[0]);
        }
    }

    /**
     * Whether an entry meets every condition. A path that isn't there reads as null, so
     * `branch.index != null` is false for a game with `branch: null`, and for one logged before
     * the game had branches.
     *
     * @param list<array{path: list<string>, op: '=='|'!=', value: null|bool|int|float|string}> $conditions as {@see parse()} gives them
     * @param array<mixed> $entry
     */
    public static function matches(array $conditions, array $entry): bool
    {
        foreach ($conditions as ['path' => $path, 'op' => $op, 'value' => $expected]) {
            $value = $entry;
            foreach ($path as $key) {
                $value = is_array($value) ? ($value[$key] ?? null) : null;
            }
            // JSON has one number type: 1 and 1.0 are the same. Otherwise the types must match
            $isNumbers = (is_int($value) || is_float($value)) && (is_int($expected) || is_float($expected));
            if (($isNumbers ? (float) $value === (float) $expected : $value === $expected) !== ($op === '==')) {
                return false;
            }
        }

        return true;
    }

    private static function literal(string $text): null|bool|int|float|string
    {
        // The pattern only lets JSON's own literals through, so this can't throw
        $value = Json::decode($text, 'a split value');

        return is_scalar($value) ? $value : null;
    }
}
