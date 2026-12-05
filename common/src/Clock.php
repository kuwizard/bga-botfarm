<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * Every time read in the server and the agent goes through a Clock, so tests can freeze and move
 * time ({@see FrozenClock}). Times are UTC; {@see Time} formats them for the wire and the DB.
 */
interface Clock
{
    public function now(): \DateTimeImmutable;
}
