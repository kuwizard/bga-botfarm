<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * The Botfarm version: sent by agents as `X-Botfarm-Agent` (PROTOCOL.md §4.3) and compared with
 * the server's target version for self-update (PLAN.md §7.7).
 *
 * This number is a checkout's. `farm agent publish` writes the release's own version, a code id,
 * over it in the copy it packs.
 */
final class Version
{
    public const string CURRENT = '0.1.0';
}
