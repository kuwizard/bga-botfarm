<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * The Botfarm version: sent by agents as `X-Botfarm-Agent` (PROTOCOL.md §4.3) and compared with
 * the server's target version for self-update (PLAN.md §7.7).
 */
final class Version
{
    public const string CURRENT = '0.1.0';
}
