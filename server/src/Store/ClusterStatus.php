<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/** `clusters.status` (§4.7). G1 only sets `new` and `regressed`; the rest is triage (G2). */
enum ClusterStatus: string
{
    case New = 'new';
    case Investigating = 'investigating';
    case FixPending = 'fix-pending';
    case Fixed = 'fixed';
    case Regressed = 'regressed';
    case Wontfix = 'wontfix';
    case Flaky = 'flaky';
}
