-- Migration 002 (F1): what `GET /api/ui/state` needs (PLAN.md §8).

-- `ui.changes` goes up on every write the overview shows, whoever makes it (an agent's request, the
-- ticker, `farm`), and is part of the state's ETag. Triggers, not PHP, so that no writer can forget it.
-- Left out, because another write in the same transaction already counts: `results` and `metrics`
-- (a job's state, a client's heartbeat), new `jobs` (their run). A lease being extended shows nowhere.
INSERT INTO server_meta (key, value) VALUES ('ui.changes', '0');

CREATE TRIGGER ui_runs_insert     AFTER INSERT ON runs     BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_runs_update     AFTER UPDATE ON runs     BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_jobs_update     AFTER UPDATE OF state ON jobs WHEN OLD.state <> NEW.state
                                                           BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_clients_insert  AFTER INSERT ON clients  BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_clients_update  AFTER UPDATE ON clients  BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_events_insert   AFTER INSERT ON events   BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_projects_insert AFTER INSERT ON projects BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_projects_update AFTER UPDATE ON projects BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_clusters_insert AFTER INSERT ON clusters BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;
CREATE TRIGGER ui_clusters_update AFTER UPDATE ON clusters BEGIN UPDATE server_meta SET value = value + 1 WHERE key = 'ui.changes'; END;

-- The rate over 10 min and the games done today, without reading every result ever stored
CREATE INDEX results_received ON results(received_at);
-- A client's last event
CREATE INDEX events_client    ON events(client_id, id);
