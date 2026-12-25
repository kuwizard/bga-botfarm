<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

use Botfarm\Common\Protocol\Failure;

/**
 * A failure's signature (§4.6): `sha1(kind | class | normalize(message) | frame-without-line | check)`.
 * It gives the first grouping into clusters ({@see Clusterer}); Pavel merges and splits them by hand (G2).
 *
 * After a change here, `farm failures recluster <project>` brings the stored failures up to date.
 */
final class Signature
{
    /** §4.4's cluster of games that weren't the same game when played again: not a hash, there is one per project. */
    public const string NONDETERMINISM = 'nondeterminism';

    public static function of(Failure $failure): string
    {
        return self::ofFields($failure->kind->value, $failure->class, $failure->message, $failure->frame, $failure->check);
    }

    /** The same from the columns of `failures`. */
    public static function ofFields(?string $kind, ?string $class, ?string $message, ?string $frame, ?string $check): string
    {
        if ($kind === self::NONDETERMINISM) {
            return self::NONDETERMINISM;
        }

        return sha1(implode('|', [$kind ?? '', self::gameClass($class) ?? '', self::normalize($message ?? ''), self::file($frame) ?? '', $check ?? '']));
    }

    /** A cluster's title: `class: normalized message @ frame`, with the kind and the rule id when there is no class. */
    public static function title(?string $kind, ?string $class, ?string $message, ?string $frame, ?string $check): string
    {
        if ($kind === self::NONDETERMINISM) {
            return self::NONDETERMINISM;
        }
        $lead = (self::gameClass($class) ?? $kind ?? 'failure') . ($check === null ? '' : " {$check}");
        $message = self::normalize($message ?? '');
        $file = self::file($frame);

        return $lead . ($message === '' ? '' : ": {$message}") . ($file === null ? '' : " @ {$file}");
    }

    /**
     * Numbers, ids and quoted values become placeholders, so the same bug with another card or
     * player id gets the same signature: `'…'` → `'…'`, `#12` → `#N`, `42` → `N`; then lowercased,
     * with whitespace squeezed.
     *
     * `Validate after actConfirmTurn` → `validate after …`: the harness checks the whole table after
     * every request, so which one came first after the table broke says nothing about the bug (Nemesis's
     * cluster A was found after two different ones, B after three). The rule id tells them apart.
     * Trickerion's names the checks that ran with it (`Validate/Rules/Undo after …`), more of them over time: the same to all.
     */
    public static function normalize(string $message): string
    {
        $message = (string) preg_replace("/(?<!\w)'[^']*'(?!\w)/u", "'…'", $message);
        $message = (string) preg_replace('/^(Validate|Payloads)(?:\/\w+)* after \w+/', '$1 after …', $message);
        $message = (string) preg_replace('/#\d+/', '#N', $message);
        $message = (string) preg_replace('/\b\d+\b/', 'N', $message);

        return strtolower(trim((string) preg_replace('/\s+/u', ' ', $message)));
    }

    /** PHPUnit's own classes only say that an assertion failed, which the kind says, and an imported failure has none. */
    private static function gameClass(?string $class): ?string
    {
        return $class === null || str_starts_with($class, 'PHPUnit\\') ? null : $class;
    }

    /** The frame without its line, which moves with every edit above it. */
    private static function file(?string $frame): ?string
    {
        return $frame === null ? null : (string) preg_replace('/:\d+$/', '', $frame);
    }
}
