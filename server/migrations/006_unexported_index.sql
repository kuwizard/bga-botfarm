-- Migration 006: the export finds its waiting results by index (PLAN.md §4.7).

-- The ticker looks for results to export every 5 s, once per project, under the write lock. Without an
-- index each look read every result ever stored: 0.19 s a tick with 336,000 of them (2026-12-25), 2 s with
-- ten times as many, near the 5 s another writer waits. Partial, so it holds only what waits: 0.5 ms at both sizes.
-- IF NOT EXISTS: two requests that see the new file at the same moment may both run it.
CREATE INDEX IF NOT EXISTS results_unexported ON results(job_id) WHERE exported_at IS NULL;
