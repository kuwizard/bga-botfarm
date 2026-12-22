-- Migration 003 (G1): a signature belongs to a project (PLAN.md §4.7).

-- The games share their harness, so two projects can fail with the same class, message and file
-- (a deadlock in tools/harness/Db.php) and so the same signature. With the signature alone as the key,
-- the second project's failures would go to the first one's cluster. Nothing wrote to the table before G1.
DROP TABLE signatures;
CREATE TABLE signatures (project_id INTEGER NOT NULL REFERENCES projects, signature TEXT NOT NULL,
                         cluster_id INTEGER NOT NULL REFERENCES clusters, PRIMARY KEY(project_id, signature));
