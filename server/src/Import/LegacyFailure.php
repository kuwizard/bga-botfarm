<?php

declare(strict_types=1);

namespace Botfarm\Server\Import;

use Botfarm\Common\Protocol\Failure;
use Botfarm\Common\Protocol\FailureKind;

/**
 * A structured failure (§4.6) read back from what `BotRuns::record` kept: the log line's `failure`
 * (the text's first line) and the failure file. The kit (D2) builds the real thing from the failing
 * test; this is the best that survives in the files, so it only recognises what Nemesis's log
 * shows. It must come out as the kit makes it (kind, frame), or a bug's old failures and its new ones
 * would be two clusters.
 *
 * The first line is `<n> players <variant>, seed <s>, move <m>: <what>`; `<what>` is
 * - `Validate after <action>` (Trickerion: `Validate/Rules/Undo after <action>`): a `validate` failure, its rule id (`C2`) read from the text;
 * - `Payloads …`: a `payload` failure;
 * - `<Class>: <message> in <file>:<line>`: an `exception`; its frame is the first one inside the game's
 *   code, from there or from the text's stack trace, null when it never was in the game;
 * - `the game never ends`, `stuck on Impossible`: `stuck`;
 * - anything else: an `assertion` with no class (a harness check, like "no notification and no
 *   state change").
 */
final class LegacyFailure
{
    /** Where the game's code is: the kit's `FailureReport::DEFAULT_GAME_DIR`. */
    private const string GAME_DIR = '/modules/php/';

    /** `'C2: …'` as Nemesis writes a broken rule; `E8.4.3`, `E4.7b`, `6` and `CP` as Robinson does, `PR2` as Trickerion does. */
    private const string RULE_ID = "/['\"]([A-Z]{1,2}|[A-Z]{0,2}\\d+(?:\\.\\d+)*[a-z]?): /";

    /**
     * @param string $firstLine the log line's `failure`
     * @param string $text the failure file's text, or the first line when the file is gone
     */
    public static function parse(string $firstLine, string $text): Failure
    {
        $move = null;
        $what = $firstLine;
        if (preg_match('/^.*?, move (\d+): (.*)$/Ds', $firstLine, $m) === 1) {
            $move = (int) $m[1];
            $what = $m[2];
        }

        $kind = FailureKind::Assertion;
        $class = null;
        $message = $what;
        $frame = null;
        $check = null;
        if (str_starts_with($what, 'Validate')) {
            $kind = FailureKind::Validate;
            $check = preg_match(self::RULE_ID, $text, $c) === 1 ? $c[1] : null;
        } elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_\\\\]*): (.*?)(?: in (\/\S+?):(\d+))?$/Ds', $what, $m) === 1 && preg_match('/(?:exception|error)$/iD', $m[1]) === 1) {
            $kind = FailureKind::Exception;
            $class = $m[1];
            $message = $m[2];
            $frame = self::frame(isset($m[4]) ? "{$m[3]}:{$m[4]}" : '', $text);
        } elseif (str_starts_with($what, 'Payloads ')) {
            $kind = FailureKind::Payload;
        } elseif (str_starts_with($what, 'the game never ends') || str_contains($what, 'stuck on Impossible')) {
            $kind = FailureKind::Stuck;
        }

        return new Failure($kind, $class, $message, $frame, $check, $move, [], null, [], $text);
    }

    /** `/Users/p/BGA/bga-nemesisretaliation/modules/php/A.php:7` → `modules/php/A.php:7`; the throw site first, then the trace. */
    private static function frame(string $thrownAt, string $text): ?string
    {
        preg_match_all('/^#\d+ (\/.+?)\((\d+)\): /m', $text, $trace, PREG_SET_ORDER);
        foreach ([$thrownAt, ...array_map(static fn(array $m): string => "{$m[1]}:{$m[2]}", $trace)] as $frame) {
            $at = strpos($frame, self::GAME_DIR);
            if ($at !== false) {
                return substr($frame, $at + 1);
            }
        }

        return null;
    }
}
