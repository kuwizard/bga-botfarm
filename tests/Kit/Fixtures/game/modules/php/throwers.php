<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit\Fixtures\Game;

/**
 * Code that sits under a `modules/php` directory, as a game's does: the failure report finds its
 * frames by path. Required by the test, not autoloaded.
 */
final class Throwers
{
    public static function throwHere(string $message): never
    {
        throw new \LogicException($message); // line 15
    }

    /** Throws from the harness's side, with this game frame in the trace. */
    public static function callBack(callable $harness): void
    {
        $harness(); // line 21
    }

    public static function wrap(): never
    {
        try {
            self::throwHere('[B2] inner rule broke');
        } catch (\LogicException $e) {
            throw new \RuntimeException('request failed', 0, $e);
        }
    }
}
