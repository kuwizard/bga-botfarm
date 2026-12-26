-- Migration 008: the scheduler finds a client's latest timed games by index (PLAN.md §4.7).

-- Each lease asks how long every client's latest games took (§4.5). Without an index that reads every result
-- ever stored (458,000 on 2026-12-26), under the write lock. Partial: imported results have no duration.
CREATE INDEX IF NOT EXISTS results_timed ON results(client_id, received_at) WHERE duration_ms IS NOT NULL;
