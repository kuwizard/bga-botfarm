-- Migration 004 (G4): a job can have its own environment (PLAN.md §4.7).

-- A replay run plays failures of many runs, and Nemesis needs BOT_BRANCH=1 for some of them and
-- BOT_BRANCH=0 BOT_CANT_LOSE=1 for others. NULL is every other job: its environment is the run's.
ALTER TABLE jobs ADD COLUMN env TEXT;
