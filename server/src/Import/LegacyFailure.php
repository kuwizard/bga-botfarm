<?php

declare(strict_types=1);

namespace Botfarm\Server\Import;

use Botfarm\Common\Protocol\Failure;
use Botfarm\Common\Protocol\FailureKind;

/**
 * A structured failure (§4.6) read back from what `BotRuns::record` kept: the log line's `failure`
 * (the text's first line) and the failure file. The kit (D2) builds the real thing from the failing
 * test; this is the best that survives in the files, so it only recognises what Nemesis's log
 * shows, and the full text is stored whole for G1 to read again.
 *
 * The first line is `<n> players <variant>, seed <s>, move <m>: <what>`; `<what>` is
 * - `Validate after <action>`: a `validate` failure, its rule id (`C2`) read from the text;
 * - `<Class>: <message> in <file>:<line>`: an `exception`, the file made relative to the repo;
 * - `the game never ends`: `stuck`;
 * - anything else: an `assertion` with no class (a harness check, like "no notification and no
 *   state change").
 */
final class LegacyFailure
{
    /**
     * @param string $firstLine the log line's `failure`
     * @param string $text the failure file's text, or the first line when the file is gone
     * @param string $repoName the repo's directory name, to make paths in the text relative
     */
    public static function parse(string $firstLine, string $text, string $repoName): Failure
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
            $check = preg_match("/['\"]([A-Z]\\d+): /", $text, $c) === 1 ? $c[1] : null;
        } elseif (preg_match('/^([A-Za-z_][A-Za-z0-9_\\\\]*): (.*?)(?: in (\/\S+?):(\d+))?$/Ds', $what, $m) === 1 && preg_match('/(?:exception|error)$/iD', $m[1]) === 1) {
            $kind = FailureKind::Exception;
            $class = $m[1];
            $message = $m[2];
            $frame = isset($m[4]) ? self::relative($m[3], $repoName) . ":{$m[4]}" : null;
        } elseif ($what === 'the game never ends') {
            $kind = FailureKind::Stuck;
        }

        return new Failure($kind, $class, $message, $frame, $check, $move, [], null, [], $text);
    }

    /** `/Users/p/BGA/bga-nemesisretaliation/modules/A.php` → `modules/A.php`; as it is when the repo isn't in it. */
    private static function relative(string $path, string $repoName): string
    {
        $at = strpos($path, "/{$repoName}/");

        return $at === false ? $path : substr($path, $at + strlen($repoName) + 2);
    }
}
