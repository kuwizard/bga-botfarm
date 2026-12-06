<?php

declare(strict_types=1);

namespace Botfarm\Kit;

/**
 * Builds a structured failure (PLAN.md §4.6) from the exception that ended a game.
 *
 * The game passes what only it knows in `$context`; every key is optional:
 * - `kind`: one of {@see KINDS}; by default `assertion` for a PHPUnit assertion failure, `validate`
 *   when a check id was found in the message, else `exception`;
 * - `moves`: every move so far (the failing one included); gives `move` and `moves_tail`;
 * - `args`: the args the last move was picked from;
 * - `trace`: the last requests' traces;
 * - `text`: the failure text the game writes to its own failure file; by default `(string) $e`;
 * - `game_dir`: where the game's code lives, `modules/php` by default;
 * - `check_pattern`: a regex whose first group is the rule id, {@see DEFAULT_CHECK_PATTERN} by default.
 */
final class FailureReport
{
    public const KINDS = ['exception', 'assertion', 'validate', 'payload', 'timeout', 'stuck'];

    public const DEFAULT_GAME_DIR = 'modules/php';

    public const DEFAULT_CHECK_PATTERN = '/^\[?([A-Z]\d+)\]?/';

    /** Moves kept in `moves_tail`. */
    public const MOVES_TAIL = 20;

    private const CONTEXT_KEYS = ['kind', 'moves', 'args', 'trace', 'text', 'game_dir', 'check_pattern'];

    /** The PHPUnit class names are strings: the kit doesn't depend on PHPUnit. */
    private const ASSERTION_CLASS = 'PHPUnit\Framework\AssertionFailedError';

    /**
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     * @throws KitException
     */
    public static function fromThrowable(\Throwable $e, array $context = []): array
    {
        $unknown = array_diff(array_keys($context), self::CONTEXT_KEYS);
        if ($unknown !== []) {
            throw new KitException('FailureReport: unknown context key(s) ' . implode(', ', $unknown));
        }
        $chain = self::chain($e);
        $check = self::check($chain, self::string($context, 'check_pattern', self::DEFAULT_CHECK_PATTERN));
        $moves = self::list($context, 'moves');

        return [
            'kind' => self::kind($e, $context, $check),
            'class' => $e::class,
            'message' => explode("\n", $e->getMessage(), 2)[0],
            'frame' => self::frame($chain, self::string($context, 'game_dir', self::DEFAULT_GAME_DIR)),
            'check' => $check,
            'move' => $moves === [] ? null : count($moves),
            'moves_tail' => array_map(strval(...), array_slice($moves, -self::MOVES_TAIL)),
            'args' => $context['args'] ?? [],
            'trace' => self::list($context, 'trace'),
            'text' => self::string($context, 'text', (string) $e),
        ];
    }

    /** @return list<\Throwable> the exception, then each one it wraps */
    private static function chain(\Throwable $e): array
    {
        $chain = [];
        for ($next = $e; $next !== null; $next = $next->getPrevious()) {
            $chain[] = $next;
        }

        return $chain;
    }

    /** @param array<string, mixed> $context */
    private static function kind(\Throwable $e, array $context, ?string $check): string
    {
        $kind = $context['kind'] ?? null;
        if ($kind !== null) {
            if (!is_string($kind) || !in_array($kind, self::KINDS, true)) {
                throw new KitException('FailureReport: kind must be one of ' . implode(', ', self::KINDS));
            }

            return $kind;
        }

        return match (true) {
            is_a($e, self::ASSERTION_CLASS) => 'assertion',
            $check !== null => 'validate',
            default => 'exception',
        };
    }

    /**
     * The rule id of the first message in the chain that has one (the outermost first: a wrapper
     * usually repeats the inner message, and the id leads it).
     *
     * @param list<\Throwable> $chain
     * @throws KitException
     */
    private static function check(array $chain, string $pattern): ?string
    {
        foreach ($chain as $e) {
            $found = @preg_match($pattern, $e->getMessage(), $m);
            if ($found === false) {
                throw new KitException("FailureReport: bad check_pattern {$pattern}");
            }
            if ($found === 1 && isset($m[1])) {
                return $m[1];
            }
        }

        return null;
    }

    /**
     * The first frame inside the game's code, as `path-from-the-game-dir:line`: the throw site
     * first, then the trace, outermost exception first. Frames outside it (the harness, PHPUnit,
     * vendor) are skipped. Null when no frame is in the game.
     *
     * @param list<\Throwable> $chain
     */
    private static function frame(array $chain, string $gameDir): ?string
    {
        $marker = '/' . trim($gameDir, '/') . '/';
        foreach ($chain as $e) {
            $frames = [['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()];
            foreach ($frames as $frame) {
                $file = $frame['file'] ?? null;
                if (!is_string($file)) {
                    continue;
                }
                $path = '/' . ltrim(str_replace('\\', '/', $file), '/');
                $at   = strpos($path, $marker);
                if ($at !== false) {
                    return substr($path, $at + 1) . ':' . ($frame['line'] ?? 0);
                }
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $context
     * @return list<mixed>
     */
    private static function list(array $context, string $key): array
    {
        $value = $context[$key] ?? [];
        if (!is_array($value)) {
            throw new KitException("FailureReport: {$key} must be a list");
        }

        return array_values($value);
    }

    /** @param array<string, mixed> $context */
    private static function string(array $context, string $key, string $default): string
    {
        $value = $context[$key] ?? $default;
        if (!is_string($value)) {
            throw new KitException("FailureReport: {$key} must be a string");
        }

        return $value;
    }
}
