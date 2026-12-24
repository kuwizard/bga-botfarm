-- Migration 005 (J5d): `farm project remove` (PLAN.md §4.7).

-- Deleting a failure makes SQLite look for results that point at it. Without an index that reads every
-- result, for each failure: 6 s for Robinson's 487 (2026-12-24), longer than another writer waits. With it, 0.4 s.
CREATE INDEX results_failure ON results(failure_id) WHERE failure_id IS NOT NULL;
