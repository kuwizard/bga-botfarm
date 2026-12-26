# Botfarm protocol

This is §4 of [`PLAN.md`](PLAN.md), copied verbatim. Keep the two in step: a commit that changes a
contract changes both (PLAN.md §0 rule 6).

## 4. Contracts

### 4.1 The project manifest: `botfarm.json` at the game repo's root

```jsonc
{
  "name": "nemesis",                       // [a-z0-9-]+, unique on the server
  "title": "Nemesis: Retaliation",
  "requires": { "php": ">=8.4", "extensions": ["mysqli", "mbstring"], "mysql": "8.4" },
  "bundle": { "exclude": ["img/", "doc/", "tools/bot-runs/", "tools/bga-client/", "node_modules/"] },
  "bot": {
    // Prints the run's games, one JSON object per line: {"name", "data", "seed"}. Run in the repo on the Mac.
    "list":   ["php", "vendor/bin/botfarm-kit", "list", "--test", "BgaTools\\Tests\\Game\\RandomPlayTest",
               "--provider", "games", "--seed-arg", "2"],
    // Plays $BOTFARM_JOBS, writes one JSON line per game to $BOTFARM_RESULTS. Run in the extracted bundle.
    "worker": ["php", "vendor/bin/phpunit", "-c", "tools/tests/phpunit.xml", "--group", "bot",
               "--filter", "RandomPlayTest", "--do-not-cache-result", "--no-progress"],
    "batch_size": 10,                      // at most, per worker process; fewer when games are few
    "job_timeout_s": 1800,                 // one game; a branched game is the longest
    "worker_budget_mb": 300,               // expected peak RSS of one worker, for sizing (§7.2)
    "schema_prefix": "bga_harness_nemesis_bot",
    "env": { "HARNESS_TRACE": "0", "XDEBUG_MODE": "off" },
    "env_allowed": ["BOT_CANT_LOSE", "BOT_BRANCH", "HARNESS_SNAPSHOTS", "HARNESS_KEEP_DB"]
  },
  "results": {
    "export_dir": "tools/bot-runs",        // D-BF-7; null to turn export off
    "tally": ["round", "end"],             // keys of a result counted on the run page
    "splits": {                             // optional sub-tallies, as bot.php's report
      "Branches": "branch.index != null",
      "Can't-lose": "branch == null && cantLose == true"
    },
    // C4, `farm import`: how to name a game from a runs.jsonl line, as `bot.list` names it. `name` is a
    // template whose {key} parts are the line's fields; `data` lists the fields of the PHPUnit data set.
    "import": { "name": "{players}p {variant}, seed {seed}", "data": ["players", "variant", "seed"] }
  },
  // How to play one game again, in the game's repo; {seed} {name} {env} come from the result
  "replay": "BOT_SEEDS={seed} {env} composer bot-farm -- --only '{name}'"
}
```

`splits` use a tiny expression language: `key.path (==|!=) (null|true|false|number|"string")`
joined by `&&`. The server evaluates it, and it is not PHP `eval`. A path that isn't in the entry reads as
null. *(Fixed in F3.)*

**Validation and defaults (C1).** A manifest is plain JSON (the comments above are this document's).
Unknown keys are errors at every level, so a typo can't leave a default in place. Required: `name`,
`bot.list`, `bot.worker`, `bot.schema_prefix`. Everything else may be left out and is stored with its
default: `title` null, `requires` `{php: null, extensions: [], mysql: null}`, `bundle.exclude` `[]`,
`bot.batch_size` 10, `bot.job_timeout_s` 1800, `bot.worker_budget_mb` 300, `bot.env` and
`bot.env_allowed` empty, `results.export_dir` null (no export), `results.tally` `[]` (read as
`round`, `end`, §4.4), `results.splits` `{}`, `results.import` null (the project's history can't be
imported), `replay` null. `bot.list` and `bot.worker` are argv
lists, never shell strings. Paths (`bundle.exclude`, `results.export_dir`) are relative, inside the
repo, with no `..`. `bot.schema_prefix` is `[A-Za-z0-9_]{1,40}`, env keys `[A-Z_][A-Z0-9_]*`.
`results.import.name` must contain at least one `{key}`; keys are `[A-Za-z_][A-Za-z0-9_]*`. *(Added in C4.)*
A part of it in `[…]` is left out when a field in it is null or missing, and such a field is null in the data set.
`results.import.labels` (optional) says how a field's values read in the name: 51st State's log has `"option": 1012`, so
`"name": "{option}, {players}p[ against {opponent}], seed {seed}"` with `"labels": {"option": {"1012": "New Era"}}`. *(Added with fiftyfirststate, 2026-12-24.)*
An empty label leaves the value unnamed: Robinson's `"{players}p[{characters}]"` with `"labels": {"characters": {"1": "", "2": "×2"}}` is
`1p` or `1p×2`, and `1p` for a line without the field. *(Added in J2.)*
`{name}` in `replay` must stand in single quotes (a quote in the name is escaped for there); `{env}` is the run's environment. *(Fixed in G3: the
example's filter ended in a comma, `'{name},'`, which matches no test.)*

### 4.2 The kit's files

**`BOTFARM_JOBS`** (written by the agent), one line per game:
```json
{"job": 81234, "name": "5p coop, seed 7", "data": [5, "coop", 7]}
```
**`BOTFARM_RESULTS`** (appended by the kit, one line per finished game, `LOCK_EX`):
```json
{"job": 81234, "status": "pass|fail", "entry": { …today's runs.jsonl fields… },
 "failure": null | { …§4.6… }, "peak_mb": 143.2, "duration_ms": 23411}
```
`entry` is opaque to the agent and the server, except `seed` and `result`. The server also reads
the manifest's `tally` and `splits` keys from it.

A game that logs several lines (Nemesis's branched games: the climb, then each branch, same seed and
name) is still one job and one result line: the last line is `entry`, and the ones before it are
`entry.branches`, a list of entries of the same shape. The exporter writes `branches` first, then the
entry (without the key), each as a `runs.jsonl` line with `client` and `job`. *(Added in D3.)*

Worker environment, set by the agent: `BOTFARM_JOBS`, `BOTFARM_RESULTS`, `BOT_RUN` (time part of
the run id), `BOT_CODE`, `HARNESS_DB_SCHEMA=<schema_prefix>` (the harness claims slots under it
with `GET_LOCK`, as now), the manifest's `env`, the run's own `env` (only keys from
`env_allowed`), and `BOTFARM_CLIENT=<client name>`.

### 4.3 Agent ↔ server API

All agent calls are `POST`s with JSON bodies, except downloads. They carry
`Authorization: Bearer <client token>` and `X-Botfarm-Agent: <version>`. Errors come back as
`{"error": "<code>", "message": "…"}` with 4xx/5xx. Every call is idempotent or carries an
idempotency key.

| Endpoint | Body | Reply |
|---|---|---|
| `POST /api/agent/enroll` (no bearer; `enroll_token` in body) | `{enroll_token, name, location, hostname, os, arch, wsl: bool, cpus, threads, mem_total_mb, php_version, php_extensions[], mysql_version, agent_version, user?}` | `{client_id, token}` (token shown once, stored hashed) |
| `POST /api/agent/heartbeat` every 5 s, and once more on stop (the goodbye, below) | `{agent_version, state: "idle\|working\|draining\|updating\|preparing\|memory_paused\|stopping", goodbye?: {reason: "shutdown\|restart\|power_off", until?}, metrics: {cpu_pct, load1, mem_total_mb, mem_avail_mb, swap_total_mb, swap_used_mb, disk_free_mb, php_rss_mb, mysql_rss_mb, workers, host?: {mem_avail_mb, mem_total_mb}}, held: [job ids queued or running], running: [{job, pid, rss_mb, started_at}], projects_ready: [{project, code}], events: [{time, level: "info\|warn\|error", kind, text}], spooled: n, rate_per_min?: number, info?: {…}, logins?, time?}` | `{server_time, settings: {max_workers, projects[], paused, mem_floor_pct, offline_buffer_min, batch_size_override?, worker_budget_mb?, auto_update?: bool, power_off?: "off\|sleep"}, commands: [{id, kind, args}], agent_target: {version, sha256} \| null}` |
| `POST /api/agent/lease` | `{want, projects_ready}` | `{jobs: [{job, run, project, code, name, data, seed, env, batch_size, job_timeout_s, attempt, priority?, weight?}], bundles: {"<project>/<code>": {src: {url, sha256, bytes}, vendor: {url, sha256, bytes}}}}` |
| `POST /api/agent/results` | `{results: [{job, attempt, status: "pass\|fail\|error\|cancelled", entry?, failure?, error?: {kind: "crash\|timeout\|memory\|setup", text}, peak_mb?, rss_mb?, duration_ms?, finished_at}]}` (batched, up to 200) | `{accepted: [job…], duplicate: [job…], rejected: [{job, reason}]}` |
| `POST /api/agent/ack` | `{command_ids: [...], outcome: {id: "done\|failed: …"}}` | `{}` |
| `GET /api/agent/bundle/{project}/{code}/src.tar.gz`, `GET /api/agent/bundle/vendor/{key}.tar.gz` (the lease reply's `url`s, relative to the server) | | the file; `ETag` = sha256 |
| `GET /api/agent/release/{version}.tar.gz` | | the agent release |
| `GET /install.sh`, `/install-windows.ps1` (no bearer; enroll token in the query) | | installers (§9.2) |
| `GET /install/release/{version}.tar.gz` (no bearer; enroll token in the query) | | the agent release, for the installer: it has no client token yet *(added in H2)* |

**The installer's downloads (H2)** take `?token=<enroll token>`: a known one that hasn't expired. A used one still
works until then, so the same command finishes an install that broke off after enrolling; it can't enroll twice.
`/install.sh` always answers 200: `curl -f … | bash` shows nothing of an error reply, so a refusal (a bad token, no
agent published) is a script that prints the reason and exits 1.

`rate_per_min` is the agent's rolling games-per-minute estimate over up to 10 minutes, persisted
across restarts and including pass, fail, error, and cancelled results. Older agents may omit it;
the dashboard then shows 0. The scheduler doesn't use it (§4.5 step 5, 2026-12-26).

`info` is the computer as enroll describes it: `{hostname, os, arch, wsl, cpus, threads, mem_total_mb,
php_version, php_extensions[], mysql_version, user?, power?}`. `user` is who the agent runs as, for the client page's
`ssh` command; left out when unknown. *(Added in F4.)* The agent sends it from each start until one heartbeat
is accepted, and it replaces the client's stored info, so §4.5's `requires` check sees a PHP or MySQL
installed after enroll. The server must be the newer side: one without `info` refuses the unknown key.
`power` is `ready` when the computer can go off until a time (`power_off` below), or why it can't; left out where
the installer didn't allow it (WSL, macOS, a rented server). *(Added in H6; the same rule: the server first.)*

`logins` *(H7)* is how many people are logged in on the computer, at it or through ssh; left out where it can't switch
itself off, and when it isn't known. A client that leaves it out is never switched off by itself.

`time` is the agent's own clock when it sent the heartbeat (UTC). *(Added in H1.)* The server decides nothing by
it: `botfarm-server doctor` compares it with the receive time (`last_seen`) and warns over 30 s (§13.9).
Older agents omit it, and as with `info`, the server must be the newer side.

**Worker budget (E5).** `settings.worker_budget_mb` is derived by the server on every heartbeat:
the largest `bot.worker_budget_mb` among the client's allowed projects, or 300 when none is
registered/allowed. It is not part of the stored client settings. Older agents ignore it; an older
server omits it and the agent uses 300. This lets the agent do §7.2 E5's automatic sizing at start
without downloading each project's manifest first.

**Auto-update (E7).** `settings.auto_update` is a stored client setting. Left out means true: the
agent follows `agent_target` by itself. With false only an `update_agent` command updates it. The
command is acked `done` when the update is under way; a failure after that is an `update_failed`
event. `restart_agent` is acked before the restart. Both are refused (`failed: …`) by an agent that
the launcher didn't start (§7.7).

**Client status**, computed from `last_seen` while the server is up:
- `online`: under 15 s;
- `lagging`: 15–60 s;
- `lost`: over 60 s while the server has been up for more than 2 min (D-BF-11);
- `offline`: lost for over 30 min, or the agent said goodbye with `reason: shutdown`;
- `off` *(H6)*: it said goodbye with `reason: power_off`, until 10 min after its `until`. A client that isn't back
  by then is `lost` from that moment, with the usual `client_lost` event and alert.

`restarting` is shown alongside, as `paused` is: the agent said goodbye with `reason: restart`.

**The goodbye** is the last heartbeat, with `state: "stopping"` and a `goodbye` field. It is not a
separate endpoint. The agent sends it from its SIGTERM/SIGINT handler (systemd/launchd stop, Ctrl-C)
and before the exit 75 of a self-update (§7.7), in this order:
1. stop leasing;
2. kill running workers (SIGTERM, then SIGKILL after 3 s), with no result for their games;
3. post the results already in the outbox, with a 3 s timeout;
4. send the goodbye, with a 3 s timeout. Its body still carries `held`;
5. exit.

The whole sequence stays under 10 s, well inside systemd's 90 s stop timeout.
- `reason: shutdown` (a signal from outside: Pavel stopped the service, Windows or WSL is going
  down): the server returns **every job leased to the client to `pending` at once**, with `attempt`
  unchanged, sets the client `offline`, and writes a `client_stopped` event, not `client_lost`, so
  F5 sends no alert. After a 200 reply the agent empties `spool/held.json`, so it doesn't resume those
  jobs. If the goodbye fails, `held.json` stays: on the next start the agent resumes them, and if the
  server re-leased them meanwhile, the duplicate rules of §4.4 apply.
- `reason: restart` (a self-update, the `restart_agent` command, the launcher's rollback): the
  agent keeps `held.json` and resumes it on start (§7.2 E6). The server keeps the leases and
  extends them by 5 min once. It shows `restarting` instead of `lagging` or `lost` for up to 2 min.
  After that the normal statuses apply.
- `reason: power_off` *(H6)*: the `power_off` command. It carries `until`, the time its clock starts it (only this
  reason has it). The leases are treated as on `shutdown`; the event is `client_off`. The agent sends it with nothing
  held and its clock already set, and nothing after it: if the goodbye isn't accepted, the computer stays on.
- A crash, a kill -9, or a power cut sends no goodbye. That is the normal `lagging → lost →
  offline` path, with leases expiring 5 min after the last heartbeat.

`paused`, `memory_paused`, `draining` and `updating` are shown alongside.

**Off until a time (H6).** `settings.power_off` is a stored client setting: `off`, `sleep`, or left out (it stays on).
The command `power_off {until, mode}` carries it as `mode`. The agent finishes and uploads what it holds, taking
nothing new, sets the clock, says goodbye and goes. It is acked `done` when that is under way; what goes wrong later
is a `power_off_failed` event, and the client plays on. `undrain` cancels it. The server sends it only to a client that
is here, has the setting, reports `power: ready`, and for 3 min to 7 days. The agent refuses a time nearer than 2.5 min,
so a command delivered twice can't switch it off again.

**Off by itself (H7).** Three more stored settings, the server's own: they are not in the heartbeat's reply.
`off_after_min` (idle minutes before it is switched off; left out: never), `starts` (when it is to be on again:
`08:00, 22:00`, or `every 6 h`, counted from when it goes off) and `starts_zone` (the zone of those times, such as
`Europe/London`; left out: UTC). The server sends the same `power_off` command, by the rules in PLAN.md §9.3.

**Command kinds:** `cancel_jobs {jobs}`, `drain` (finish held jobs, lease nothing), `undrain`,
`update_agent {version, sha256, mode: "drain|now"}`, `restart_agent`, `flush_spool`,
`purge_workspace {project?}`, `restart_mysql`, `power_off {until, mode: "off|sleep"}`, `collect_diagnostics` (§7.2: journal excerpt,
`free -m`, top processes; the result comes back as an event).

### 4.4 Job lifecycle

```
pending ──lease──▶ leased(client, attempt, lease_until)
   ▲                  │ result pass/fail ─────────▶ done
   │                  │ result error (crash|timeout|setup) ─▶ attempt < 3 ? pending : error
   │                  │ result error (memory)  ─▶ pending (doesn't count as an attempt; logged)
   │                  │ result cancelled ─────────▶ run being stopped ? cancelled : pending
   ├── taken back (§4.5 step 7) ◀──┤
   └── lease expired (client lost) ◀──┘
```
- A heartbeat's `held` list extends `lease_until = now + 5 min` for each job it names.
- The ticker returns expired leases to `pending` (attempt unchanged), except during the server's
  own first 2 min after start or wake (D-BF-11).
- **A late result** for a job that went back to `pending` or to another client is accepted if the
  job isn't `done` yet. The other lease is then cancelled through `cancel_jobs` on its holder's
  next heartbeat.
- **A second result** for a `done` job is stored as a duplicate. If its `status`, or one of the
  manifest's `results.tally` keys (`round`, `end` for Nemesis; `round` and `end` when it names
  none), differs from the first, the cluster `nondeterminism` gets an entry: the same seed on the
  same code must replay the same game, and a difference is a harness bug worth knowing about.
- Run status: `queued` (no job leased yet), `running`, `paused` (no new leases; running games
  finish), `stopping` (cancel sent to holders), `done`, `stopped`. The ticker sets `done` when no
  job is `pending` or `leased`.

### 4.5 Scheduling

On `lease {want}` from client C:
1. Candidate runs are `queued` and `running` runs (a lease is what starts a queued run) whose
   code is bundled and whose project is in C's `projects` (`*` = all registered).
   The run's `clients` must include C, or be empty for "any". C must meet the manifest's
   `requires`: PHP version, extensions and MySQL major version, all reported at enroll and on each
   agent start.
2. Order: higher `priority` first. Within the same priority, the run with the fewest jobs leased
   right now per unit of `weight` (default 1) goes first. This is fair share: two projects split C
   evenly, and a run on a small client doesn't starve the others. The agent shares its workers between
   the runs it holds by the same rule, from the `priority` and `weight` each job was leased with
   (missing = 0 and 1, an older server's): fewest workers per unit of weight, then the run whose latest
   batch started longest ago. A `priority` changed later counts for the next leases only (2026-12-24).
3. Jobs go out in whole batches: `batch_size` jobs (the manifest's, or C's `batch_size_override`)
   of one run, so of one code, so they batch on the agent. Each batch goes to the run first by
   step 2 at that moment, so one big lease (a prefetch) is split fairly too (Pavel, 2026-12-05).
   Within a run, the lowest job ids go first (seed order), so a stopped run has played a
   contiguous prefix.
4. `want` is the agent's free capacity plus prefetch target (§7.6); ordinary demand is not capped
   by worker count, only by step 5. (`BATCHES_PER_WORKER` was removed, so larger client prefetches apply to all
   runs.) `max_workers` null (auto) is `2 × threads` from enroll (§7.4). Offline-hours demand is
   separately budgeted for those runs and capped by each eligible client's measured throughput
   share (speeds as below). Its cap is
   `ceil((pending + leased) × client_rate / eligible_fleet_rate)`, less this client's existing
   leases. Pending plus leased keeps shares stable as pending work shrinks; ceiling handles
   indivisible jobs. This clarifies B4's earlier pending-only cap wording (Pavel, 2026-12-09).
5. While other clients could play a run too, C may hold at most half of its share of it:
   `ceil((pending + leased) × client_rate / fleet_rate × 0.5)`, less what it holds of the run already,
   and always a game per worker or 30 s of work, whichever is more. The fleet is the clients that
   meet step 1, aren't paused, draining or out of memory, have workers, and aren't `lost`, `offline` or stopped (§4.3). A client
   alone has no cap. A cap may cut a batch short, and what a capped run can't give goes to the next
   run. The other half stays pending and goes out as games finish, so a first guess of a speed
   (workers × 2 games/minute) corrects itself and the clients finish together. Without it the first
   two clients to ask took a whole run of 3500 games for their hour of buffer, and the third got
   none (2026-12-25). So a run too small to give every client its buffer leaves each with less than
   `offline_buffer_min` of work. Runs with offline hours keep step 4's cap instead: they hand
   out everything at once, because the server is expected to go away.
   **A client's speed** (2026-12-26) is per project: the games it runs at once × 60 000 / the average `duration_ms`
   of its latest 100 games of the project (among its latest 5000 timed results). The games it runs at once are the
   heartbeat's `metrics.workers` while it holds more games than that, else its `max_workers` or auto target. Shares
   compare measured speeds only when every client of the fleet has one; else all count by their workers. The
   30 s of work and step 4's offline demand use the client's own, else workers × 2 games/minute. The heartbeat's
   `rate_per_min` is not used: it counts idle time as slowness, and a client with nothing finished yet looked
   fastest, so the slowest one took 105 of a Bang run's 320 games.
6. **Going offline** (Pavel, 2026-12-25; the dashboard's button, for a plane). While it is on, every
   active run is leased by step 4's rule as if it had 24 offline hours (or its own, if more), with the
   shares counted among the clients that may lease now (step 5's fleet). No lease expires, because the
   Mac may be open with no network: every client then looks lost, but is playing. It ends by the
   button, or once the Mac has slept or lost every client and has then heard from clients for 10 min
   without a break. `started_at` becomes that moment, so clients get D-BF-11's 2 min to re-send `held`.
7. **Changing an active run's clients** (Pavel, 2026-12-25). At once, games go back to `pending`
   (`attempt` unchanged) and `cancel_jobs` goes to their holder: all of a client that may not play the
   run any more, and what is above step 5's cap (step 4's, with offline hours) of one that may. So a
   client that joins finds games, though the others held them all. The latest ids go first. Batches
   being played stay and finish, going by the last heartbeat's `running` and the batch size; of an
   excluded client that is gone, everything is taken. One that may play but is gone, paused or draining
   keeps what it holds. The last client that could play the run by step 1 (online or not) can't be
   excluded, and one that couldn't can't be included.
8. **Rebalancing at the end** (2026-12-26). A client that asks (`want` above 0), gets nothing by the steps above and
   holds fewer games than it has workers takes some of a run with none pending, by step 2's order. They come from
   the client of step 5's fleet that would finish last (held games / speed), as many as let both finish together.
   The games the last heartbeat's `running` names stay. The rest of a batch may move: `cancel_jobs` kills its
   worker, which starts the current game again. So games move only if there are at least as many as the holder's
   workers, that is, it then finishes at least a game's length sooner. They are leased to the asker in the same
   transaction (`attempt` + 1). Not for runs with offline hours, nor while going offline.

### 4.6 A structured failure

The kit builds it from the failing test (D2):
```json
{
  "kind": "exception|assertion|validate|payload|timeout|stuck",
  "class": "LogicException",
  "message": "Nothing to pick from",            // first line, as today
  "frame": "modules/php/Actions/RevealPlayerObjectives.php:88",   // first frame inside the game's code, null if none
  "check": "B2",                                 // Validate/Payloads rule id when the game has one
  "move": 107,                                   // index of the failing move
  "moves_tail": ["…20 last moves…"],
  "args": { … the args the last move was picked from … },
  "trace": ["…last 10 requests' traces…"],
  "text": "…the full text exactly as today's failure file…"
}
```
**Signature** (G1) = `sha1(kind | class | normalize(message) | frame-without-line | check)`.
`normalize` replaces numbers, ids and quoted values with placeholders
(`/\b\d+\b/ → N`, `'…' → '…'`, `#\d+ → #N`), drops the action of `Validate after <action>` and `Payloads after <action>`
(`Validate/Rules/Undo after <action>`, as in Trickerion, reads as `Validate after <action>`),
lowercases and squeezes whitespace. A PHPUnit class counts as no class (G1). Pavel can merge
and split clusters by hand (G2). The signature only gives the first grouping.

### 4.7 Server tables (migration 001, extended by later commits only via new migrations)

```sql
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
                         lease_until TEXT, started_at TEXT, finished_at TEXT,
                         env TEXT /* json; null = the run's */);                       -- env: migration 004 (G4)
CREATE INDEX jobs_run_state ON jobs(run_id, state, id);
CREATE INDEX jobs_lease     ON jobs(state, lease_until);
CREATE TABLE results    (job_id INTEGER PRIMARY KEY REFERENCES jobs, client_id INTEGER NOT NULL, status TEXT NOT NULL,
                         entry TEXT /* json */, duration_ms INTEGER, peak_mb REAL, rss_mb REAL,
                         failure_id INTEGER REFERENCES failures, received_at TEXT NOT NULL, exported_at TEXT);
                         -- client_id 0 = played before the farm (C4 import); exported_at is set at import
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
                         first_seen TEXT, last_seen TEXT, count INTEGER NOT NULL DEFAULT 0, links TEXT /* json: [{kind, ref}], §4.9 */);
CREATE TABLE signatures (project_id INTEGER NOT NULL REFERENCES projects, signature TEXT NOT NULL,       -- migration 003 (G1)
                         cluster_id INTEGER NOT NULL REFERENCES clusters, PRIMARY KEY(project_id, signature));  -- many → one after merges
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
CREATE TABLE client_power (client_id INTEGER PRIMARY KEY, on_since TEXT /* its last start or waking up */,
                         idle_since TEXT /* null while it has something to do */,
                         came_back TEXT NOT NULL /* by its clock: '', 'off', 'sleep' or 'off,sleep' */);
CREATE TABLE enroll_tokens (token_hash TEXT PRIMARY KEY, created_at TEXT NOT NULL, expires_at TEXT NOT NULL, used_by INTEGER);
CREATE TABLE releases   (version TEXT PRIMARY KEY, sha256 TEXT NOT NULL, bytes INTEGER NOT NULL, created_at TEXT NOT NULL, note TEXT);
CREATE TABLE server_meta (key TEXT PRIMARY KEY, value TEXT);   -- started_at, target_agent_version, ui settings
```
All times are UTC ISO-8601 with `Z`. The UI shows local time.
`server_meta` also holds the Migrator's record (B1): `migration.<file name without .sql>` →
the time it was applied. A `metrics.minute` is the minute's time with `:00` seconds.
The server's processes (B5) keep their state there too: `started_at` (when `serve` started, or
the ticker saw the Mac wake: D-BF-11's grace counts from it), `ticker.last_tick`,
`ticker.caffeinate_pid`, and `server.listen` (`{"<address>:<port>": <pid>}` of the running `php -S`
listeners).
`away.since`, `away.left_at`, `away.back_since` and `away.took.<client id>` exist only while the Mac is going or is offline (§4.5
step 6): when it was turned on, when the Mac left, since when clients are heard from again, and when each client last asked
for games in vain, which means that it has all it will get.
**Migration 002** (F1) adds triggers on `runs`, `jobs` (its `state`), `clients`, `events`, `projects` and
`clusters` that raise `ui.changes` in `server_meta` on every write (§8, the state's ETag), and the indexes
`results_received(received_at)` and `events_client(client_id, id)`. `ui.last_sync` is the last Sync's report.
**Migration 003** (G1) makes `signatures` per project: the games share their harness, so two projects can have the same
signature.
**Migration 005** (J5d) adds the index `results_failure(failure_id)`: without it `farm project remove` reads every result for each failure it deletes.
**Migration 006** adds the partial index `results_unexported(job_id) WHERE exported_at IS NULL`: without it the export reads every result ever stored,
once per project on every tick, under the write lock.
**Migration 004** (G4) adds `jobs.env`: a replay run's games have each their own environment, which counts instead of the
run's. The lease's `env` (§4.3) and a failure's `env` are then the job's, and one worker process gets only games of one
environment.
F5 adds `alerts.state` (`{event, cluster, lost, sent}`: the last ids handled, the clients reported lost, when each alert was
last sent) and `alerts.off` (a JSON list of the kinds turned off).

**Migration 007** (H7) adds `client_power`: what decides when a client is switched off by itself.
**Migration 008** adds the partial index `results_timed(client_id, received_at) WHERE duration_ms IS NOT NULL`: each
lease reads every client's latest game times (§4.5 step 5), and without it reads every result ever stored.

### 4.8 Wire details (fixed in A2, `common/src/Protocol`)

Details §4.2–§4.3 leave open, as the DTOs implement them:
- **Times** on the wire are `2026-12-05T12:01:10Z`: UTC, to the second (`Botfarm\Common\Time`).
- **Strict and lenient.** Bodies agents send, and the kit's lines, reject unknown keys. The
  server's replies ignore them, so an agent one version behind keeps working until it updates. A
  command's `kind` stays text for the same reason: the agent acks a kind it doesn't know as
  `failed: …`. Its `args` may be left out (= `{}`).
- **Null where nothing is known.** `metrics.cpu_pct` (the first sample needs two),
  `metrics.mysql_rss_mb` (no MySQL), enroll's `location` and `mysql_version`, settings'
  `max_workers` (auto). In a failure (§4.6) every key is present; `class` is null without an
  exception (timeout, stuck), `frame`/`check` when unknown, `move`/`args` before the first move.
- **Results are consistent.** `pass` and `fail` carry `entry`, whose `seed` is an integer and
  whose `result` equals the status; `fail` carries `failure`; `error` carries `error`; nothing
  else carries them. The same holds for a kit line.
- **Names**: projects and clients match `[a-z0-9][a-z0-9-]*`; run ids
  `<project>/<YYYYMMDD-HHMMSS>`; `env` keys `[A-Z_][A-Z0-9_]*` with string values; an ack's
  `outcome` is `done` or `failed: <why>`, only for ids in `command_ids`.
- **Error codes** (B2), the `error` of §4.3's error reply; a client acts on the code, never on
  the message: `bad_json` (400, the body isn't a JSON object), `bad_request` (400, the body breaks
  the contract; the message starts with the bad field's path), `unauthorized` (401, the bearer
  token is missing or unknown, or the client is retired), `forbidden` (403, a UI request from
  outside localhost and `100.64.0.0/10`, or a cross-site write: a non-GET whose `Origin` isn't the
  server), `not_found` (404), `method_not_allowed` (405, with `Allow`), `refused` (409, F1, the UI API only: a
  valid request that can't be done now, such as pausing a finished run), `internal` (500). Later
  commits may add codes. Every reply carries `X-Request-Id`; the server log has it on every
  refused or failed request. An enroll token that is unknown, used or expired is `unauthorized`
  too (B3).
- **A leased job's `attempt`** (E4) is the number that lease gave it; the agent sends it back in the
  job's result. A job it already holds that is leased to it again takes the new number.
- **The goodbye** (B3): `goodbye` comes with `state: "stopping"` and only with it; either one
  alone is `bad_request`. The reply to a goodbye carries no commands: they wait for the agent's
  next start. The server keeps a `restart` goodbye's window as `restarting_until` in
  `clients.last_heartbeat`; the next heartbeat replaces the body, and the window with it.
- **Commands** (B3) go out once, and again on a later heartbeat if not acked 60 s after they were
  sent, so an agent may see an id twice and treats an id it acked as done. An ack's id without an
  `outcome` is `done`. Acking an unknown id, another client's, or one acked before changes nothing.
- **Event times** are the agent's own (an event may wait in the spool); `last_seen` and the metrics
  minute are the server's receive time (§13.9).
- **Results** (B4): a result is `rejected` when its job is unknown (`unknown job`), its `attempt`
  is higher than the job's (never leased), or its `entry.seed` isn't the job's (another game was
  played, §13.1). It is `duplicate` when the job is `done` already, whatever its status; the same
  pass or fail re-sent by the client whose result was accepted isn't stored again. Otherwise it is
  `accepted`; both mean the agent can drop it. An `error` moves the job only when it comes from
  the job's current lease (that client, that attempt); otherwise it is only logged, once however
  often it is re-sent. A `cancelled` likewise; it ends the job only in a run being stopped, and
  re-queues it in any other (§4.5 step 7). A job that would go back to `pending` in a
  `stopping` run is `cancelled` instead. A job's `finished_at` is the result's (the agent's time);
  `received_at` is the server's.

### 4.9 The triage CLI's JSON (G2, `server/src/Failures/TriageReport`)

`farm … --json` prints one JSON object on one line. Keys may be added, never renamed or dropped. Every key is always there;
null means unknown or none. Times are §4.8's.

**`farm failures <project> [--status a,b] [--since 7d]`**: the clusters, without those merged into another. `new` and
`regressed` come first, then the most failures in the last 7 days, then the most of all.
```
{project, clusters: [{id, status, title, count, last_7_days, first_seen, last_seen, fixed_in_commit, fixed_at,
  links: [{kind: "commit|bug|cluster", ref}],                      // ref is text: a full hash, a bug number, a cluster id
  codes: [{code, count, first_seen, last_seen}],                    // the latest seen first
  notes, last_note: null | {id, cluster, author: "pavel|claude", at, body}}]}      // notes: how many
```
`--since` picks the clusters that got a failure since then; the counts stay whole.

**`farm cluster show <id> [--samples 3]`**:
```
{id, project, status, title, count, last_7_days, first_seen, last_seen, fixed_in_commit, fixed_at,
 merged_into, merged_from: [id], signatures: [text], links: [as above], codes: [as above],
 replays: [{run, code, commit, status, created_at, finished_at, total, played, failed,     // newest first (G4)
            elsewhere: [{id, title, status, count}]}],
 notes: [{id, cluster, author, at, body}],                          // latest first; `cluster` is where it was written
 samples: [{id, seed, name, code, at, message, frame, check, move, text, truncated}]}        // the latest failures
```
A replay's `failed` counts its games that failed in this cluster again, `elsewhere` the clusters the others failed in. `commit` is
the full hash of its code, null when the code had uncommitted changes.
A sample's `text` is the first 4000 bytes at most. **`cluster note`, `status`, `link`, `merge` and `split`** print the same
object with `samples` empty: of the cluster changed, for `merge` the one that was merged into, for `split` the new one.

**`farm cluster replay <id> [--code current|<code>] [--failures 1,2] [--clients a,b]`** *(G4)* prints what `farm run` does:
`{run, games, seeds, code, replaced: [], off: {client: until}, url}`; `off` *(H7)*: the clients that could play it but are switched off.

**`farm failure show <id>`**:
```
{id, project, cluster, seed, name, code, run, client, at, source: "farm|import", duration_ms, env: {}, kind, class, message,
 frame, check, move, signature, detail: {moves_tail, args, trace}, text}                     // the full text
```
Exit codes: 0 done, 1 refused (no such cluster, `fixed` without a commit), 2 wrong usage. The message is on stderr.

### D-BF-11 · The server may sleep

The Mac sleeps, restarts or closes its lid. While the server is down, agents keep playing what they
hold and spool results to disk (§7.6). On start, the ticker waits 2 min before declaring anyone
lost or expiring a lease, so returning clients can re-send `held`. A Mac that sleeps and wakes
restarts nothing, so a gap of over 60 s between two ticks counts as a start too (B5, Pavel,
2026-12-05): otherwise the first tick after a night with the lid closed would declare every client
lost and expire every lease. While any run is `running`, the
server holds `caffeinate -is` (it prevents idle sleep and, on AC power, system sleep). This doesn't
stop a closed lid on battery. For a night run with the Mac shut, `offline_hours` gives each client
enough jobs up front (§7.6).
