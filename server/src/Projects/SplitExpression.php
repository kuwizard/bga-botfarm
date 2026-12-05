<?php

declare(strict_types=1);

namespace Botfarm\Server\Projects;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\ProtocolException;

/**
 * The tiny expression language of a manifest's `results.splits` (§4.1):
 * `key.path (==|!=) (null|true|false|number|"string")`, joined by `&&`. The server evaluates it
 * itself, never with PHP's `eval`. This class reads and validates it (C1); the run page (F3)
 * evaluates the parsed conditions against a result's `entry`.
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

    private static function literal(string $text): null|bool|int|float|string
    {
        // The pattern only lets JSON's own literals through, so this can't throw
        $value = Json::decode($text, 'a split value');

        return is_scalar($value) ? $value : null;
    }
}
