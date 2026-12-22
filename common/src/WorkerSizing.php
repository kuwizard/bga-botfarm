<?php

declare(strict_types=1);

namespace Botfarm\Common;

/**
 * How many workers a computer gets when `max_workers` is null (PLAN.md §7.2 E5, "sizing at start"). The
 * agent sizes itself with it, and the client page shows the same number (§8 F4).
 */
final class WorkerSizing
{
    /** Left for the system and the agent itself */
    public const int RESERVE_MB = 1024;
    /** The agent's MySQL buffer pool; no setting changes it (§7.2 E2) */
    public const int MYSQL_BUFFER_MB = 1024;

    /** @param int $workerBudgetMb the largest of the allowed projects' `worker_budget_mb` */
    public static function auto(int $threads, int $memTotalMb, int $workerBudgetMb, int $mysqlBufferMb = self::MYSQL_BUFFER_MB): int
    {
        if ($workerBudgetMb < 1) {
            throw new \InvalidArgumentException("A worker's memory budget must be positive, got {$workerBudgetMb}");
        }

        return min(2 * $threads, max(0, intdiv($memTotalMb - $mysqlBufferMb - self::RESERVE_MB, $workerBudgetMb)));
    }
}
