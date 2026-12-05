-- Migration 001: the tables of PLAN.md §4.7 / PROTOCOL.md, verbatim. Later changes go in new
-- migrations, never here. The Migrator records it in server_meta as 'migration.001_init'.

CREATE TABLE projects   (id INTEGER PRIMARY KEY, name TEXT UNIQUE NOT NULL, title TEXT, repo_path TEXT NOT NULL,
                         manifest TEXT NOT NULL /* json */, added_at TEXT NOT NULL);
CREATE TABLE codes      (id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL REFERENCES projects,
                         code TEXT NOT NULL, commit_sha TEXT NOT NULL, tree_sha TEXT NOT NULL,
                         src_sha256 TEXT, src_bytes INTEGER, vendor_key TEXT, created_at TEXT NOT NULL,
                         UNIQUE(project_id, code));
CREATE TABLE vendors    (key TEXT PRIMARY KEY, sha256 TEXT NOT NULL, bytes INTEGER NOT NULL, created_at TEXT NOT NULL);
CREATE TABLE runs       (id TEXT PRIMARY KEY /* nemesis/20261205-120110 */, project_id INTEGER NOT NULL REFERENCES projects,
                         code_id INTEGER NOT NULL REFERENCES codes, status TEXT NOT NULL, priority INTEGER NOT NULL DEFAULT 0,
                         weight REAL NOT NULL DEFAULT 1, seeds TEXT NOT NULL /* compact spec */, env TEXT NOT NULL /* json */,
                         only_filter TEXT, clients TEXT /* json list or null */, offline_hours REAL,
                         origin TEXT /* cli|ui|replay:<cluster> */, total INTEGER NOT NULL,
                         created_at TEXT NOT NULL, started_at TEXT, finished_at TEXT, note TEXT);
CREATE TABLE jobs       (id INTEGER PRIMARY KEY, run_id TEXT NOT NULL REFERENCES runs, name TEXT NOT NULL,
                         data TEXT NOT NULL /* json */, seed INTEGER NOT NULL, state TEXT NOT NULL,
                         client_id INTEGER REFERENCES clients, attempt INTEGER NOT NULL DEFAULT 0,
                         lease_until TEXT, started_at TEXT, finished_at TEXT);
CREATE INDEX jobs_run_state ON jobs(run_id, state, id);
CREATE INDEX jobs_lease     ON jobs(state, lease_until);
CREATE TABLE results    (job_id INTEGER PRIMARY KEY REFERENCES jobs, client_id INTEGER NOT NULL, status TEXT NOT NULL,
                         entry TEXT /* json */, duration_ms INTEGER, peak_mb REAL, rss_mb REAL,
                         failure_id INTEGER REFERENCES failures, received_at TEXT NOT NULL, exported_at TEXT);
CREATE TABLE duplicates (id INTEGER PRIMARY KEY, job_id INTEGER NOT NULL, client_id INTEGER NOT NULL,
                         status TEXT, entry TEXT, differs INTEGER NOT NULL, received_at TEXT NOT NULL);
CREATE TABLE job_errors (id INTEGER PRIMARY KEY, job_id INTEGER NOT NULL, client_id INTEGER NOT NULL, attempt INTEGER,
                         kind TEXT NOT NULL, text TEXT, at TEXT NOT NULL);
CREATE TABLE failures   (id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, job_id INTEGER, code_id INTEGER,
                         seed INTEGER NOT NULL, name TEXT NOT NULL, env TEXT, kind TEXT, class TEXT, message TEXT,
                         frame TEXT, check_id TEXT, move INTEGER, signature TEXT NOT NULL,
                         cluster_id INTEGER REFERENCES clusters, text_gz BLOB NOT NULL, detail TEXT /* json rest */,
                         source TEXT NOT NULL /* farm|import */, at TEXT NOT NULL);
CREATE INDEX failures_cluster ON failures(cluster_id, at);
CREATE TABLE clusters   (id INTEGER PRIMARY KEY, project_id INTEGER NOT NULL, signature TEXT, title TEXT NOT NULL,
                         status TEXT NOT NULL DEFAULT 'new' /* new|investigating|fix-pending|fixed|regressed|wontfix|flaky */,
                         fixed_in_commit TEXT, fixed_at TEXT, merged_into INTEGER REFERENCES clusters,
                         first_seen TEXT, last_seen TEXT, count INTEGER NOT NULL DEFAULT 0, links TEXT /* json */);
CREATE TABLE signatures (signature TEXT PRIMARY KEY, cluster_id INTEGER NOT NULL REFERENCES clusters);  -- many → one after merges
CREATE TABLE cluster_notes (id INTEGER PRIMARY KEY, cluster_id INTEGER NOT NULL, author TEXT NOT NULL /* pavel|claude */,
                         body TEXT NOT NULL /* markdown */, at TEXT NOT NULL);
CREATE TABLE clients    (id INTEGER PRIMARY KEY, name TEXT UNIQUE NOT NULL, location TEXT, token_hash TEXT NOT NULL,
                         info TEXT NOT NULL /* json from enroll */, settings TEXT NOT NULL /* json */,
                         agent_version TEXT, last_seen TEXT, last_heartbeat TEXT /* json, latest only */,
                         enrolled_at TEXT NOT NULL, retired_at TEXT);
CREATE TABLE commands   (id INTEGER PRIMARY KEY, client_id INTEGER NOT NULL, kind TEXT NOT NULL, args TEXT,
                         created_at TEXT NOT NULL, sent_at TEXT, acked_at TEXT, outcome TEXT);
CREATE TABLE events     (id INTEGER PRIMARY KEY, client_id INTEGER, run_id TEXT, level TEXT NOT NULL, kind TEXT NOT NULL,
                         text TEXT NOT NULL, at TEXT NOT NULL);
CREATE TABLE metrics    (client_id INTEGER NOT NULL, minute TEXT NOT NULL, cpu_pct REAL, mem_avail_mb INTEGER,
                         swap_used_mb INTEGER, php_rss_mb INTEGER, mysql_rss_mb INTEGER, workers INTEGER,
                         games INTEGER, PRIMARY KEY(client_id, minute));   -- 1-min rollup, 14 days kept
CREATE TABLE enroll_tokens (token_hash TEXT PRIMARY KEY, created_at TEXT NOT NULL, expires_at TEXT NOT NULL, used_by INTEGER);
CREATE TABLE releases   (version TEXT PRIMARY KEY, sha256 TEXT NOT NULL, bytes INTEGER NOT NULL, created_at TEXT NOT NULL, note TEXT);
CREATE TABLE server_meta (key TEXT PRIMARY KEY, value TEXT);   -- started_at, target_agent_version, ui settings
