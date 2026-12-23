<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/**
 * `clusters.status` (§4.7): `new → investigating → fix-pending → fixed`, and beside that way `regressed`, `wontfix`
 * and `flaky`. `Failures\Clusterer` sets `new` and `regressed`; the rest is triage by hand (`Failures\Triage`).
 */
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
