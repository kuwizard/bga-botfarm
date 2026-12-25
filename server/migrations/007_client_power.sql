-- Migration 007 (H7): what decides when a client switches itself off (PLAN.md §4.7, §9.3).

-- A table of its own, not columns of `clients`: two requests that see the new file at the same moment may both
-- run it, and adding a column twice is an error.
CREATE TABLE IF NOT EXISTS client_power (
    client_id  INTEGER PRIMARY KEY REFERENCES clients,
    on_since   TEXT,  -- its last start, or waking up
    idle_since TEXT,  -- since when it has had nothing to do; null while it has
    came_back  TEXT NOT NULL DEFAULT '' -- how it has been off and come back by its clock: '', 'off', 'sleep' or 'off,sleep'
);
