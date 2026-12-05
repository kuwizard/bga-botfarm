<?php

declare(strict_types=1);

namespace Botfarm\Server\Failures;

use Botfarm\Common\Protocol\Failure;

/**
 * A failure's signature (§4.6): `sha1(kind | class | normalize(message) | frame-without-line | check)`.
 * It gives the first grouping into clusters (G1); Pavel merges and splits them by hand (G2).
 */
final class Signature
{
    public static function of(Failure $failure): string
    {
        return sha1(implode('|', [
            $failure->kind->value,
            $failure->class ?? '',
            self::normalize($failure->message),
            $failure->frame === null ? '' : (string) preg_replace('/:\d+$/', '', $failure->frame),
            $failure->check ?? '',
        ]));
    }

    /**
     * Numbers, ids and quoted values become placeholders, so the same bug with another card or
     * player id gets the same signature: `'…'` → `'…'`, `#12` → `#N`, `42` → `N`; then lowercased,
     * with whitespace squeezed.
     */
    public static function normalize(string $message): string
    {
        $message = (string) preg_replace("/(?<!\w)'[^']*'(?!\w)/u", "'…'", $message);
        $message = (string) preg_replace('/#\d+/', '#N', $message);
        $message = (string) preg_replace('/\b\d+\b/', 'N', $message);

        return strtolower(trim((string) preg_replace('/\s+/u', ' ', $message)));
    }
}
