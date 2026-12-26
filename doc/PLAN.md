# BF · Botfarm: one product for the BGA test harness and the random-play bot

> **BF · A standalone repo (working name `bga-botfarm`) that runs the random-play bot of any of
> Pavel's BGA games on any number of computers, and shows it all in one web page.** A server on
> Pavel's Mac hands out games to play, keeps every result and failure in a database, and serves the
> dashboard. A client agent on each computer (the attic laptop, a computer abroad with no public
> address, the Mac itself) plays the games it is given, for the projects it is allowed, and updates
> itself in seconds. The game repos keep only their own tests and a small manifest.
> *Deliverable (BF):* from the dashboard, Pavel starts a 5000-seed Nemesis run on two clients and a
> Robinson run on a third. He watches progress, rate, ETA, memory and online status per client, and
> stops or syncs a run with one click. He reads the failures grouped into clusters with notes, and
> replays a cluster on new code with one click. No shell script runs on the clients.

This plan was written on 2026-12-05 in the Nemesis repo, after the attic laptop's freezes (§1), and
moved to this repo's `doc/PLAN.md` in A1. Same working rhythm as the Robinson T-plans: **one commit
per row of §12, each by a fresh Claude instance, staged by Claude and committed by Pavel before the
next one starts.** Each instance reads §0–§4, its own block's section and the files its commit row
names. It asks the open questions its commit depends on (§11) before writing code. When it finishes,
it updates the "Current position" line below.

**Previously:** G3 done (the failure pages `/failures`, `/clusters/<id>` and `/failures/<id>`: §10, *As built (G3)*; §4.1's `replay` example was wrong and is fixed). Before it, G2 done (statuses, notes, links, merge and split, from the CLI: `farm failures <project>`, `farm cluster …`, `farm failure show`: §10, *As built (G2)*; §4.9 is new, their JSON). Before it, G1 done (failures go into clusters as they come in and on import, regressions, `farm failures recluster`: §10, *As built (G1)*; §4.6's normalizer and §4.7's `signatures` changed, migration 003). Before it, F5 done (macOS alerts and `farm alerts`: §8, *As built (F5)*; §4.7 gained two `server_meta` keys). Before it, F4 done (the client page at `/clients/<id>`: §8, *As built (F4)*). Before it, F3 done (the run page at `/runs/<id>`: §8, *As built (F3)*; §4.1 now says that a path missing from an entry reads as null in `results.splits`). Before it, F2 done (the overview page at `/`: §8, *As built (F2)*; Pavel's check with the Mac agent playing is still to do). Before it, E7 done (`farm agent publish`, the release download, the agent's self-update with `self-test`, `update_agent`/`restart_agent`, and the launcher with its rollback: §7.7, *As built*; §4.3 gained the client setting `auto_update`; `tests/Integration/SelfUpdateTest.php`; not tried yet under systemd or WSL, H2). F1 done (`Api\UiApi`: `GET /api/ui/state` and every action; `Ui\State`, `Ui\Sync`, `Clients\ClientService`, `Releases\TargetVersion`, `Store\Clusters`; `RunService::on`, `restartOnCurrent`, `setPriority`, `setClients`; migration 002; the new error code `refused` and §4.7's migration note changed §4). Before it, E6 done (durable spools, restart recovery, measured throughput, offline-hours scheduling, `flush_spool`; `tests/Integration/FarmTest.php` with two real agents and a 10 s server outage; the offline cap and `rate_per_min` changed §4). Before it, E5 done (`agent/src/Guard`: `MemoryGuard` and `Diagnostics`; memory-sized auto targets using the new optional `settings.worker_budget_mb`, pressure/swap back-off, critical worker kills with `memory` results, recovery, self-pause after 3 kills in 10 min, previous-boot OOM events, non-blocking diagnostics; §4.3 changed for the derived budget). Before it, E4 done (`agent/src/Workers`: `Pool`, `Work`, `Outbox`, `WorkerProcess`, `WorkerSpec`; `agent/src/Tasks` and `curl_multi`, so no HTTP call or bundle stops the loop; `cancel_jobs`, `drain`, `undrain`; §4.3's lease reply gained `attempt`; only the game being played is blamed for a crash; E3's `vendor` link replaced by hard links, see §7.2; checked with 5 real Nemesis games on the Mac). Before it, E3 done (`agent/src/Workspace`: `Workspaces` (`ensure`, `ready`, `gc`, `purge`, `checkDisk`) and `WorkspaceException`; `HttpClient::download` and `ServerApi::download` with `Range` resume; `Requirements` moved from `server/` to `common/`; the heartbeat's `projects_ready` is filled, `purge_workspace` works, a short disk is an event; no contract changed). Before it, E2 done (`agent/src/Mysql`: `MysqlManager` (start, stop, restart, health every 10 s with a restart after 3 misses), `MysqlLocator`, `MysqlPaths`, `MysqlBinary`, `MysqliProbe`; `botfarm-agent mysql start|status|stop|restart`; `run` starts MySQL if none answers and handles `restart_mysql`; enroll sends `mysql_version`; `System` gained `kill`, `isDir`, `isExecutable`, `ensureDir`, `deleteFile`; no contract changed). Before it, E1 done (`agent/src`: `Agent` loop with heartbeat every 5 s, backoff 1…30 s, the goodbye on SIGTERM/SIGINT; `Metrics\MetricsCollector` + `Parse` for Linux `/proc` and macOS `sysctl`/`vm_stat`/`ps`, `HostSampler` for WSL's Windows memory; `Cli\AgentCli` with `enroll|run|status`; `agent/bin/botfarm-agent`; no contract changed). Before it, D3 done (in the Nemesis repo: `botfarm.json`; `composer.json` path repo `../bga-botfarm/packages/bot-kit`; `RandomPlayTest` through `FarmCases`, `MemoryHygiene`, `FarmResults` + `FailureReport`; `BotRuns::entry`; §4.2 gained `entry.branches`, which `Exporter::lines` writes out). Before it, D2 done (`packages/bot-kit`: `FailureReport::fromThrowable` builds §4.6 from an exception and the game's context; `MemoryHygiene`: `afterMove`, `startGame`, `peakMb`). Before it, D1 done (`packages/bot-kit`: `FarmCases`, `FarmResults`, `JobFile`, `Cli`, `bin/botfarm-kit list`; its own `composer.json`, no dependency on the rest of the repo). Before it, C4 done (`server/src/Export`: `Exporter`; `server/src/Import`: `Importer`, `LegacyFailure`;
`farm export|import`; the ticker exports every tick; §4.1 gained `results.import`). Before it, C3 done (`server/src/Runs`: `RunService`, `GameLister`/`ProcessGameLister`, `RunOptions`; `farm run|stop|pause|resume`). Before it, C2 done (`server/src/Bundles`: `Snapshotter`, `Bundler`, `CodeBundles`, `Pruner`;
`Api/BundleApi` serves the two download URLs). Before it, C1 done (`server/src/Projects`: `Manifest`, `SplitExpression`, `ProjectRegistry`;
`farm project add|list|show|refresh`; §4.1 gained its validation and defaults). Before it, B5 done (`server/src/Service`: `Ticker`, `Serve` (one `php -S` per
address), `ServerCli` (`bin/botfarm-server start|stop|status|install-launchd|uninstall-launchd|
serve|tick`), `Caffeinate`, `Launchd`; `Notify` interface; `/` placeholder; D-BF-11 extended to
sleep, §4.4 and §4.7 updated). Q-BF-1…Q-BF-5 answered 2026-12-05 (§11). Q-BF-11 answered 2026-12-06. The **Milestone 1** check with Pavel (§12) was done before E5. (G5 goes with J.)

**Current position:** H2 is built: `agent/install/install.sh`, the systemd user unit, `GET /install.sh` and `/install/release/…` (§9.2, *As built (H2)*; §4.3 gained the second). It works on `dell` (WSL, not a clean distro); clients use the Mac's Tailscale address now, not its name. H3 is dropped (Pavel, 2026-12-24): `dell` runs Ubuntu of its own instead of WSL (`doc/NETWORK.md` §6). H4 is postponed too (Pavel, 2026-12-24): he doesn't want the bot to run on the Mac. J1 is built (§10, *As built (J1)*), and waits for Pavel's checks: a night run from the dashboard on `dell`, and the mapped notes. J1b (51st State) is built too. J2 (Robinson) is built (§10, *As built (J2)*), and waits for Pavel: a push of this repo before Robinson's (its CI clones the kit from here), and the mapped notes. J3 is built: `doc/ADDING_A_PROJECT.md` (§10, *As built (J3)*), and waits for Pavel to read it. J3c (Bomb Busters) is built (§10, *As built (J3c)*), and waits for Pavel: a night run. H7 is built (§9.3, *As built (H7)*), and waits for Pavel: restart the server, publish the agent, set the start times, switch each laptop off once from its page, and a week without going to the attic. H6 is built (§9.3, *As built (H6)*), and done: `lenovo`, `dell` and `msi` came back by themselves (2026-12-25). H5 is built (§9.3, *As built (H5)*), and done: `lenovo` and `dell` came back by themselves twice, and so did `msi` from sleep (2026-12-25). J3b (Trickerion and Andromeda's Edge: their scripts stay): Trickerion is built (§10, *As built (J3b, Trickerion)*), and waits for Pavel's commit there; Andromeda's Edge is done by Pavel with Claude there. The last step of BF is J5: the bot goes into kw-boilerplate. It is planned (§10, *J5*; four commits). J5a (the example game ends), J5b (the bot, `tools/bot/`) and J5c (`botfarm.json`, the commands, the texts) are built in kw-boilerplate (`128787b`), and J5d is done: the proof on a real client, and `farm project remove`, which deleted its trial project. J5 is complete. Before H2, H1 is built; its spike passed (a WSL restart, a Windows reboot, 11 min and a night of sleep) (§9.1, `doc/NETWORK.md` §5): `botfarm-server doctor`, `doc/NETWORK.md`, the heartbeat's `time` (§4.3). Before it, G4 is built: `farm cluster replay` and the cluster page's Replays panel (§10, *As built (G4)*; §4.7 gained `jobs.env`, migration 004; §4.9 gained `replays` and the command). Publish the agent before the first replay. Pavel's check is still to do: a real replay with an agent. Still to do from before: G3's check (notes and a merge from the page), F5's (`kill -9` of an agent) and F4's (changing max workers with a real agent).

---

## 0. How to use this plan (for every Claude instance)

1. **Read first:** §0–§4 in full, the section of your block (§5–§10), your row in §12, and every
   file your row lists under "Read before". Files in the game repos are named by path from
   `~/BGA/<repo>/`.
2. **Never `git commit` or `git push`.** Stage with `git add` (always add new files in the same
   turn). Finish by saying what changed, what is staged, and what Pavel should check by hand.
3. **Tests come with the commit.** Every commit adds PHPUnit tests for what it builds, and runs
   `composer test` and `composer phpstan` until they are green. The "Done when" column of §12 is the
   acceptance check. Say which parts you could not check yourself (a WSL-only path, a second
   computer).
   **Coverage: close to 100 %.** Pavel wants almost full line coverage of `server/src`,
   `agent/src`, `common/src` and `packages/bot-kit/src`. Check it with `composer coverage`
   before finishing. An uncovered line is a missing test, unless it can't run in a unit test (it
   starts a real process, needs a real MySQL, or probes WSL or Windows). Keep such code thin, behind
   an interface the tests fake, and list what stays uncovered, and why, in the summary.
4. **Instrument, don't guess.** When something behaves unexpectedly on a real client, add a log
   line or a probe and look. Don't reason it out. (§1 is what guessing cost: the first two
   diagnoses of the freeze were wrong.)
5. **Port, don't reinvent.** Several pieces exist already in the game repos, debugged the hard way
   (SSH quirks, WSL keep-alive, MySQL in RAM, the GC fix). Each section says what to port from
   where. Read the original and keep its comments' reasons in the new code.
6. **The contracts in §4 are fixed.** If a commit needs a contract changed (an endpoint, a table, a
   manifest key), change §4 of this plan in the same commit and say so in the summary.
7. **Questions.** If something in your row is unclear or contradicts the code, stop and ask Pavel.
   Don't pick silently.

---

## 1. Why: what happened, and what it taught

The bot already runs on another computer: `composer bot-remote` in Nemesis and Robinson
(`tools/tests/Game/BotRemote.php`, 715 lines). It works over SSH: a working-tree snapshot is
git-pushed to a clone there, then ParaTest is launched with `setsid`, and `sync` brings
`runs.jsonl` lines and failure files back. It has these problems:

| Problem | Seen | Consequence for Botfarm |
|---|---|---|
| **Copied per project.** Harness and bot files exist in 3 repos (Nemesis, Robinson, Bomb Busters) and a 4th is coming. `Db.php`, `DbState.php`, `Jsonc.php`, `bga_tables.sql`, `bootstrap.php`, `paratest-timed.php` are identical; `BotRemote.php` differs by 84 lines, `BotRuns.php` by 70, `start-db.sh` by 27–49. Each fix has to be ported by hand (the 2026-12-05 fix still isn't in Robinson). | 2026-12 | One repo. Game repos depend on it (§6.1, §10). |
| **The laptop froze for hours, night after night.** ParaTest builds one data set per game: 5000 seeds × 5 = 25,000 test objects, all held by PHPUnit. PHP's GC frees little each run, so it raises its threshold (30,001 → 100,001) and per-move cyclic garbage piles up. Workers grew to ~450 MB each; 16 of them overflowed WSL's 7.9 GB, and Linux swapped onto the vhdx (the "System" process at 450 MB/s on Windows). The WSL kernel journal (`journalctl -b -1 -k`) showed page allocation failures with swap full. Fixed in Nemesis with `RandomPlayTest::GC_EVERY = 25` and `--max-batch-size=20`: PHP flat at 2.87 GB after 55 min, where it had been 5.6 GB at 30 min. | 2026-12-05 | **No giant data provider ever again**: the agent gives each worker process a small batch of games and then a fresh process (§4.4). The **agent watches memory itself** and backs off before the kernel has to (§7.2). |
| **Nobody saw it.** The run was "playing" for hours and only 100 games came back. Checking meant SSH plus `ps`, and SSH hung when the laptop was thrashing. | 2026-12-05 | Heartbeats with memory, swap and the RSS of PHP and MySQL, every 5 s, to a dashboard. "Lost" shows within a minute (§4.3, §8). |
| **Seeds picked from a stale log.** `new:N` reads the Mac's `runs.jsonl`. When a sync failed, the next run replayed seeds the laptop had already played. | 2026-12-05 | The server is the only record of what was played. Seeds are picked there (§6.3). |
| **SSH on Windows is fragile.** cmd.exe cuts the command line at 8191 characters. Quotes get mangled, so scripts go over as base64. `-t` loses output. `pkill -f` over SSH kills its own session. scp hangs. A `wsl.exe` has to be started through WMI just to keep the distro awake. | 2026-11/12 | Clients make outbound HTTP calls only. The agent is a systemd service inside WSL. SSH is kept for emergencies only, over Tailscale (§9). |
| **A computer abroad has no public address.** Neither does the Mac. | upcoming | Tailscale on every machine: a private network where every machine reaches every other, through NAT, with no ports opened (§9.1). |
| **`doc/test-failures.md` doesn't scale.** It is hand-written in each repo and grows to many MB, so it can't be read. 1,084 failure files sit in Nemesis alone (49 MB in `tools/bot-runs/`). `tools/replay-failures.sh` greps them. | 2026-12 | A failures database: every failure is stored and grouped into clusters, and each cluster has a status, notes, the code it was fixed in, and a replay button (§10). |

Numbers measured this session, for sizing:
- A game makes ~13,000 queries. MySQL runs native, not in a container: a round trip is 0.03 ms
  natively, 0.2–0.35 ms in a container.
- Twice as many workers as threads is fastest, because a game waits on MySQL between requests: 16
  games took 173 s with 2× workers and 222 s with 1×.
- At `-p 2` a game takes ~25 s of one worker on average (86 games in 1079 s). Branch games are much
  longer.
- MySQL's RSS levels off at ~1.6–1.7 GB with a 1 GB buffer pool. With `GC_EVERY`, a worker's RSS
  stays at ~150–190 MB.
- MySQL's data on an old SSD hit flush stalls of up to 197 s. Its datadir lives in `/dev/shm` on
  Linux now (`tools/harness/start-db.sh`).

---

## 2. What it is

```
                 Pavel's Mac  (Tailscale: mac.<tailnet>.ts.net)
 ┌───────────────────────────────────────────────────────────────────────┐
 │  farm CLI ─────────┐                                                   │
 │  (farm run …)      ▼                                                   │
 │               botfarm server  ── php -S :8787 (router.php) ──┐         │
 │               ├─ SQLite (state.db: runs, jobs, results,      │         │
 │               │   failures, clusters, clients, metrics)      │         │
 │               ├─ bundles/ (code + vendor tarballs)           │         │
 │               ├─ ticker (leases, offline detection, alerts)  │         │
 │               └─ export → ~/BGA/<game>/tools/bot-runs/       │         │
 │                                                              │         │
 │  browser: http://localhost:8787  (dashboard)  ◀──────────────┘         │
 │  agent (optional: the Mac is a client too)                             │
 └───────────────────────────────▲───────────────────────────────────────┘
                                 │ HTTPS-free HTTP inside the tailnet (WireGuard-encrypted)
         ┌───────────────────────┼─────────────────────────────┐
         │ outbound only         │                             │
 ┌───────┴──────────┐   ┌────────┴─────────┐          ┌────────┴─────────┐
 │ attic laptop     │   │ computer abroad  │          │ …                │
 │ Windows + WSL    │   │ no public IP     │          │                  │
 │  botfarm-agent   │   │  botfarm-agent   │          │                  │
 │  (systemd)       │   │                  │          │                  │
 │  ├ MySQL 8.4.4   │   │  ├ MySQL         │          │                  │
 │  │ (/dev/shm)    │   │  ├ workers ×N    │          │                  │
 │  ├ workers ×N:   │   │  └ workspaces    │          │                  │
 │  │ phpunit on a  │   └──────────────────┘          └──────────────────┘
 │  │ batch of games│
 │  └ workspaces/   │   projects allowed per client: nemesis, robinson, …
 └──────────────────┘
```

- **Server** (`server/`, PHP 8.4): the only state. Agents never talk to each other.
- **Agent** (`agent/`, PHP 8.4 CLI daemon): it enrolls, sends a heartbeat every 5 s, leases jobs,
  runs MySQL and the workers, uploads results and updates itself.
- **Kit** (`packages/bot-kit/`, a Composer package): the small piece inside each game repo. It
  lists a run's games, plays a batch of them under PHPUnit, and writes each result as one JSON
  line. Shipped to clients inside the code bundle's `vendor/`.
- **Harness package** (`packages/harness/`, block K, later): the fake BGA and the MySQL helpers
  shared by every game. Until block K, each game keeps its own harness. Botfarm does not depend on
  it.
- **CLI** (`bin/farm`): the same actions as the dashboard, plus JSON output for Claude.
- **Dashboard**: server-rendered HTML and vanilla JS, polling a JSON endpoint every 2 s.

The **unit of work is one game**: a PHPUnit data set such as `5p coop, seed 7` of
`RandomPlayTest`, on one exact code. A **run** is the set of games for one project on one code,
created by `farm run` or from the dashboard. Several runs, for several projects, can be active at
once. Each client takes jobs only from the projects it is allowed (§4.5).

---

## 3. Decisions

### D-BF-1 · PHP everywhere, no framework

Server, agent, CLI and kit are all PHP 8.4. Reasons: Pavel reads and maintains PHP; every client
needs PHP anyway, since the games are PHP; the code that already exists (BotRemote, BotRuns,
start-db, setup-bot-linux) ports directly. Dependencies: `ext-pdo_sqlite`, `ext-curl`,
`ext-pcntl`, `ext-posix`, `ext-zlib`/`ext-phar` for tarballs. Dev only: `phpunit/phpunit ^12` and
`phpstan/phpstan` (level 8, strict rules for new code). **No** Laravel, Symfony, ReactPHP or Node
build step.

*Rejected:* Go for the agent (a single static binary, easy to self-update). It would be nicer for
distribution, but it means a second language for Pavel, and the agent still has to drive PHP and
MySQL on every client. Self-update works fine for a directory of PHP files (§7.7).

### D-BF-2 · SQLite on the server, one file

`~/.botfarm/server/state.db`, WAL mode, `busy_timeout=5000`, `foreign_keys=ON`. One writer at a
time is plenty: N clients × one heartbeat every 5 s, plus results. The 25,000 jobs of a run are
inserted in one transaction, 500 rows per statement. A failure's text is stored gzip-compressed.

### D-BF-3 · HTTP polling, no websockets

Agents call the server: a heartbeat every 5 s and a lease when they have capacity. Commands for the
agent ("stop these jobs", "update", "drain") ride back on the heartbeat reply, so the longest a
command waits is 5 s. The dashboard polls `/api/ui/state` every 2 s with an ETag. Polling keeps
`php -S` workable: no request stays open. `PHP_CLI_SERVER_WORKERS=8` is enough for one user and a
handful of clients.

### D-BF-4 · Tailscale is the network

Every machine (the Mac, each client, and Pavel's phone if he wants) joins Pavel's tailnet (free
personal plan). The server binds to `127.0.0.1` and the Mac's Tailscale address only, never to the
LAN or the internet. Tailscale handles NAT on both sides, so the computer abroad needs nothing
opened. It also gives:
- stable names (`attic-laptop.<tailnet>.ts.net`), so BotRemote's host-key LAN scan is not needed;
- **Tailscale SSH** into any client for emergencies. This answers "connect to it and see it": the
  dashboard shows the exact `ssh` command for each client.

On top of that, every agent call carries a per-client bearer token (§4.3). Being on the tailnet is
not enough to post results.

*Rejected:* port-forwarding on the home router (it exposes the server, and the Mac's LAN address
changes); a Cloudflare tunnel (public by default and extra moving parts); a reverse SSH tunnel from
each client (fragile, and the same SSH pains as today).

### D-BF-5 · A worker is a short-lived PHPUnit process on a small batch

The agent writes a batch of up to `batch_size` games (default 10, set in the manifest) to a file.
It starts the project's worker command (normally `phpunit … --filter RandomPlayTest`) with
`BOTFARM_JOBS=<that file>`. The test's data provider, through the kit's trait, yields exactly those
games. When the batch is done the process exits, and the next batch gets a new process. So:
- the data provider never holds more than 10 data sets, and memory can't build up across games
  (the root cause in §1);
- the game code and its PHPUnit assertions stay as they are: the bot still runs locally with
  `composer bot`;
- per-game crash isolation is good enough: a fatal error loses at most the rest of a batch, and
  those games are re-queued (§7.4);
- process start costs ~0.3–0.5 s per batch (bootstrap plus claiming a harness schema), which is
  under 0.5 % of ten ~25 s games.

ParaTest is not used by the farm. The agent is the parallel runner.

### D-BF-6 · The code bundle carries `vendor/`

The server packs two tarballs per code: **src** (the snapshot's tree, as BotRemote sends it today:
tracked plus untracked-not-ignored files, minus the manifest's `bundle.exclude`) and **vendor**
(the Mac's `vendor/` with symlinks dereferenced, keyed by `sha1(composer.lock + kit version)`, so
it is cached across runs). Clients need neither Composer nor GitHub access. The kit can be a
Composer *path* repository pointing at `../bga-botfarm/packages/bot-kit` on the Mac (D-BF-9).
Everything in vendor is pure PHP (phpunit, paratest, the kit), so it runs on any client with the
required PHP. Composer's `platform_check.php` still guards the version.

### D-BF-7 · The server is the record; the game repo gets an export

Every result goes into `state.db`. For compatibility (`composer bot-report`, `bot.php`'s report,
the replay commands, existing habits), the server also **exports** each result to the project's
own `tools/bot-runs/runs.jsonl`, in today's line format, with `client` and `job` added. A failed
game's text goes to `tools/bot-runs/failures/…txt` under today's path pattern. Export runs as
results arrive (the server is on the same Mac). If the repo path is missing it waits, and the
dashboard's **Sync** button (§8.3) runs it on demand. "Sync" also asks every agent to upload its
spooled results at once (§7.6).

### D-BF-8 · Failures live in a database, clustered

This replaces `doc/test-failures.md` in every repo. Each failed game stores a structured failure
(§4.6). A **signature** groups failures into **clusters**. A cluster has a status, Markdown notes
with history, links to commits and bug ids, the code it was fixed in, and a **Replay** action that
plays every failed game of the cluster again on current code. Claude works through the CLI
(`farm failures --json`, `farm cluster note …`), never through a growing Markdown file (§10).

### D-BF-9 · Repo layout

```
bga-botfarm/
  bin/farm                    CLI (server-side commands; runs on the Mac)
  bin/botfarm-server          start | stop | status | install-launchd | uninstall-launchd | serve | tick
  server/                     namespace Botfarm\Server
    public/router.php         php -S entry
    src/Http/ Store/ Api/ Ui/ Scheduler/ Bundles/ Export/ Failures/ Notify/
    templates/ assets/        dashboard HTML/CSS/JS (no build)
    migrations/NNN_*.sql
  agent/                      namespace Botfarm\Agent (also shipped to clients as a release)
    bin/botfarm-agent         enroll | run | status | self-test
    src/Http/ Metrics/ Mysql/ Workspace/ Workers/ Guard/ Spool/ Update/
    install/                  install.sh, install-windows.ps1, systemd unit, launchd plist
  common/                     namespace Botfarm\Common: protocol DTOs, CodeId, Seeds, Json
  packages/bot-kit/           composer package kuwizard/bga-bot-kit (namespace Botfarm\Kit)
  packages/harness/           block K
  tests/                      Server/ Agent/ Common/ Kit/ Integration/
  doc/PLAN.md                 this plan
  doc/PROTOCOL.md             §4, kept in step with the code
  CLAUDE.md                   working agreements for the repo (copied from §0)
```

One Composer root for server, agent, common and tests. `packages/bot-kit` has its own
`composer.json`, since game repos require it. It has no dependency on the rest of the repo: the
kit must never pull the server into a game's vendor.

### D-BF-10 · Names

- Run ids are `<project>/<YYYYMMDD-HHMMSS>`. The time part is exported to the game as `BOT_RUN`,
  as today.
- Client names come from the installer (`attic-laptop`), with a free-text "location" label.
- Code ids keep today's format, `<commit10>` or `<commit10>+<8 hex>`. The hash now comes from
  the snapshot tree (`git write-tree` on the temporary index) instead of `git diff HEAD`, so an
  untracked new file changes the id too: today it doesn't, although the file is shipped. The
  change is noted in each game's README when it migrates (J1).

---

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

---

## 5. Block A · Foundations

**A1 · Repo skeleton.** `composer.json` (PHP `>=8.4`; `ext-pdo_sqlite`, `ext-curl`, `ext-pcntl`,
`ext-posix`, `ext-zlib`; dev deps PHPUnit 12 and PHPStan; autoload `Botfarm\Server\` →
`server/src`, `Botfarm\Agent\` → `agent/src`, `Botfarm\Common\` → `common/src`). Scripts `test`
and `phpstan`. Add `phpunit.xml`, `phpstan.neon` (level 8, all of `server/src agent/src
common/src packages/bot-kit/src`), and `.gitignore` (`vendor/`, `.phpunit.cache`, `var/`).
`CLAUDE.md` gets §0 rules 2–7 plus "Pavel commits; never `git stash` on a dirty tree; never
`error_log()`: log through `Botfarm\Common\Log`". Also `README.md` (what it is, a link to
`doc/PLAN.md`) and `doc/PROTOCOL.md` (§4 copied verbatim). One smoke test.

**A2 · Common.** `common/src`:
- `Json` (encode/decode with flags, throws `JsonException` with context);
- `Clock` (an interface plus `SystemClock` and `FrozenClock` for tests; every time read in server
  and agent goes through it);
- `Seeds` (port `BotRuns::parseSeeds` and `bot.php`'s `compactSeeds` exactly, plus a `newSeeds`
  helper that takes a set of played seeds);
- `CodeId` (parse/format `<commit10>[+<8hex>]`);
- `Log` (JSON lines to a file, levels, `context` arrays; the agent forwards warnings and errors as
  heartbeat events);
- `Protocol\*` DTOs for every body in §4.3 and §4.2, with `fromArray()` (validates types, rejects
  unknown keys in the strict DTOs) and `toArray()`. Strict validation makes a bad agent fail loudly
  instead of corrupting the DB.

Tests: a round trip for each DTO, the seed specs from `BotRuns` tests and edge cases (`1-3,7`,
ranges of size 1, 5000 seeds compacting to `1-5000`), and CodeId.

---

## 6. Block B/C · Server

### 6.1 B · Core

**B1 · Store.** `Store` (PDO SQLite; `transaction(callable)`; PRAGMAs from D-BF-2;
`Store::open($path)` creates the directory). `Migrator` applies `server/migrations/NNN_*.sql` in
order and records them in `server_meta`. Migration 001 = §4.7. Repositories, one class per
aggregate (`Projects`, `Codes`, `Runs`, `Jobs`, `Results`, `Clients`, `Commands`, `Events`,
`Metrics`): only SQL lives here, and no rules. Tests: in-memory SQLite, migration idempotence, a
bulk insert of 25,000 jobs in under 2 s (assert it, it is the run-creation path).

**B2 · HTTP kernel.** `server/public/router.php` serves `assets/` as static files and sends
everything else to `Kernel::handle(Request): Response`. A small `Router` (method + pattern →
handler). `Request` (from globals, or built by hand in tests) and `Response` (json/html/file/stream
with headers). `Auth`: the agent bearer token is checked against `clients.token_hash` (sha256, with
`hash_equals`); UI requests are allowed from `127.0.0.1` and from the Tailscale address range
`100.64.0.0/10`, with no password (Q-BF-5). Errors become §4.3's JSON shape, and
every exception is logged with a request id. Tests drive `Kernel` in-process; there is no real
socket in unit tests.

**B3 · Enrollment, heartbeat, commands.**
- `farm enroll-token [--ttl 24h]` prints a one-time token and the install one-liner (§9.2).
- `/enroll` consumes the token and creates the client with default settings
  `{max_workers: null (= auto), projects: ["*"], paused: false, mem_floor_pct: 12, offline_buffer_min: 10}` (60 until 2026-12-25: an hour was too much, Pavel).
- `/heartbeat` stores `last_seen`, `last_heartbeat` and the metrics rollup (upserting the current
  minute's row, with `games` accumulated from results), events, and lease extensions (§4.4). It
  returns settings, unsent commands (marked `sent_at`) and `agent_target`.
- A heartbeat with `goodbye` follows §4.3's "The goodbye": for `shutdown`, it releases the client's
  leases and sets the client offline; for `restart`, it extends the leases once and records
  `restarting_until = now + 2 min` in `clients.last_heartbeat`. No new column or migration is
  needed. `AgentState` gains `Stopping`, and `HeartbeatRequest` an optional `goodbye`
  (`GoodbyeReason` enum: `shutdown`, `restart`): a contract change made in B3, with §4.8 and
  PROTOCOL.md updated to match.
- `/ack` records outcomes. `ClientStatus::of(client, now, serverStartedAt)` implements §4.3's
  statuses.

Tests: every status boundary, re-enrolling with a used token, a heartbeat from a retired client
(401), commands delivered exactly once with redelivery when unacked after 60 s; a `shutdown`
goodbye (leases released at once, status `offline`, a `client_stopped` event and no alert); a
`restart` goodbye (leases kept, `restarting` for 2 min, then `lost` if the agent doesn't return); a
heartbeat after a goodbye bringing the client back `online`.

**B4 · Queue.** `Scheduler::lease(client, want)` implements §4.5, in one transaction:
`UPDATE jobs SET state='leased', client_id=?, attempt=attempt+1, lease_until=? WHERE id IN (…)
AND state='pending'`, after choosing the ids, and it checks the changed-rows count. `Results::ingest`
applies §4.4, all of it: late results, duplicates, errors and retries, and memory errors not
counting as attempts. It creates the `failures` row (clustering is wired in G1; until then
`cluster_id` is null) and marks the result for export. `Runs::refreshStatus`. Tests (the core of
the server, so be thorough): two clients sharing one run; two runs of different projects with
clients restricted per project; priority; fair share; requirements mismatch; lease expiry;
the 2-min start grace; a late result after a re-lease; a duplicate that differs; three crashes
leading to `error`; cancel; pause.

*As built:* repositories stay SQL-only (B1), so the rules live in `server/src/Scheduler`:
`Scheduler::lease` and `Scheduler::expireLeases` (the ticker, B5, calls it with the server's start
time), `ResultIngest::ingest` (the `Results::ingest` above) and `RunLifecycle` (`refresh`, the
`Runs::refreshStatus` above, plus `pause`, `resume` and `stop`, which C3 and F1 call). The
signature of §4.6 is computed already (`Failures\Signature`), since `failures.signature` is NOT
NULL; G1 builds the clusters on it. A failure's text is stored as a real BLOB (`Store\Blob`).

**B5 · Ticker and service.** `bin/botfarm-server start` launches `php -S <bind>:8787
server/public/router.php` with `PHP_CLI_SERVER_WORKERS=8`, plus `bin/botfarm-server tick`, a loop
every 5 s that:
- expires leases and refreshes run statuses;
- turns `lost` into `offline` and writes `client_lost`/`client_back` events;
- prunes metrics older than 14 days and events older than 30;
- holds or releases `caffeinate -is` (spawned and killed by pid, D-BF-11);
- calls `Notify` (§8.5).

Also `stop` and `status`. `install-launchd` writes `~/Library/LaunchAgents/dev.botfarm.server.plist`
(and `…ticker.plist`), with `KeepAlive` and logs in `~/.botfarm/server/logs/`. The bind address is
`127.0.0.1` plus the address from `tailscale ip -4` when Tailscale is present (D-BF-4). Tests: the
ticker logic against a `FrozenClock`. Process management is checked by hand: Pavel runs `start`,
`status`, `stop`.

*As built* (`server/src/Service`, Pavel's answers of 2026-12-05):
- **One `php -S` per address.** One `php -S` listens on one address only, so `serve` is a small
  supervisor: one listener per address (each with 8 workers), started again with backoff (1 s up
  to 30 s) when it exits, and the addresses looked up again every minute (Tailscale may come up
  after the server at boot). `start` and launchd run `serve` and `tick`, both in the foreground.
- **Listeners are stopped by process group.** A SIGTERM to the `php -S` master leaves its workers
  serving as orphans (seen by hand). Each listener runs in a group of its own (`posix_setsid`,
  then `pcntl_exec`), and stopping signals the group. `stop` also kills listeners left behind by a
  `serve` that was killed, using their pids from `server_meta`.
- `php -S` runs with `-q` (no line per request) and `error_log=logs/php-errors.log` (fatal errors
  are still kept).
- Without the plists, `start`/`stop`/`status` use pid files in `~/.botfarm/server/run/`. With them,
  they go through `launchctl`. `install-launchd` also loads the jobs; `uninstall-launchd` removes
  them. The plists name the `php` on the PATH (`/opt/homebrew/bin/php`), not the versioned
  `PHP_BINARY`, so they survive `brew upgrade php`.
- **Sleep counts as a start** (D-BF-11): a gap of over 60 s between ticks resets `started_at`.
- `caffeinate -is -w <ticker pid>`: it exits by itself if the ticker dies.
- The ticker writes `client_lost` when a client becomes lost and `client_back` when it returns. It
  writes no event when lost turns into offline after 30 min. It reads the last of the two from
  `events`, so a restarted ticker doesn't repeat one. Pruning runs hourly, not every 5 s.
- `Notify` is an interface (F5 built the real one, `Alerts`). The ticker calls
  `afterTick()` once its events are written.
- `/` is a placeholder page until F2; `status` probes it.
- Overrides for tests and a second server: `BOTFARM_SERVER_PORT`, `BOTFARM_SERVER_BIND`.

### 6.2 C · Projects and code

**C1 · Project registry.** `farm project add <path>` reads and validates `<path>/botfarm.json`
against §4.1 with a hand-written validator that gives clear messages, and stores it. `farm project
list|show|refresh <name>` (refresh re-reads the manifest; runs keep the manifest they started with,
copied into the run at creation). Tests: valid and invalid manifests, every message.

*As built* (`server/src/Projects`):
- `Manifest::parse` validates and fills defaults (§4.1, "Validation and defaults"). It reads through
  the protocol `Reader`, so a message starts with the bad field's path:
  `botfarm.json.bot.batch_size: expected at least 1, got 0`. The first problem found is reported.
- `SplitExpression::parse` reads `results.splits` into conditions; F3 evaluates them.
- `ProjectRegistry` (`add`, `refresh`, `get`, `all`) stores the repo's real path and the validated
  manifest. Nothing is stored when validation fails. A refresh can't rename a project (runs and jobs
  refer to the name) and says which top-level keys changed.
- `farm project add <path>|list|show <name>|refresh <name>`, each with `--json`. A project problem
  exits 1 with just the message; a bad command line exits 2 with the usage.
- `farm project refresh <name> --path <new-dir>` re-points a project whose repo moved; its runs,
  failures and clusters stay attached. `project remove` was left out on purpose at first, as a
  project's history hangs off its id (Pavel, 2026-12-05). He asked for it on 2026-12-24, for trial projects: §10, *As built (J5d)*.

**C2 · Code bundles.** `Snapshot::take(repoPath): {commit, tree, code}`. Port
`BotRemote::snapshot()` (a temporary index copied from the real one, `add -A`, `write-tree`,
`commit-tree -p HEAD`); the real index is never touched. Code id per D-BF-10.
`Bundler::src(project, snapshot)` runs `git archive --format=tar <commit>`, filtered by
`bundle.exclude` (pathspec `:(exclude)`), gzipped, to `~/.botfarm/server/bundles/<project>/<code>/src.tar.gz`
with its sha256. `Bundler::vendor(project)` hashes `composer.lock`, plus the kit's version read from
`vendor/composer/installed.json`, into the key. A missing key is built with `tar -czhf` (`-h`
dereferences the kit's path-repo symlink) from the Mac repo's `vendor/`; `vendor/bin` proxies have
to keep working (check `vendor/bin/phpunit` runs from the extracted tree). Bundles are kept for codes
of the last 10 runs per project, and vendors still referenced. Endpoints from §4.3 stream the file
with an ETag. Tests: a temporary git repo fixture covering untracked files included, ignored files
excluded, `exclude` honoured, the index left unchanged, and the same tree giving the same code id.
Measure Nemesis's src and vendor sizes and write them here.

**C3 · Runs.**
`farm run <project> [--seeds new:5000|1-20|…] [--env K=V]… [--only '<regex on name>'] [--clients a,b] [--priority N] [--weight W] [--offline-hours H] [--replace] [--note "…"]`:
1. snapshot and bundle (C2);
2. `seeds`: `new:N` picks the N lowest seeds this project has never played on any code, from
   `jobs` plus imported history (C4). This is the same rule as `BotRuns::newSeeds`, but the server
   is the source;
3. enumerate the games by running the manifest's `list` in the Mac repo with `BOT_SEEDS=<compact>`,
   and keep the lines whose name matches `--only`;
4. insert the run and its jobs;
5. `--replace` stops the project's other active runs first (today's behaviour of starting a remote
   run). Without it, both runs share the clients.

It prints the run id, the game count, and the dashboard URL. `farm stop|pause|resume <run>`.
`RunService` holds all of this; the CLI and the UI (F1) both call it. Tests: run creation with a
fake `list` command, `new:` excluding played seeds, `--only`, `--replace`.

*As built* (`server/src/Runs`, `Cli/Farm`):
- `RunService::create(RunOptions)` does the five steps in this order, so a failure leaves nothing
  behind: validate options; pick seeds; list the games (`GameLister`) and apply `--only`; bundle
  (`CodeBundles::prepare`); `--replace` stops the project's other `queued`/`running`/`paused` runs
  (`Runs::activeIds`); insert the run and its jobs in one transaction; `Pruner::prune`.
- `new:N` takes the N lowest seeds not among the project's jobs of **any state but `cancelled`**
  (`Jobs::playedSeeds`): a cancelled game never ran, a pending one is another run's claim. C4's import
  lands in the same table, so it counts without more code. A spec is `7`, `3,9`, `1-20`, `1-3,7`
  (reversed ranges count down, as in the game repos), at most 100,000 games. The default is seed 1,
  as `bot.php`. The run stores the compact spec of the games it really has (after `--only`).
- **Two runs created at once don't share `new:` seeds** (2026-12-25): listing and bundling take seconds, so the seeds are
  checked again in the transaction that inserts the run, and picked anew if another run took one meanwhile (at most
  `RunService::MAX_PICKS` times, then an error). `--replace`'s stops are in that transaction too, after the check.
- `ProcessGameLister` runs `bot.list` in the repo on the Mac (not the bundle) with `BOT_SEEDS=<compact>`,
  the manifest's `bot.env`, then the run's `--env`. Every output line must be `{"name","data","seed"}`;
  a stray line (PHPUnit's banner) is an error naming the line.
- `--only` is a regex on the game's name, written without delimiters (it is wrapped in `~…~u`).
  `--env` keys must be in `bot.env_allowed`; `--clients` names must be enrolled and not retired.
- Run id is `<project>/<YYYYMMDD-HHMMSS>`; a second run in the same second takes the next second.
  The URL printed is `$BOTFARM_SERVER_URL` (or `http://localhost:8787`) plus `/runs/<id>`, F3's route.
- `farm stop|pause|resume <run>` go through `RunLifecycle`; a change that doesn't apply says the run's
  status (`Cannot pause nemesis/…: it is paused`). `RunService` is what F1's UI actions will call.
- **Not done, flagged for Pavel:** C1 says a run keeps the manifest it started with, "copied into the run
  at creation". §4.7's `runs` table has no column for it, so nothing is copied: the scheduler still
  reads the project's current manifest. Say if it should be a migration 002 (`runs.manifest`) with
  the scheduler reading it.

**C4 · Export and import.**
- `Exporter::pending()` appends each un-exported result's `entry` (plus `client` and `job`) to
  `<repo>/<export_dir>/runs.jsonl`, and writes each failure's `text` to the path today's
  `BotRuns::writeFailure` would give (`failures/<players>p-<variant>-seed<seed>-<code>.txt`; ask the
  kit for the path, which the result line carries as `entry.file`). It stamps `exported_at`, runs
  from the ticker every 5 s, and is idempotent.
- `farm import <project>` loads the existing `runs.jsonl` and failure files into `jobs`/`results`/
  `failures` with `source=import`, under a synthetic run per original `run` value (status `done`).
  So `new:` and clusters see the past, and Nemesis's 17,912 lines and 1,084 failure files are not
  lost. It is idempotent by (run, name, seed, code).

Tests: export format byte-identical to `BotRuns::record` for a pass line and a fail line (take a
real line as fixture), and the import→export round trip.

*As built* (`server/src/Export`, `server/src/Import`, `Cli/Farm`):
- **Contract change (§4.1, PROTOCOL.md): `results.import`.** Importing needs each game's `name` and
  `data` set, and `runs.jsonl` keeps neither: only the game's repo knows how `bot.list` names them.
  So the manifest says it: `{"name": "{players}p {variant}, seed {seed}", "data": ["players", "variant",
  "seed"]}` (Nemesis; `{key}` parts and `data` entries are fields of the line). Null (the default) =
  the project can't import, and `farm import` says what to add. Validated like the rest of the manifest
  (C1), default null. §4.7 gained a comment: `results.client_id` 0 = played before the farm.
- `Exporter::pending()` (per project with an `export_dir`, in rounds of 500): writes each failure's `text`
  to `entry.file` (a relative path inside the repo, or it is not written), appends the lines in one
  `LOCK_EX` write, then stamps `exported_at`. A line is the stored entry (same keys and order, the kit's JSON
  flags) plus `client` (name) and `job` at the end; `Exporter::line` is that function. A result with a
  `job` in its line is the farm's own and `farm import` skips it.
- **A missing repo waits; a write failure is reported and retried.** Neither throws: `pending()` returns
  an `ExportReport`, and `events` gets one `export_waiting` / `export_failed` when the state changes and
  `export_ok` when it recovers (state kept in `server_meta` `export.state.<project>`), so a 5 s ticker
  doesn't repeat it. A crash between the append and the stamp repeats the line on the next call (a
  `new:` seed seen twice is harmless); a line is never lost.
- The ticker runs it every tick (`TickReport.exported`); `farm export [--json]` runs it now (F1's Sync
  will call `Exporter::pending()`).
- `farm import <project> [--json]` (`Importer`): one `done` run per (original `run`, code), id
  `nemesis/20261203-135609@ba2180fb84`, or `nemesis/manual@<code>` for a line with no run. The code is
  part of the id because a seed replays the same game only on the same code and a run has one code (the
  spec's "synthetic run per original `run` value" would have mixed codes in one run). Codes get a
  `codes` row without bundle (`commit_sha` the part before `+`, `tree_sha` ''). **One job per line.**
  The spec's key (run, name, seed, code) would have dropped 5,979 of Nemesis's 19,798 lines: a branched
  game logs the climb and each branch as separate lines with the same seed and name, and
  `bot-report` counts them all (the `Branches` split). So idempotency is by the line's content (`sha1` of
  its JSON, within the run): the same line again is *repeated* and left alone; any other line is a game
  of its own. The run's seeds, total, `started_at`, `finished_at` are recomputed from its jobs, so a
  later import extends it. *(One transaction until 2026-12-24. Now it commits every 0.5 s and pauses 0.15 s: Robinson's 13 s
  in one made the agents' heartbeats and leases fail with "database is locked". Cut off, it is finished by running it again.)*
- An imported result keeps the line as its `entry`, `client_id` 0, `peak_mb` from `peakMB`, and is marked
  exported. A failure is read from `entry.file` (not read if the path isn't a safe relative one), else its
  text is the log's first line (counted as "without their file"). `LegacyFailure` makes the §4.6 fields
  from the first line: `Validate after …` → `validate` (+ rule id `C2` from the text), `Class: message in
  file:line` → `exception` (file relative to the repo's directory name), `the game never ends` → `stuck`,
  anything else → `assertion`. It only knows what Nemesis's log shows; G1 can read `text` again.
- Tests use eleven real Nemesis lines and two real failure files (`tests/Server/Export/fixtures`):
  every line exports back byte-identical (with and without `client`/`job`), and import → export
  round-trips. On the real log (read-only, into a scratch database): 19,798 lines → 19,798 games in 192 runs and 1,095
  failures in 1.1 s; a second import stores nothing (0.2 s); 2,297 distinct seeds played.

*As built* (`server/src/Bundles`, `Api/BundleApi`):
- `Snapshotter::take` ports `BotRemote::snapshot()` minus the `commit-tree`: `git archive` takes a
  tree, and a commit per run would leave a dangling object in the game's repo each time. The code id
  is HEAD's commit10, plus the tree's 8 hex when the tree differs from HEAD's (D-BF-10). A repo with
  no index file works.
- `Bundler::src` is `git archive --format=tar.gz` of the snapshot's tree, with `bundle.exclude` as
  `:(exclude,literal)` pathspecs (`literal`: `star*.txt` is a name, not a glob). The mtime is HEAD's
  commit time, and git's gzip has no timestamp, so the same tree gives the same sha256.
- `Bundler::vendorKey` = `sha1(composer.lock + kit fingerprint)`. The fingerprint is the kit's version
  plus a hash of every file under its install path (`.git`, `vendor` skipped): a path repository's
  version doesn't change when its code does, so the version alone would ship a stale kit. `none`
  without a kit. `Bundler::vendor` is `tar -czhf` of the repo's `vendor/` (`COPYFILE_DISABLE=1`, or
  bsdtar adds `._*` files). Composer's `vendor/bin` entries are real proxy files, so they survive `-h`;
  a test runs one from the extracted tree.
- `CodeBundles::prepare(project)` (what C3 calls): snapshot, `codes` row (reused for the same code),
  src tarball, vendor tarball (reused while its file exists), `setBundle`. Until it ran, the
  scheduler skips the code.
- `Pruner::prune(project)`: keeps the codes of the project's last 10 runs, clears the others'
  bundle columns before deleting their files, then drops vendor tarballs no code points at. C3 calls it
  after inserting a run, so the new code is already kept by its run. `Codes::addVendor` now upserts.
- Downloads: `GET /api/agent/bundle/{project}/{code}/src.tar.gz` and
  `/api/agent/bundle/vendor/{key}.tar.gz`, agent bearer; the file is found through the database, the
  `ETag` is its sha256 (`"…"`), a matching `If-None-Match` gets 304. Pruned or missing: 404.
  `App::create` takes the `BundleStore` as its last argument; without it the routes aren't there.
- **Nemesis, measured 2026-12-06** (excludes of §4.1; it has no kit yet): src 12.21 MB gzipped
  (0.4 s), vendor 1.46 MB gzipped, 14 MB extracted (0.4 s); `vendor/bin/phpunit --version` runs from
  the extracted tree. The kit will add little to vendor.
- Uncovered, and why: three failure branches that need the OS to fail (`tempnam`, `copy` of the
  index, `rename`).

### 6.3 Seeds, again

`new:N` runs on the server **only**. The local `composer bot` (no farm) keeps reading the repo's
`runs.jsonl`. Since the server exports into it, local runs also skip seeds the farm played.

---

## 7. Block D/E · Kit and agent

### 7.1 D · The kit (`packages/bot-kit`, `Botfarm\Kit`)

**D1 · Cases and results.**
- `trait FarmCases`: `protected static function farmCases(callable $fallback): iterable`. When
  `BOTFARM_JOBS` is set, it yields `name => data` from that file; otherwise it yields from the
  game's own generator. The game's provider becomes
  `return self::farmCases(fn() => self::gamesFromSeeds());`.
- `FarmResults::record(int $job, string $status, array $entry, ?array $failure, float $peakMb, int $durationMs)`
  appends §4.2's line. It finds `job` from the current data set name via a map loaded from
  `BOTFARM_JOBS`.
- `bin/botfarm-kit list --test <class> --provider <method> --seed-arg <i>` calls the static
  provider with `BOT_SEEDS` from the environment and prints `{name, data, seed}` lines. Don't load
  PHPUnit's runner; call the static method directly. Autoload is found from the cwd's
  `vendor/autoload.php`.

Tests: a fake test class in `packages/bot-kit/tests`.

**D2 · Failures and memory.**
- `FailureReport::fromThrowable(\Throwable $e, array $context): array` builds §4.6: the first game
  frame is the first trace frame under the configured game dir (`modules/php` by default); `check`
  is taken from Validate/Payloads messages by a configurable regex (`/^\[?([A-Z]\d+)\]?/`); `text`
  is whatever the game already writes to its failure file.
- `MemoryHygiene::afterMove(int $moves)` holds the GC_EVERY logic of
  `RandomPlayTest.php` (`gc_collect_cycles()` every 25 moves), with the comment explaining why
  ported verbatim.
- `MemoryHygiene::startGame()` calls `memory_reset_peak_usage()`; `peakMb()` reads the peak.

Tests: a failure built from a nested exception, frames outside the game dir skipped.

**D3 · Nemesis adapter (in the Nemesis repo).**
- `composer.json`: a path repository `../bga-botfarm/packages/bot-kit` (`symlink: true`) and
  `require-dev kuwizard/bga-bot-kit: "*@dev"`.
- `RandomPlayTest`: the provider through `FarmCases`; `MemoryHygiene` replaces the inline
  `GC_EVERY` (keep the reason in a one-line comment pointing at the kit); on finish,
  `BotRuns::record` → if `BOTFARM_RESULTS` is set, `FarmResults::record` with the entry and
  `FailureReport`, else unchanged.
- `botfarm.json` as in §4.1.

Check by hand: `BOT_SEEDS=1-2 php vendor/bin/botfarm-kit list …` prints 10 lines; a hand-written
`BOTFARM_JOBS` with 2 lines plus `BOTFARM_RESULTS=/tmp/r.jsonl` running the worker command plays 2
games and writes 2 lines; `composer bot` with no farm env behaves exactly as before (same
`runs.jsonl` lines).

### 7.2 E · Agent overview

One process, `botfarm-agent run`, with a loop that ticks every 250 ms:
```
every tick:   reap finished workers; read new lines of each worker's results file → outbox
every 5 s:    heartbeat (send outbox events, held, metrics; receive settings/commands/target)
when outbox:  POST /results (batched); on failure → spool to disk
when capacity: lease (§7.6 sizing) → prepare bundles → start workers
guard:        memory check every 2 s (§7.2)
```
Files live under `~/.botfarm/agent/`: `agent.json` (server URL, client id, token, chmod 600),
`releases/<version>/`, `current` (symlink), `previous`, `workspaces/`, `mysql/`, `spool/`,
`logs/`. Everything is non-blocking: `proc_open` workers, `curl_multi` HTTP with a 10 s timeout,
and a failure backs off at 1 s, 2 s, 4 s … up to 30 s. A server that can't be reached never stops
the games. It is a warning (`heartbeat_failed`) only after 60 s without it, when the server calls the client
lost too: a shorter gap is a `heartbeat_missed` line in the agent's own log. Any other error is a warning at once.

**E1 · Skeleton.**
- `botfarm-agent enroll --server URL --token T --name N [--location L]` gathers the §4.3 enroll
  fields. `php_extensions` comes from `get_loaded_extensions()`, `mysql_version` from the MySQL
  manager's binary (E2), and `wsl` from `WSL_DISTRO_NAME` or `/proc/version`.
- `run` is the loop with heartbeat only: no jobs yet.
- `Metrics`: Linux reads `/proc/meminfo`, `/proc/stat` (CPU % between two samples) and
  `/proc/loadavg`, plus `df -Pk` of the workspace dir. PHP RSS is the sum of the workers'
  `/proc/<pid>/status` VmRSS; MySQL RSS comes from its pid file. macOS uses `sysctl hw.memsize`,
  `vm_stat`, and `ps -o rss= -p`.
- On WSL, once a minute, an optional host sample:
  `powershell.exe -NoProfile -Command "(Get-CimInstance Win32_OperatingSystem) | Select FreePhysicalMemory,TotalVisibleMemorySize | ConvertTo-Json"`
  (~1 s, run asynchronously). It shows whether Windows itself is short, not just WSL.
- `status` prints the local state.
- SIGTERM/SIGINT handlers (`pcntl_async_signals`) run §4.3's goodbye sequence with
  `reason: shutdown`. Steps 1–2 have nothing to stop until E4 adds workers.

Tests: the parsers against captured `/proc` and `vm_stat` fixtures (capture real ones from the
laptop and the Mac in this commit and save them under `tests/Agent/fixtures/`).

*As built (E1):* `mysql_version` is null until E2. Commands the agent doesn't know yet (all of them
until E4–E7) are acked `failed: <kind> is not supported by agent <version>`, with the same outcome
if the server sends the id again (§4.8). `status.json` in the agent's home is rewritten after every
heartbeat and is what `status` prints; a second `run` refuses while its pid lives. HTTP is a blocking
`curl_exec` with the 10 s (goodbye: 3 s) timeout, since no worker waits on the loop yet; E4 moves it
to `curl_multi`. macOS CPU % is the sum of `ps -A -o %cpu=` over the thread count. The Linux
fixtures are hand-written in the kernel's format; the laptop captures are still to do.

**E2 · MySQL manager.** Port `tools/harness/start-db.sh` (Nemesis's version, which has the RAM
datadir and the stale-lock fix; diff Robinson's and Bomb Busters' versions and keep anything only
they have) into `Mysql`:
- **find** the binary: `$BOTFARM_MYSQLD`, `~/.botfarm/mysql/bin/mysqld` (the installer's), Homebrew
  `mysql@8.4`, then `PATH`;
- **datadir**: `/dev/shm/botfarm-mysql` on Linux, `~/.botfarm/agent/mysql/data` on macOS (keep the
  comment about the 197 s flush stalls);
- **init** with `--initialize-insecure`, then set the root password `root`, which the harnesses
  expect;
- **flags**: the same flags as start-db.sh (binlog off, `innodb_flush_log_at_trx_commit=2`,
  doublewrite off, port 3307, socket under `~/.botfarm/agent/mysql/`), plus
  `--innodb-buffer-pool-size` from settings (default 1 GB);
- a stale `mysql.sock.lock` is cleared when no mysqld runs on that datadir;
- **health**: a `mysqli` connect every 10 s, restarting after 3 failures, with an event;
- `restart_mysql` command.

If a MySQL on 3307 is already up and wasn't started by the agent (the old start-db.sh's, or
another user's), use it and say so in an event; don't kill it. Tests: the flag builder and
datadir choice; the start itself is checked by hand on the Mac (`botfarm-agent mysql start|status|stop`
subcommands for that).

*Corrected after E7 (E1, E2):* the first heartbeats of a start carry `info` (§4.3; §4.5 asked for it and
nothing sent it). Commands run with `LC_NUMERIC=C`, since macOS's `ps` and `sysctl` print `0,1` in some
locales. A PowerShell sample still running after a minute is killed. The pid file's process counts as the
agent's MySQL only when it was started with the agent's `--pid-file`: after a WSL restart the pid may be
any program's, and `stop` would have killed it.

*As built (E2):* the datadir on macOS is `~/.botfarm/agent/mysql/data`; `BOTFARM_MYSQL_DATA` moves it
anywhere. The binary search is the plan's list plus what the games' scripts used before the farm
(Robinson's Percona at `~/.rc-test-mysql/percona`, Nemesis's `~/mysql-8.4`, and the `lib/` beside
them for LD_LIBRARY_PATH), so the laptop works before H2's installer exists. `--pid-file` is added
to the flags (the metrics read MySQL's RSS from it). The buffer pool is the manager's constructor
argument, 1024 MB: `settings` (§4.3) has no key for it, so nothing sets it yet. The server is started
with `nohup … &` and outlives an agent that restarts, as start-db.sh's did; "ours" means the pid file's
process lives. `run` starts MySQL at its beginning, and a failure is an error event (`mysql_unavailable`),
not the end of the agent. A found external MySQL gives an info event `mysql_external`; if it dies,
the health check starts the agent's own after 3 misses. A restart blocks the loop for up to 30 s
(SIGTERM, then SIGKILL) plus the start; the heartbeats resume after it.

**E3 · Workspaces.** `Workspace::ensure(project, code, bundles)`:
- download src and vendor (resumable with `Range` if the server supports it; otherwise a plain
  retry), verify sha256, extract src to `workspaces/<project>/<code>/` and vendor to
  `workspaces/_vendor/<key>/vendor`, then hard-link its files into `<code>/vendor/` (not a symlink:
  Composer finds the game's classes from `dirname(dirname(__DIR__))` of `vendor/composer/`, and
  `__DIR__` follows links, so through one they were looked for in `_vendor/<key>/`; found in E4);
- a `.ready` marker is written last; until then the heartbeat state is `preparing`;
- check `requires` locally (PHP version, extensions) and refuse with a `setup` error result if they
  aren't met;
- GC keeps the 3 newest codes per project plus any held by a job, and vendors still linked;
- when disk is short (under 2 GB free), stop leasing and raise an event.

Tests: a fake server serving a real small tarball; sha mismatch; interrupted extraction (no
`.ready`) retried; GC.

*As built (E3):* `ensure(project, code, bundle, host)` returns the workspace directory, which is the
worker's cwd. A workspace that is ready is returned at once, and its `.ready` is touched, so GC's "3
newest" means the 3 most recently *used*. Downloads go to `workspaces/_downloads/<sha256>.part`, so a
break resumes from the bytes that arrived (`Range: bytes=N-`). The server today ignores `Range` and
answers 200 with the whole file, which replaces the partial one, so the resume works only once the server
learns it. A copy that fails its sha256 is fetched once more from the start. `requires` is read from the
bundle's own `botfarm.json` (the lease reply doesn't carry it), after the src is extracted and before
the vendor is downloaded, with `Requirements`, now in `common/` because the agent ships without
`server/`. A failure is a `WorkspaceException` with `retryable`: false for `requires` not met, no
`botfarm.json`, a pruned bundle (404); true for a broken line or disk. E4 turns it into a `setup`
error result for each job of that code. The workspace is removed on any failure. `gc` runs at the start
(E6 will pass the held codes), `purge_workspace {project?}` is `purge`, and `checkDisk` warns once
below 2048 MB and resumes above 2560 MB; `Agent::leasingAllowed()` is what E4's pool reads. The
**downloads block** (blocking curl) until E4 moves HTTP to `curl_multi`: no heartbeat goes out during one,
so the `preparing` state of §4.3 can't show yet (`Workspaces::preparing()` is ready for E4 to read), and
a vendor bundle on a slow line is a gap in the heartbeats. Not covered by tests: the `symlink()` and
`.ready` write failures (they need a read-only disk).

**E4 · Workers.** `Pool`:
- `target = settings.max_workers ?? 2 × threads` (the measured optimum, §1), lowered by the guard
  (§7.2);
- the next batch is of the run whose turn it is: the server's fair share (§4.5 step 2), counted in
  workers (`Pool::nextRun`);
- jobs held per (run, code) are cut into batches of up to `batch_size`: an even share of
  the waiting games per free worker, and of all unfinished ones per worker of the target, whichever is
  less. So a small run and the end of a big one use every worker (Pavel, 2026-12-22: a run of 10
  games went to 1 worker of 20). For each batch it writes
  `spool/batches/<id>.jobs.jsonl`, sets §4.2's environment, and `proc_open`s the manifest's
  `worker` argv with cwd = the code's workspace. stdout and stderr go to
  `logs/workers/<batch>.log`, which is rotated and capped;
- results: tail `<id>.results.jsonl` by offset each tick, and each complete line goes to the outbox
  at once (live progress);
- on exit, the game that was being played (the first of the batch without a result) becomes an
  `error {kind: crash, text: <last 4 KB of the log>}`, and the rest are re-batched with no error
  (Pavel, 2026-12-06: blaming them all would let one game that always kills PHP use up the three
  attempts of the games behind it);
- timeout: the oldest job without a result after `job_timeout_s` kills the worker (SIGTERM, then
  SIGKILL after 5 s), that job becomes `timeout`, and the rest of the batch is re-batched;
- `cancel_jobs`: remove the jobs from queued batches; a running batch containing one is killed and
  its other jobs re-batched;
- `drain`: lease nothing, finish what is held, then report `idle`.

Tests: a fake worker script (a PHP file that reads `BOTFARM_JOBS` and writes results with
configurable delays, crashes and hangs) driven through the real `Pool`.

*As built (E4):* `Pool` runs the workers, `Work` leases, prepares and posts, `Outbox` holds the results
in memory until the server takes them (E6 adds the disk). The heartbeat, the lease with its downloads
and the results post are `Fiber`s (`Tasks`): `curl_multi` and `tar` yield inside one, so the loop goes
on and `preparing` shows. A lease asks for a batch per idle worker, only when one would be idle (E6
adds the prefetch); after an empty one it waits 5 s, after a code that couldn't be prepared 30 s.
Nothing is leased or started while MySQL doesn't answer, nor leased while the disk is short, the
client is paused or draining. A leading `php` in `bot.worker` is the agent's own PHP. The worker's
command, `env` and `schema_prefix` come from the bundle's `botfarm.json`. A worker's log is cut to its
last MB past 5 MB, and the 50 newest are kept. `held` includes jobs whose result isn't posted yet, and
the heartbeat's `spooled` counts those results. A `bad_request` on a results post makes the agent send
them one at a time and drop the one the server can't read. `purge_workspace` is refused while a
workspace is being made. `flush_spool` stays unsupported until E6.

**E5 · Memory guard.** Every 2 s:
- `avail% = mem_avail / mem_total` (WSL: the WSL view; the host view is shown on the dashboard
  only);
- `avail% < mem_floor_pct` (12) or swap used grew by over 256 MB in 5 min → **stop leasing** and
  lower the target by 1 every 30 s while it persists (a `memory_pressure` event);
- `avail% < mem_floor_pct / 2` (6) → **SIGKILL the newest worker** at once, then wait 10 s before
  another memory kill. Its unfinished jobs get
  `error {kind: memory}`: re-queued, no attempt counted (§4.4). Event `memory_kill`, level error;
- recovery: avail% above floor + 8 for 2 min raises the target by 1, up to the configured target;
- **sizing at start**:
  `auto_target = min(2 × threads, floor((mem_total − mysql_buffer − 1 GB) / worker_budget_mb))`
  using the largest `worker_budget_mb` of the projects allowed. The laptop: 7.9 GB, minus 1 GB, minus
  1 GB, over 300 MB, is 19, so 16 (2 × 8) applies;
- **previous boot**: once per Linux boot, remember `/proc/sys/kernel/random/boot_id` in the agent
  home, then read
  `journalctl -b -1 -k --no-pager | grep -iE 'out of memory|page allocation failure|oom-kill'`. Any
  the last 20 matching lines become an error event `previous_boot_oom`. Missing, denied, empty or
  non-persistent journals produce an info event. That is what found §1's cause, and now it shows on
  the dashboard by itself;
- `collect_diagnostics` sends `free -m`, `vmstat 1 3`, the top 10 processes by RSS, and the
  journal excerpt.

Tests: the guard's state machine against scripted metric sequences.

*As built (E5):* `Guard\MemoryGuard` samples every 2 s and `Guard\Diagnostics` checks the previous
boot once per OS boot. The heartbeat reply gained optional `settings.worker_budget_mb` (§4.3), the
largest budget among the allowed projects, computed by the server rather than stored; without it
the agent uses 300 MB. Pressure stops leasing but lets held work finish, and target reductions start
after 30 s. Critical memory kills the newest worker not already being stopped, and all its unfinished
jobs get `memory` errors. Three actual kills in 10 min self-pause the agent until it is restarted
(§13.5); it reports `memory_paused`, returns queued and running jobs as memory errors, and keeps
killing workers if memory remains critical. An unreadable zero total never counts as 0% memory.
Recovery adds one worker per 2 min above the floor + 8, capped at the configured target; a changed
configured target takes effect immediately. The 2 s guard reads only memory and swap. `collect_diagnostics` is acked when its background
commands start and sends one info `diagnostics` event when they finish, so `vmstat 1 3` never blocks
the loop. Linux sends `free -m`, `vmstat`, the top 10 by RSS and the previous-boot OOM excerpt; macOS
uses `vm_stat` and `top` and has no previous-boot journal check.

**E6 · Offline and spool.**
- **Prefetch**: held jobs ≥ running games plus `ceil(rate_per_min × offline_buffer_min)`, where rate
  is measured over up to 10 minutes and persisted across restarts (before any measurement:
  `target × 2`). This is what the agent asks for; the server may give less (§4.5 step 5). Outbox results do not count as held jobs.
- **Offline-hours demand**: request up to `rate_per_min × 60 × offline_hours` per offline run,
  less jobs already held for that run. This extra demand applies only to offline runs. The server
  caps this client's total held plus newly leased jobs at
  `ceil((pending + leased) × client_rate / eligible_fleet_rate)`. Rates are measured when reported,
  with `workers × 2` as the legacy fallback; only clients eligible for the project and run count.
  Pending plus leased keeps shares stable as pending work shrinks, and ceiling handles indivisible
  jobs. This documents the pending-only cap in the earlier B4 wording (Pavel, 2026-12-09).
- **Spool**: results that fail to post are appended to `spool/results.jsonl`, sent oldest first on
  reconnect, and the file is truncated only after a 200 reply. `flush_spool` forces it.
- On start, the agent re-reads unsent spool and held jobs (`spool/held.json`, rewritten on every
  change) and resumes them. A restart (update, crash, reboot) loses at most the games in progress.
- **Integration test** (`tests/Integration/FarmTest.php`, launched through
  `tests/Integration/farm-agent.php`): two real agent processes share one 200-job run. Both run
  during a 10 s server outage while results reach their durable spools and replay after restart.
  Agent A receives SIGKILL without a goodbye after its leases drain while agent B still holds jobs.
  Agent B finishes the remaining jobs and submits a duplicate through its outbox. Assert
  exactly 200 result rows, a recorded duplicate, no pending or leased jobs, and under 60 s.

*As built (E6, corrected after E7):* a damaged `results.jsonl` (a line torn by a power cut) is put aside
as `results.jsonl.corrupt.*` and its readable lines are still sent. After a crash the pid in
`status.json` may be another program's, so `run` and `status` also ask `ps` whether it is a
`botfarm-agent`; otherwise the agent could refuse to start after a reboot. An offline run gives a client
that reports a rate of 0 nothing until a heartbeat reports more. `FarmTest` paces agent B through a file,
so B still holds games when A is killed, however slow the computer is.

**E7 · Agent releases and self-update.** See §7.7.

### 7.7 Self-update ("quick client updates")

- `farm agent publish [--note "…"]` tars `agent/` + `common/` + `vendor/` (production deps only,
  `composer install --no-dev` into a temp dir) as `release/<version>.tar.gz`. The version is
  `<farm-commit10>[+<8hex>]`, as code ids. It registers the release and sets it as target (or
  `--no-target`).
- The heartbeat reply carries `agent_target`. When it differs from the running version and auto
  update is on (the default; can be turned off per client), the agent downloads, verifies,
  extracts to `releases/<version>/`, and runs `releases/<version>/bin/botfarm-agent self-test`
  (it loads every class, parses the config and reaches the server). It then waits per `mode`:
  `drain` (default: running batches finish, held jobs that haven't started stay held and resume
  after the restart) or `now` (running batches killed, their jobs `error {kind: memory}`, which
  doesn't count as an attempt). Then it swaps the `current` symlink (keeping `previous`), says
  goodbye with `reason: restart` (§4.3), and exits 75.
- **Launcher**: systemd `ExecStart=~/.botfarm/agent/bin/launcher` is a 30-line sh script. It runs
  `current/bin/botfarm-agent run`; if that exits non-zero within 60 s three times in a row, it
  switches `current` back to `previous` and sends a `rollback` event at the next start. It always
  restarts, through systemd's `Restart=always`.
- A **game-code** fix is not an agent update. It's a new run: `farm run nemesis --replace` (or the
  dashboard's "Restart on current code", F3) stops the old run's pending jobs, and clients pick up
  the new bundle on their next lease, within seconds.

*As built (E7):* `Releases\Publisher` packs a snapshot (untracked files included; since 2026-12-25 only changes in what
it packs, `agent/`, `common/` and the composer files, put a `+` in the version), and writes its code
id over `Version::CURRENT` in the packed copy; publishing the same code again only sets the target.
Files are in the server home's `release/`. A release also has a `bin/botfarm-agent` of its own, since
the checkout's is in `agent/bin/`. `Update\Updater` fetches into `releases/.new` and renames it to
`releases/<version>` only at the switch, so a directory with a version's name always passed its
self-test; the agent keeps the new release and the one before it. A failed update is retried every
5 min, a commanded one is not. While it waits for the running batches the state is `updating` and no
new batch or lease starts. `self-test` checks the token with an empty `ack`.
- **Releases are numbered for people** (2026-12-25): `v4 (e067113ab5)`, in the order they were first published, on the dashboard, in the
  events and in `farm agent publish`. It is only a label (`Releases::label`): the version itself, on the wire and in the database, is still the code id.
- **Only an agent the launcher started updates** (it sets `BOTFARM_LAUNCHER`): one run by hand from a
  checkout would exit 75 with nobody to start it again.
- **The launcher** (`agent/bin/launcher`, 40 lines) is one start per run. Its count is in
  `launcher.failures`; exit 75, 0 and 78 (`run` can't start here: not enrolled, or an agent already
  runs) start the count again. It passes SIGTERM on, because launchd signals only the launcher. A
  rollback writes `rollback`, which the agent sends as an event and keeps as `rolled-back`: that
  version is not followed again by itself, or the agent would update to it for ever.
- **For H2:** copy the launcher out of the first release (an update doesn't replace the installed
  copy), and set `RestartSec` so that quick failures don't reach systemd's start limit (5 in 10 s by
  default). §9.2's `KillMode=control-group` also ends the agent's MySQL at every update or
  restart, and the new agent starts it again: decide there whether that is acceptable.

Tests: the update state machine with a fake release; the launcher's rollback with a release whose
`run` exits 1 at once (shell test run by PHPUnit through `proc_open`).

---

## 8. Block F · Dashboard

**Design.** One page app without a framework. `server/templates/*.php` render the shell, and
`assets/app.js` (ES modules, no build) polls `/api/ui/state?since=<etag>` every 2 s and re-renders
the parts that changed. Charts are inline SVG sparklines drawn by a 60-line helper; no chart
library. CSS: tokens on `:root`, light and dark through `prefers-color-scheme`, system font,
dense tables. It must work at phone width (Pavel checking from bed through Tailscale on the
phone). Load the `frontend-design` skill before F2.

**F1 · UI API.**
- `GET /api/ui/state` returns everything the overview needs, in one JSON:
  - clients: status, settings, latest metrics, sparkline data (last 60 min from `metrics`), held
    and running counts, version, last event;
  - active and recent runs: counts per state, per-client done counts, rate over 10 min, ETA,
    failures, top clusters;
  - the target agent version;
  - the server's start time.
  
  ETag is the max of change counters kept in `server_meta`, bumped on writes.
- Actions are `POST /api/ui/...`:
  - runs: `runs/{id}/stop|pause|resume|priority|clients|include|exclude`, `runs/{id}/restart-on-current` (C3
    `--replace` with the same seeds and settings, on a new snapshot), `runs` (create: the same
    fields as `farm run`);
  - clients: `clients/{id}/settings`, `clients/{id}/command` (`drain|undrain|restart_agent|flush_spool|purge_workspace|restart_mysql|collect_diagnostics`),
    `clients/{id}/update`, `clients/{id}/power-off {until}` (H6), `clients/{id}/retire`;
  - `sync` (D-BF-7: `flush_spool` to every online client, then `Exporter::pending()` now, replying
    with the counts);
  - `away {on}` (§4.5 step 6);
  - `agent/target`.
  
  Every action goes through the same services as the CLI. Tests: the shape of `state` against a
  seeded DB, and each action's effect.

*As built (F1)* (`Api/UiApi`, `Ui/State`, `Ui/Sync`, `Clients/ClientService`, `Releases/TargetVersion`):
- `GET /api/ui/state?since=<etag>&tz=<IANA zone>`: 304 when nothing changed. `tz` is the browser's
  (`Intl.DateTimeFormat().resolvedOptions().timeZone`), for "games today"; UTC without it. Every key is
  always there; null = unknown:
  ```
  {server: {time, started_at, last_tick}, agent_target, agent_target_label,
   totals: {games_today, active_runs, clients_online, clients},
   projects: [{name, title, env_allowed[]}],
   clients: [{id, name, location, state: online|lagging|lost|offline, restarting, paused, draining, updating,
              memory_paused, last_seen, agent_version, agent_label, on_target, settings: {all of them}, metrics: {§4.3}|null,
              relative_speed, held, running, spooled, sparkline: [{minute, mem_avail_mb, swap_used_mb, workers, games}],
              last_event: {at, level, kind, text}|null, last_warning}],
   runs: [{id, project, code, status, priority, weight, seeds, env, only, clients, offline_hours, origin, note,
           created_at, started_at, finished_at, total, counts: {pass, fail, error, leased, pending, cancelled},
           by_client: [{client, pass, fail}], eta, clusters: [{id, title, status, count}]}],
   new_clusters: [{id, project, title, status, count, new, last_seen}],
   away: {since, left, waiting: [client names still taking games], pending}|null, last_sync: {at, clients[], export}|null}
  ```
  Runs are the active ones, newest first, then the last 10 that ended. `by_client.client` null = imported.
  `metrics` of a client that is gone are its last known ones. Clusters stay empty until G1.
- **No games a minute anywhere** (2026-12-26): a game takes from 11 s to 4 min by the project, so the figure said
  little. `relative_speed` is the client's speed (§4.5 step 5) at the project it holds the most games of, over the
  average of the clients that have finished a game of it; null when it holds none, is gone, or has nobody to be
  compared with. `eta` still goes by the run's games finished in the last 10 min.
- **The ETag is one counter, not the max of several.** With a max, a bump of a lower counter changes nothing.
  `ui.changes` is raised by SQL triggers (migration 002), so no writer can forget it. The ETag also hashes what
  time alone changes: each client's status, and the minute (rates, sparklines).
- **Run ids are two path segments**: `POST /api/ui/runs/<project>/<time>/stop`. Bodies: `priority {priority}`,
  `clients {clients: [names]|null}`, `include {client}`, `exclude {client}`, `runs {project, seeds?, env?, only?, clients?, priority?, weight?,
  offline_hours?, replace?, note?}`, `settings` (only the keys to change), `command {kind, project?}` (`project` for
  `purge_workspace`), `update {version?, mode?}` (default: the target, `drain`), `agent/target {version|null}`. The
  rest need no body. A bad field is 400, something that doesn't apply is 409 `refused` with the CLI's message.
- `restart-on-current` stops **all** the project's active runs, as `--replace` does, not only the one clicked.
- `retire` gives the client's games back to the queue; its token gets 401 from then on.
- `sync` counts only what is in the database already: what the clients upload in answer is exported by the
  ticker seconds later. `Exporter` now reads, appends and marks each chunk in one write transaction, so Sync,
  the ticker and `farm export` at the same moment can't write a line twice.
- Measured: 216,500 results, 3 active runs (one of 25,000 games), 5 clients: the state takes 36 ms, the ETag 1 ms.
- **For F4:** the worker target of `max_workers` null (auto) is computed by the agent (`MemoryGuard`) and isn't
  in the heartbeat, so the state can't show it.

**F2 · Overview page** (`/`).
- **Top bar**: games done today, active runs, clients online / total, and a
  **Sync** button with its last result.
- **Clients**: one card each, showing
  - a status dot (online, lagging, lost, offline, paused, draining, updating) and the name;
  - the location;
  - projects allowed;
  - workers running / target, speed against the other clients;
  - a memory bar (used, available, swap in red) with the PHP and MySQL RSS split;
  - CPU %;
  - a 60-min sparkline of available memory;
  - version (amber when it isn't the target);
  - "last seen 3 s ago";
  - the last event that needs something done by hand, for 24 hours (`State::ACTION_KINDS`; other
    warnings are only in the client page's log).
  
  Click through to the client page.
- **Runs**: one row each, showing project, code, note, and a progress bar segmented
  pass/fail/error/running/pending with numbers; a per-client "done" chip list; rate, ETA, and
  started at. Buttons: **Stop**, **Pause/Resume**, **Restart on current code**.
- **New failures**: clusters with new members in the last 24 h. Click through to the cluster page.
- A **New run** form (project, seeds, env, only, clients, priority, offline hours, note).

*As built (F2)* (`Ui/Pages`, `Ui/Template`, `server/templates/`, `server/assets/`):
- The PHP is only the shell. `app.js` polls, redraws and sends actions; `views.js` turns the state into HTML with
  pure functions; `html.js` escapes every value by default; `format.js`, `sparkline.js` and `api.js` are for F3
  and F4 to reuse. Lists are redrawn per item, by `data-key`, so focus stays where it was.
- **JS tests** are in `tests/Server/Ui/js`, run by Node's own test runner from PHPUnit (`AssetsTest`), and skipped
  without Node. `app.js` has no test: it needs a browser.
- `/clients/{id}` and `/clusters/{id}` were placeholders until F4 and G3.
- The marker of a client is a meeple: standing (here), leaning (lagging), on its side (lost, offline).
- "Running" counts leased games, those queued on a client included. An idle client shows "idle", not the speed
  its agent last measured. With `max_workers` null the target reads "auto" (F1's note for F4).
- Stop and Restart ask first; Restart names the active runs it stops. An imported run has no Restart: it has no seeds.
- A hidden tab doesn't poll. When the server doesn't answer, a banner says how old the page is.

**F3 · Run page** (`/runs/{id}`): the header with status and buttons as F2. Then:
- per-client table: done, failed, errors, share of the finished games, mean duration, peak RSS;
- tallies by the manifest's `tally` and `splits`, exactly as `bot.php report()` prints them (port
  the rendering logic: `tally()` with its sort order);
- failures of this run grouped by cluster, each linked;
- job errors (crash, timeout, memory) with text;
- a duration histogram;
- the "seeds" spec, env and code, with a copy button for the `farm run` command that would
  re-create the run.

*As built (F3)* (`Ui/RunDetails`, `Runs/Tallies`, `Runs/Durations`, `Runs/RunCommand`, `SplitExpression::matches`,
`templates/run.php`, `assets/run.js`, `assets/run-views.js`):
- `GET /api/ui/runs/<project>/<time>?since=<etag>`: 304 when nothing of this run changed, 404 for no such run. Its
  ETag counts this run's rows only, because the reply reads every result of the run:
  ```
  {server: {time}, run: {as in the state, with all its clusters}, active: [ids of the project's active runs],
   clients: [{client, pass, fail, errors, mean_ms, peak_rss_mb}],
   players: [{client, state, plays, why_not: text|null}] (every enrolled client; empty once the run ends or is stopping),
   tallies: {keys[], seeds, groups: [{label: null = all games, games, failed, counts: [[[value, games]]] per key}]},
   failures: [{key, cluster: {id, status}|null, title, message, count, games: [{id, name, message, client}]}],
   errors: {total, latest: [{id, name, client, attempt, kind, at, text}]},
   durations: {width_s, bars[], open, median_ms, max_ms}|null, command|null}
  ```
- **A tallied game is a line of `runs.jsonl`**, as in `bot.php`: each ending of a branched game counts, so there can
  be more games than results, and the page says so. Checked against `bot.php`'s own functions on the whole imported
  Nemesis history, with all six of its splits written as expressions: 183 of 202 runs are identical, the other 19
  only have an extra "Not stacked", as their games were logged before `stacked` was (a missing key reads as null).
- The page shows the splits the manifest names. Nemesis's `botfarm.json` now names all six of `bot.php`'s.
- Failures without a cluster (all, until G1) are grouped by signature. `/failures/{id}` was a placeholder until G3.
- A client's share is of the games finished so far, worked out in the page. Its errors are attempts, not games.
- The histogram's last bar takes the longest 1 % of games when they would flatten the rest.
- `assets/page.js` has what pages share (drawing, polling, toasts, a run's buttons): F4 starts from it.
- "Restart on current code" opens the new run's page.
- **Include and Exclude** (2026-12-25, §4.5 step 7): a button per client while the run is active, and
  `farm include|exclude <run> <client>`. Excluding from a run that any client may play leaves a list of the others,
  so a client enrolled later isn't in it.
- Measured: the biggest run in the history (7,336 games) takes 81 ms.

**F4 · Client page** (`/clients/{id}`):
- 24 h charts of available memory with swap, PHP and MySQL RSS, workers, and CPU;
- running jobs with RSS and age;
- the event log (filter by level);
- a settings form (max workers, or auto with the computed value shown; projects allowed, as
  checkboxes of registered projects; mem floor; offline buffer; paused; auto-update);
- command buttons (§4.3);
- the copyable `ssh <user>@<name>` (Tailscale) command and the enroll info (OS, threads, PHP,
  MySQL).

*As built (F4)* (`Ui/ClientDetails`, `Common\WorkerSizing`, `templates/client.php`, `assets/client.js`, `client-views.js`, `charts.js`):
- `GET /api/ui/clients/<id>?level=info|warn|error&since=<etag>` (`level`: the lowest one to list), 404 for a retired client:
  ```
  {server: {time}, client: {as in the state}, agent_target, agent_target_label, auto: {workers, worker_budget_mb}, projects: [{name, title}],
   info: {enrolled_at, …§4.3's info}, running: [{job, run, name, pid, rss_mb, started_at}],
   events: [{id, at, level, kind, text}] (100), commands: [{id, kind, created_at, sent_at, acked_at, outcome}] (10)}
  ```
- `GET /api/ui/clients/<id>/metrics`: 24 h in columns, a value a minute, without the current minute: `{server: {time}, hours,
  minutes[] (since 1970), mem_avail_mb[], swap_used_mb[], php_rss_mb[], mysql_rss_mb[], workers[], games[], cpu_pct[]}`.
  The page asks once a minute; the rest changes with every heartbeat.
- **One chart per measure**, seven in all, with one crosshair (pointer or arrow keys). The dashboard's four memory
  colours on one chart can't be told apart by everyone (blue and purple fail for colour-blind readers). A table by the
  hour has the same numbers.
- **The automatic worker count** is computed by the server with the agent's own formula, moved to `Common\WorkerSizing`.
  It assumes the 1 GB MySQL buffer, which nothing can change today, and doesn't know of a cut under memory pressure.
- The form sends only the settings that were changed, and polls leave it alone while it is being edited.
- `info.user` is new (§4.3). Until an agent with it starts, the `ssh` command has no user, and the page says so.
- Commands show the agent's answer. Restarting the agent or MySQL and deleting workspaces ask first. `Update agent` shows
  only when the client isn't on the target.
- Not on the page: `retire` (the API has it, F1) and `batch_size_override`.

**F5 · Alerts** (`Notify`, used by the ticker): macOS notifications through
`osascript -e 'display notification …'` for:
- a client lost for over 2 min, and when it's back;
- `memory_kill` and `previous_boot_oom`;
- a run finished, with a summary;
- a new cluster;
- an agent rollback.

They are rate-limited (one per kind per client per 10 min) and can be turned off per kind in
`server_meta`. macOS only (Q-BF-6).

*As built (F5)* (`Notify/Alerts`, `AlertKind`, `AlertSettings`, `Channel`, `MacNotification`):
- **Kinds:** `client_lost`, `client_back`, `memory_kill`, `memory_paused` (§13's point 5), `previous_boot_oom`, `rollback`,
  `run_finished`, `new_cluster`. `farm alerts [--json]` lists them, `farm alerts on|off <kind>` switches one (Pavel,
  2026-12-22), and `farm alerts test` sends a sample.
- **`run_finished` is a new event**, written by `RunLifecycle::refresh` with the run's summary when it becomes `done`,
  in whichever process that happens. A stopped run writes none.
- **Lost** alerts 2 min after the last contact, not when `client_lost` is written (60 s). **Back** alerts only for a
  client that was reported lost.
- **The limit:** agent events within 10 min of the last one are dropped (and logged). Lost, back and clusters wait and
  are sent later if still true, so the last word is right. Runs are limited per run, so two that end together both alert.
- **New clusters** are read from the `clusters` table by id, all the new ones in one alert. A regressed one is the event
  `cluster_regressed` (G1), never limited.
- What was handled is in `server_meta` (§4.7), saved before sending: a crash may lose an alert but never repeats one.
  On its first tick the past is skipped.
- `osascript` gets the texts as arguments, never inside the script, so a failure's message can't break it or run anything.

---

## 9. Block H · Network and installation

### 9.1 Tailscale

**H1 · Tailscale, documented and checked.**
`doc/NETWORK.md`:
1. install Tailscale on the Mac (App Store or standalone); log in;
2. on each client, install it **inside WSL** (`curl -fsSL https://tailscale.com/install.sh | sh`,
   `sudo tailscale up --ssh`). WSL needs systemd enabled (`/etc/wsl.conf`: `[boot] systemd=true`).
   Inside WSL is chosen over the Windows app because the agent and SSH both live in Linux; with the
   Windows app, WSL2's NAT would sit between them;
3. enable MagicDNS; turn off key expiry for the client machines (the admin console), so the
   computer abroad doesn't drop off after 180 days;
4. the server URL is `http://<the Mac's 100.x address>:8787` (not its name: §9.2, *As built (H2)*).

Then the dashboard's "connect" command for a client is `ssh <user>@<client>` through Tailscale SSH.

`bin/botfarm-server doctor` checks that Tailscale is up, the bind addresses, that a client can
connect (`tailscale ping`), and the clock skew reported by heartbeats. **Spike before H2**: on the
attic laptop, check that Tailscale inside WSL survives a Windows reboot and a WSL shutdown, and
reconnects after Windows sleep. Write the result here.

*As built (H1)* (`Service/Doctor`, `Tailscale`, `TailscaleStatus`, `TailscaleDevice`; `doc/NETWORK.md`):
- **Free**: the Personal plan, for non-commercial use (Q-BF-3; tailscale.com/pricing, 2026-12-23).
- Tailscale's own advice is to install it on Windows only, not in WSL 2; what breaks is having both. The plan
  keeps WSL, for the reasons above, and the Windows app must not be installed next to it.
- `doctor [--json]` exits 1 only for what stops a client that should be playing. Heartbeats didn't carry the
  agent's time, though §13.9 said so: they do now (`time`, §4.3), once the agent is published. It also warns
  about a key that expires, MagicDNS off, and a client whose name on the tailnet isn't its farm name (the
  dashboard's `ssh` command uses the farm name).
- `farm enroll-token` without `--server` or `BOTFARM_SERVER_URL` uses the Mac's address on the tailnet (its name until H2).
- **For H2:** run `tailscale up` with `--hostname=<client name>`.
- **Spike** (2026-12-23, on the attic laptop: `dell` on the tailnet, 192.168.0.11, Ubuntu 24.04 in WSL 2, Tailscale
  1.106.6; the steps are in `doc/NETWORK.md` §5). `lenovo` (192.168.0.72) is another computer, with Ubuntu only.
  - **A, large packets: passed.** The path is direct (4-10 ms), the first pings go through a relay. 656 KB over
    Tailscale SSH and the dashboard's files arrive whole. WSL's `eth0` has MTU 1500 here, not the 1280 of
    Tailscale's warning.
  - **B, `wsl --shutdown`: passed.** `dell` answered 7 s after WSL was started again, without a login.
  - **C, Windows reboot: passed.** Windows' SSH was back 80 s after the command. WSL, started through it with
    nobody logged in to Windows, was on the tailnet and reached the server 22 s later.
  - **D, 11 min of Windows sleep (S3) with WSL running: passed.** `dell` answered 1 s after the laptop's LAN did, in the
    same WSL boot, without a login. WSL's clock was within 1 s of the Mac's in the first check, right after.
  - **E, 11 h 15 min of sleep: passed** (2026-12-24). `dell` answered 2 s after the laptop's LAN did, in the same WSL boot,
    without a Tailscale login. WSL's clock was 0.6 s off the Mac's 5 min later; the check right after the wake
    failed, because Tailscale SSH wanted its 12-hourly browser login (`"action": "check"`). So a script can't
    count on SSH to a client; the agent doesn't use it.
  - Windows can wake the laptop by itself. For the nightly maintenance Pavel had it turned off (`WakeUp` = 0 in
    `HKLM\SOFTWARE\Policies\Microsoft\Windows\Task Scheduler\Maintenance`); a Windows Update task still sets a wake timer.
  - WSL stopped again ~16 s after its last session ended: nothing keeps `dell` on the tailnet until H3's task does.
- **For H2** (answered there): `apt-get update` failed on this laptop, and Tailscale's install script with it, because `ppa:ondrej/php`
  changed its label to "PPA for PHP (deprecated)"; `--allow-releaseinfo-change-label` accepts that. Check where
  PHP 8.4 should come from before writing the installer.

### 9.2 Installers

**H2 · Linux / WSL client installer.** `agent/install/install.sh`, served by the server at
`/install.sh?token=<enroll token>`. It is idempotent, and absorbs `tools/harness/setup-bot-linux.sh`.
Port it and keep every comment's reason (C.UTF-8, sudo prompt check, PHP 8.4 or Ubuntu's 8.5, libaio
names, glibc2.28 MySQL builds, the libncurses issue), minus Composer, plus `php-curl`, `php-sqlite3`
(not needed on the client; skip it), `php-pcntl` (built into Ubuntu's cli). Steps:
1. packages;
2. MySQL 8.4.4 tarball into `~/.botfarm/mysql`;
3. the agent's current release from the server, into `~/.botfarm/agent/releases/`, then `current`;
4. `botfarm-agent enroll`;
5. a systemd **user** unit `botfarm-agent.service` (`Restart=always`, `KillMode=control-group`,
   `MemoryMax` unset) plus `loginctl enable-linger $USER`, so it runs without a login;
6. start, then print the dashboard link.

On WSL it then prints the Windows steps (H3).

*As built (H2)* (`agent/install/install.sh`, `agent/install/botfarm-agent.service`, `Api\InstallApi`):
- The command is `farm enroll-token`'s: `curl -fsSL '<server>/install.sh?token=…' | bash`. It asks for the client's name and
  location on the terminal; `| bash -s -- --name attic --location "Attic"` answers beforehand. The server fills in its
  own URL (from the `Host` header), the token, and the target release with its sha256. No release published: it says so.
- **Tailscale comes first**, by hand (`doc/NETWORK.md` §2): the server can't be reached without it. The installer then gives
  the computer its farm name there (`tailscale set --hostname`).
- **PHP 8.4 comes from `packages.sury.org/php`**, or Ubuntu's own when that is 8.4 or later. `ppa:ondrej/php` is frozen, and its
  maintainer sends people there (its Launchpad page, 2026-12-23). The installer removes the PPA's source file, which
  is what broke `apt-get update` on `dell`; the packages installed from it stay.
- Everything that needs sudo runs before the 900 MB MySQL download, since the password is forgotten after 15 min.
- **Run again**, it keeps what is there: MySQL if it is 8.4.4, the enrollment if `self-test` passes with it (otherwise it enrolls
  again under the same name). A newer release is switched to, with `previous` set.
- **`KillMode=control-group` stays** (§7.7's question): the agent's MySQL ends with every update and restart, and starts again
  in a few seconds with its data still in `/dev/shm`. In return a stop leaves nothing behind.
- The unit also has `StartLimitIntervalSec=0`, `RestartSec=5`, `OOMPolicy=continue` (otherwise the kernel killing one worker
  stops the whole service) and a `PATH` with `powershell.exe`, for the Windows memory sample.
- systemd off in WSL: it is turned on in `/etc/wsl.conf` and the installer stops, asking for `wsl --shutdown` and the same command.
- **Clients use the Mac's Tailscale address, not its name** (`TailscaleStatus::host`). On `dell` (2026-12-24) a WSL start
  overwrote `/etc/resolv.conf` after Tailscale had set it: the agent ran, but could not resolve the Mac.
- **Checked on `dell`** (WSL, 2026-12-24): installed and enrolled; after a restart of WSL the service and MySQL came back by
  themselves, and `powershell.exe` works from the service (Windows' memory arrives). The test runs the real script, server, release, enroll and launcher on the Mac, with stubs for apt,
  dpkg, systemctl, loginctl, ldconfig, tailscale and the MySQL download.

**H3 · Windows host script.** *DROPPED (Pavel, 2026-12-24): `dell` runs Ubuntu now, not WSL (`doc/NETWORK.md` §6), and
no client needs this. The notes are kept in case one ever has to stay on Windows.* `agent/install/install-windows.ps1` (run once as the user, in an elevated PowerShell):
- writes `%UserProfile%\.wslconfig`:
  ```
  [wsl2]
  memory=<Q-BF-7>
  swap=2GB
  vmIdleTimeout=-1
  ```
  then reports `wsl --shutdown` is needed;
- a Scheduled Task "Botfarm keep WSL" at logon and at startup (whether or not the user is logged
  on) running `wsl.exe -d <distro> --exec /bin/sleep infinity`, hidden. It replaces BotRemote's
  WMI trick: WSL shuts the distro down ~15 s after its last Windows-side client, and this task is
  that client;
- power plan: never sleep on AC (`powercfg /change standby-timeout-ac 0`);
- optional: Windows Update active hours set to the night.

It prints what it changed. Pavel runs it once on the laptop. Check by hand: reboot the laptop
without logging in; it reappears on the dashboard within 2 min.

*Decided and found before it was postponed (2026-12-24; nothing was built or tried):*
- WSL's memory: 11 GB on a 16 GB computer (Q-BF-7). Windows Update's active hours: always set, 18:00-12:00 (Pavel).
- **Windows can't download the script from the server**: only WSL is on the tailnet. The agent's release has all of
  `agent/install/`, so `install.sh` can print a command that runs it from WSL's files (`wslpath -w` gives the path,
  also in an SSH session). §4.3's `/install-windows.ps1` then goes away.
- WSL's source (github.com/microsoft/WSL): its session is found by the user alone, so a task without a login and
  the desktop share one VM. A session started by such a task (session 0) isn't ended by a logoff.
- A task's default time limit is 3 days: turn it off. A trigger each minute (a second instance is ignored) brings the
  distro back after `wsl --shutdown`.

**H4 · Mac client mode.** *Postponed (Pavel, 2026-12-24): he doesn't want the bot to run on the Mac.* `agent/install/install-mac.sh`: Homebrew `mysql@8.4` (already there for
the harness), the agent under `~/.botfarm/agent`, and a launchd agent `dev.botfarm.agent.plist`. By
default it is paused (`settings.paused = true`), so the Mac only plays when Pavel un-pauses it on
the dashboard; it is his work machine.

### 9.3 Saving electricity: off when idle, on by the clock

*Added 2026-12-24 (Pavel). Off by default, chosen per client. `oracle` is a rented server: never.*

**What was tried** on `lenovo` (ThinkPad X230, kernel 7.0.0-48) and `dell` (XPS 15 9530, Ubuntu 26.04, kernel 7.0.0-56), both
on Wi-Fi only, 2026-12-24, one test each:

| Tried | Result |
|---|---|
| `lenovo`: sleep (S3), woken by a magic packet over Wi-Fi | 12 packets did nothing; the clock woke it after 10 min. The Wi-Fi card was reset during the sleep and its driver failed (`Failed to load firmware chunk!`): awake, but off the network until a restart by hand |
| `lenovo`: sleep with the Wi-Fi driver unloaded | The kernel crashed on the way to sleep (`kernel BUG at mm/slub.c:548`) and the computer restarted. The cause isn't known; the unloading is only a suspect |
| `dell`: sleep, woken by a magic packet over Wi-Fi (Intel 7260, wakeup enabled on the card and its slot) | The packets of 2 min did nothing. ~2 min after the last one it started by itself, 3 min before its clock, and hung: black screen, no network, nothing in the log after `sleeping`. Only the power button helped |
| **`lenovo`: off, `rtcwake -m off -s 600`** | **Passed.** Off at 18:15:05, clock set for 18:25:01, kernel up at 18:26:24, online in the farm at 18:26:53, nobody touched it |
| **`dell`: off, the same command** | **Passed.** Off at 20:15:51, clock set for 20:25:48, kernel up at 20:25:56, agent and MySQL up at 20:26:12. Its goodbye arrived |
| `msi`: off, the same command (MSI GE65, Ubuntu 26.04, kernel 7.0.0-48) | **Failed.** Off at 22:36:18, clock set for 22:46:14, still off at 22:50; the power button started it. The clock was right and still held the alarm, so the firmware ignored it. Its ACPI alarm device reports `caps` 0xB7: wake from hibernation (S4), not from off (S5) |
| `msi`: sleep, woken by a magic packet over Wi-Fi (Intel AX200) | **Sleep works, the packet doesn't.** 200 s of broadcast packets from two computers did nothing. The clock woke it on time after 10 min, without a freeze; Wi-Fi had stayed connected to the router all the while, and it was in the farm again at once. A second test, 5 min, any packet addressed to it alone set to wake it (static ARP on the Mac): the same, nothing for 227 s, then the clock. Whether the router or the laptop loses the packets isn't known |

So: **no sleep, no wake over the network; off, and on by the clock, on a computer that has passed this test.** `msi` hasn't:
it stays on, unless a BIOS setting changes that. It is the only one that has slept and woken by its clock properly (twice, then a whole night), so
for it *off* could mean asleep (`rtcwake -m mem`): a setting per client, `off` or `sleep`, given only to a computer that passed that test. Its clock also went back to 2015 twice on the day it was taken apart
(Pavel), and its battery is faulty, so a power cut may lose a set start. Each start is a normal boot, which already brings
Wi-Fi, the agent and MySQL back. The price: a client that is off can't be called back early. A run started at 15:00
gets it at its next start, or when somebody presses the button.

**H5 · Before anything is built: a goodbye that arrives, and a night off.**
- When the computer shuts down, the network stops before the agent, so its goodbye isn't delivered (`goodbye_failed:
  unreachable`, seen on `lenovo` in the test above; on `dell` it got through, so it is a race). The server then takes a normal shutdown or restart for a lost client. The
  agent runs in a *user* service, which can't be ordered after system units itself; the likely place is a drop-in for
  `user@.service` with `After=` the network's services, written by `install.sh`. Check it with a real restart.
- `lenovo` and `dell` off for a whole night (`sudo rtcwake -m off -t <time>`), then again on another night. The BIOS clock, not a
  10 min test, is what the rest stands on.

*As built (H5)* (`agent/install/install.sh`, `goodbye_before_network`):
- **What the logs of both computers show**: at a shutdown systemd stopped `tailscaled` and the user's systemd in the same millisecond. Wi-Fi and
  NetworkManager waited already. `dell`'s goodbye took 0.03 s and won; `lenovo` had games running, took 3 s and lost.
- The installer writes `/etc/systemd/system/user@<uid>.service.d/zz-botfarm.conf`: `After=tailscaled.service`, so the tunnel stops last.
- **And `TimeoutStopSec=20`**: Ubuntu gives a user's services 5 s at a shutdown (`user@.service.d/timeout.conf`), and a goodbye can take 9 s.
  The name matters: drop-ins are read by name across directories, so a `botfarm.conf` would lose to `timeout.conf` (tried on `dell`).
- An installed client gets it by running the installer again. No release is needed.
- **Checked** by a restart of `lenovo` with games running (21:42 UTC): goodbye sent, `client_stopped`, no "lost", back by itself after 1.5 min,
  and the run went on.
- **That restart also showed** `tailscaled` hanging for 36 s: it now stopped together with the Wi-Fi. So a second drop-in,
  `tailscaled.service.d/botfarm.conf` with `After=network.target`, stops it before the Wi-Fi.
  Checked by a second restart (21:46 UTC): goodbye sent, `tailscaled` stopped in 1 s, playing again 35 s after the goodbye.
- Both drop-ins are on all four clients (`lenovo`, `dell`, `msi`, `oracle`).
- **The first night off passed** (2026-12-24 to 25, nobody touched them; the times are UTC):

  | | Goodbye arrived | Clock set for | Kernel up | Agent up |
  |---|---|---|---|---|
  | `lenovo`, off | 23:40:45 | 08:00 | 08:00:45 | 08:01:08 |
  | `dell`, off | 23:40:50 | 08:00 | 08:00:08 | 08:00:19 |
  | `msi`, asleep (`rtcwake -m mem`, 8 h 19 min) | 23:40:53 | 08:00:07 | awake 08:00:11 | 08:00:12 |

  All three clocks were right in the morning, `msi`'s too, and its Wi-Fi reconnected by itself.
- **The second time passed too** (2026-12-25, 11:10 to 20:00 UTC, by day; Pavel counts it as the second night). All three
  goodbyes arrived. `dell`: kernel up 20:00:08, agent 20:00:20. `lenovo`: 20:00:54 and 20:01:17. `msi`, asleep for
  8 h 50 min: awake 20:00:11, agent 20:00:12. **H5 is done.**

**H6 · Off until a time, by hand.** A command `power_off {until}` and a button on the client page: the agent finishes its
games (as `drain`), uploads everything, says goodbye with a new reason and the time it will be back, sets the clock and
switches off. The dashboard shows *off until 22:00*, not *offline*; no "lost" alert. If it isn't back 10 min after that
time, one alert. Setting the clock and switching off need root: the installer allows the agent exactly that and nothing
more, in a root-owned script that checks its one argument. The agent tells the server whether its computer can do it
(no on WSL, macOS and rented servers), and the button is there only then. A client whose clock was reset since its last
start (`msi`'s went back to 2015) gives a warning, and isn't given a timed start until its clock has been checked.

*As built (H6)*:
- **The root part** is `/usr/local/sbin/botfarm-power check|set|off|sleep <time>`, written by `install.sh` (`allow_power_off`)
  with one sudo rule, on a real computer with an RTC alarm only. It checks its arguments itself, sets the alarm and
  reads it back, and goes with the commands that passed the tests above: `rtcwake -m off` and `rtcwake -m mem`.
- **The clock rule** is in its `check`: the clock must be within 2 min of the system's, and at the last start it must
  have been right (the kernel's `setting system clock to`). After a reset the client can't be switched off until it
  has been restarted with a right clock. The reason shows in its settings and in the command's answer.
- **`off` or `sleep` is a client setting**, off by default: Pavel picks what has worked on that computer.
- **Agent** (`Agent::powerOffWhenDone`, `System\PowerSwitch`): clock first, then the goodbye, then off. After a sleep the
  same agent goes on. If the computer is still on 2 min after `off`, it says so and plays on.
- **A time less than 3 min away is refused on the page** (Pavel, 2026-12-25; it was 10): an alarm that rings before the
  computer is off is missed, and it stays off. At first such a time became the same time tomorrow, and the first real try
  switched all three laptops off for a day (2026-12-25). The question now says for how long, and today or tomorrow.
- **The first real try from the page** (2026-12-25, off at 20:25): `dell`, set for 20:32:00, had its kernel up at 20:32:08.
  `msi`, asleep until 20:34:00 without the Wi-Fi wake setting, was awake at 20:34:03. `lenovo`, set for 20:32:00, had its
  kernel up only at 20:33:56. Its earlier starts by the clock took 45 to 85 s, and Linux itself started as fast as ever, so
  the extra time was before Linux; why isn't known. All within the 10 min before an alert.
- **Not in reach of the tests:** sudo's and systemd's own behaviour, and `msi` asleep *without* the Wi-Fi wake setting that
  `wol-test.sh` turned on. The first real try on each computer is the check.

**H7 · By itself.** Client settings: the start times (`22:00`, or every N hours), and off after N idle minutes (default 15; empty:
never). The server decides, since it knows what is queued: no job this client may play, nothing held or spooled, no
update under way, not `paused` by hand. Rules so that it can't go wrong quietly:
- never off without a next start set and read back from the clock; `msi` shows that this isn't enough, so also never
  before that computer has once come back by its clock;
- at least 30 min on after each start, so that a wrong setting can be changed from the dashboard;
- somebody logged in on that computer keeps it on;
- creating a run says which allowed clients are off, and until when.

H6 and H7 change §4.3 (the command, the goodbye, the settings, `info`) and §4.7 if the state is stored.

*As built (H7)*:
- **The ticker decides** (`Clients\AutoOff`), and sends the same `power_off` as the button, so H6's checks hold here too:
  the agent sets the clock and reads it back before it goes. The client page says when it will go off, or why it stays on.
- **It has come back by its clock** when its first heartbeat after a `power_off` comes between `until` and 10 min later.
  This counts for `off` and `sleep` apart, and is forgotten if it comes back later than that. Starts from before H7
  don't count: each laptop needs one try from its page.
- **After a start time that finds it on**, it also stays on for 30 min: otherwise it would go off a minute after 22:00.
- **With a start less than 30 min away** it stays on. A command that failed, or was cancelled with End drain, is tried
  again after 30 min.
- **The start times are in the zone of the browser that set them**, so 08:00 stays 08:00 when the clocks change.
- **Logins** come from `loginctl list-sessions`, not `who`, which prints nothing on these laptops even during an ssh session.
- **Nothing wakes a client early:** games queued while it is off wait for its start, or are played by the others.

---

## 10. Block G · Failures database (replaces `doc/test-failures.md`)

**G1 · Clusters.** `Failures\Signature::of(array $failure): string` per §4.6.
`Failures\Clusterer::assign(failureId)`:
- an existing signature → that cluster (following `merged_into`);
- a new one → a new cluster `status=new` with `title = class: normalized message @ frame`.

If the cluster was `fixed` and the failure's code contains `fixed_in_commit`
(`git -C <repo> merge-base --is-ancestor <fixed> <failure commit>`), the status becomes `regressed`
and alerts. If the code doesn't contain the fix, the failure counts as "on old code", with no change
of status: a run still playing an old code (§1's run `20261130-232354`) doesn't reopen anything.

Wired into `Results::ingest` and `farm import`. `farm failures recluster <project>` re-runs it
after the normalizer changes, keeping manual merges.

Tests: fixtures are real failure texts copied from Nemesis `tools/bot-runs/failures/` (pick ~30
covering the clusters A–I named in its current `doc/test-failures.md`). Assert they group as
written there: that file is the ground truth for the normalizer.

*As built (G1)* (`Failures/Clusterer`, `Signature`, `History` + `GitHistory`, `Store/Clusters`):
- **Checked on Nemesis's whole history** (read-only, into a scratch database): 1,102 failures make 22 clusters, and A, B, C, E, F,
  H and I of its `doc/test-failures.md` are one each. 34 of the files are fixtures (`tests/Server/Failures/fixtures`,
  cut before the moves).
- **D and G are one cluster**: both are rule B2 with the same words. The file told them apart by replaying them. If they
  should be two, that is G2's split.
- **What the normalizer needed**: `Validate after <action>` without its action (A was found after two actions, B after three).
- **An imported failure is made like the kit's** (`LegacyFailure`): the frame is the first one inside `modules/php`, from the
  stack trace if need be, and null if there is none (it was the throw site, often the harness). `Payloads …` is `payload`.
  Without this, a bug's old failures and its new ones would be two clusters.
- **Titles** without a class start with the kind and the rule: `validate C2: validate after …`.
- **Regressions**: `git rev-list -n 1 <fix> ^<commit>` is empty when the commit has the fix (the same answer as
  `merge-base --is-ancestor`, but a commit git doesn't know is an error, not a "no"). When git can't tell, the status stays and
  the event `regression_unknown` is written, once per cluster and code. A dirty code counts as its commit. `regressed` writes
  the event `cluster_regressed`, which alerts.
- **"On old code" isn't stored.** Such a failure counts in the cluster like any other; G3 can compare the codes.
- **`nondeterminism`** (§4.4): a duplicate that differs stores a failure of that kind, with both entries as its text. One
  cluster per project. It is in no run's failure list, since the first result stands.
- **`farm failures recluster <project> [--json]`**: a cluster follows its signature, with its status, notes and merges. If
  several become one, a triaged one is kept, and the emptied ones are merged into it. A failure that isn't where its
  signature points was moved by hand and stays. Failures with no cluster get one.

**G2 · Triage model.**
- Statuses: `new → investigating → fix-pending → fixed`, plus `regressed`, `wontfix`, `flaky`.
- **Notes**: Markdown, with author and time, never edited (deleted since G3); the latest is shown first. Editing writes
  a new note.
- **Links**: commits, BGA bug ids, other clusters.
- `fixed_in_commit` is set when marking fixed (required).
- **Merge** A into B: signatures move, A gets `merged_into=B`, counts recomputed.
- **Split**: move selected failures to a new cluster, and pin their signature there.

Services plus CLI:
```
farm failures <project> [--status new,regressed] [--since 7d] [--json]
farm cluster show <id> [--json] [--samples 3]      # notes, counts per code, sample texts
farm cluster note <id> [--author claude] <markdown | -> # from stdin
farm cluster status <id> <status> [--fixed-in <commit>]
farm cluster merge <from> <into> | split <id> --failures 1,2,3
farm failure show <id> [--json]                     # full text
```
`--json` output is stable and documented in `doc/PROTOCOL.md`, so Claude instances can triage
with it. Tests for every transition and the CLI's JSON shapes.

*As built (G2)* (`Failures/Triage`, `TriageReport`, `Cli/TriageCommands`, `Store/ClusterNotes`): G3's actions go through `Triage`,
and its pages can start from `TriageReport`.
- **Any status can follow any other**, except that `fixed` needs a commit the game's repo has (stored as its full hash, so
  `HEAD` works), and `regressed` needs an earlier fix. By hand, `regressed` is for when git couldn't tell. The last fix stays on
  the cluster when its status moves on.
- **`farm cluster link <id> commit:…|bug:…|cluster:… [--remove]`** was missing from the list above.
- **Merge** also moves the failures and the links. The target keeps its status and title: merging into a `fixed` cluster doesn't
  make it `regressed`, even if the failures came from code with the fix. Notes stay where they were written and are shown with
  the target's.
- **A merged cluster can be read but not changed**; the error names the one to use.
- **Split** pins the signature even if failures with it stay behind, so all new ones go to the new cluster. It starts as `new`,
  so the ticker alerts about it, and has the old one's title when they share a signature. It can undo a merge. It can't take all of a cluster's failures.
- **`cluster show` prints the first 4000 bytes** of each sample (3 by default); a whole text can be 40 KB.
- Notes don't raise `ui.changes` (§4.7). G3's pages don't use it.

**G3 · Failures UI.**
- `/failures?project=`: the cluster list, with status, title, count, on current code / old code,
  first and last seen, the codes seen, and the latest note's first line. Filter by status and
  project; sorted by "new or regressed first, then count in the last 7 days".
- `/clusters/{id}`:
  - header with a status picker, the fixed-in commit, links, merge and split;
  - the notes thread with a Markdown editor (textarea plus preview; a tiny Markdown renderer,
    headings, lists, code, links, no HTML passthrough);
  - counts per code (a bar per code: failed / replayed);
  - the member list (seed, name, code, client, date), each opening the failure viewer;
  - the **Replay** panel (G4).
- `/failures/{id}`: the viewer. `text` is shown with its sections collapsible (message, moves,
  args, traces), long lines wrapped, and search inside. It also shows the copyable local replay
  command from the manifest's `replay` template and the run, client and duration.

*As built (G3)* (`Api/TriageApi`, `Ui/FailurePages`, `Failures/ReplayCommand`, `templates/failures|cluster|failure.php`,
`assets/failures.js`, `cluster.js`, `failure.js`, `triage-views.js`, `markdown.js`, `failure-text.js`):
- `GET /api/ui/failures?since=<etag>`: every project's clusters; the page filters them itself, and keeps the filter in its
  address (`/failures?project=nemesis&status=new,regressed`). `…§4.9's` stands for the keys listed there:
  ```
  {server: {time}, projects: [{name, title, current_code}], clusters: [{project, …§4.9's list, on_current}]}
  ```
- `GET /api/ui/clusters/<id>?members=200&since=<etag>` (`members`: how many failures to list, up to 10,000):
  ```
  {server: {time}, cluster: {§4.9's `cluster show` without samples}, current_code, on_current,
   members: [{id, seed, name, code, client, at}], others: [{id, status, title}]}     // others: what it can be merged into
  ```
- `GET /api/ui/failures/<id>`: `{server: {time}, failure: {§4.9's `failure show`}, cluster: {id, status, title}|null, replay: text|null}`.
- `POST /api/ui/clusters/<id>/…`: `status {status, fixed_in?}`, `note {body}`, `delete-note {note}`, `link {kind, ref}`, `unlink {kind, ref}`,
  `merge {into}`, `split {failures: [ids]}`. The reply is `{cluster, status, count}` of the cluster G2 returns. 409 `refused` has the
  CLI's message. A note from the page is Pavel's.
- **"Current code" is the code of the project's newest run**, imported ones included, not the repo's working tree. Everything else
  is old code.
- **A note can be deleted from the page** (Pavel, 2026-12-23), after a question and for good, Claude's too. It still can't be
  edited, and the CLI has no command for it.
- **Their ETags hash the clusters' rows and the notes' ids, times and lengths**, not `ui.changes`, which every heartbeat raises. So there is no
  migration.
- The bar per code has only the failed games. The replayed ones come with G4, as does the Replay panel.
- The Markdown is rendered in the browser, with every value escaped; a link goes only to `http(s)` or to a page of the dashboard.
- The viewer cuts the text at the headings Nemesis and Robinson write (`── Moves`, `── The args`, `── The last N requests`). A text
  without them gets its moves, args and requests from the failure's `detail`.
- The replay command has the run's environment. An imported failure has none stored, and the page says so.
- Measured on the imported Nemesis history (1,102 failures): the list takes 67 ms, a cluster 6 ms, an unchanged page 3 ms.

**G4 · Replay a cluster.** `farm cluster replay <id> [--code current|<code>] [--failures …] [--clients …]`
and the Replay button create a run (`origin=replay:<cluster>`, priority 10) whose jobs are exactly
the cluster's failed (name, seed, env) triples, deduplicated, on a new snapshot of the repo's
working tree. This ports `tools/replay-failures.sh`: same deduplication, same "one seed once"
rule, but the env is per job (BOT_BRANCH, BOT_CANT_LOSE taken from each failure's entry), so one
run covers them all. The cluster page shows each replay run: N played, M failed (still in this
cluster), K failed elsewhere (other clusters, linked), and a **Mark fixed in <commit>** button when
M = 0. `<commit>` is the replay code's commit; if the code is dirty, the dialog asks for the commit
once Pavel has committed. Tests: replay run creation from a seeded cluster; env per job; the result
summary.

*As built (G4)* (`Failures/Replays`, `RunService::createOf`, `TriageReport::replays`, `jobs.env`):
- **A job can have its own environment** (migration 004, §4.7). The agent used to start a batch with its first game's
  environment; now a batch has games of one environment only. **An older agent mixes them**, so publish the agent
  (`farm agent publish`) before the first replay.
- **The environment comes from the failure text's `Replay:` line**, on top of the run's, not from the entry's fields: the
  server doesn't know what `cantLose` or `branch` mean, and the line is what `replay-failures.sh` read. On Nemesis's imported
  history the two agree for all 1,055 failures whose entry has the fields; the 47 older ones have neither. A variable that isn't in
  `bot.env_allowed` is an error, except `BOT_SEEDS`.
- **A game is a (name, seed, environment)**, so a seed that failed on several codes plays once. Its data set is the old job's:
  `bot.list` isn't asked.
- **`--code <code>`** takes a code that still has its bundle (the project's last 10 runs).
- **Games that ended differently when played twice** (`nondeterminism`) are left out: a replay plays each once.
- **"Mark fixed"** is offered on the newest replay only, once all its games were played and none failed in the cluster. A game
  that crashed or was stopped has no result, so it holds the button back. Failures in other clusters don't, but are shown.
- **`POST /api/ui/clusters/<id>/replay {failures?, code?, clients?}`** replies as `POST /api/ui/runs` does. The page replays all
  or the picked failures on the current code; another code or named clients are for the CLI. The cluster page's JSON has
  `cluster.replays` (§4.9).
- "Restart on current code" on a replay's page plays the same games again, as another replay of the cluster. Its page shows no
  `farm run` command, since seeds alone don't say which games they were.
- Not changed: the failure page's copyable command still has only the environment stored with the failure.

**G5 · Retire the Markdown files.** In each game repo (done during J), `doc/test-failures.md` is
imported once as a note on the matching clusters. Claude does that mapping, Pavel checks it. The
file then becomes a single line pointing to the dashboard and the CLI. Each repo's `CLAUDE.md`, and
the `bga-test-harness` skill's triage section, change to: "triage with `farm failures <project>
--json`; record findings with `farm cluster note`; never write a failures Markdown file". The skill
edit is listed for Pavel; Claude doesn't edit skills unasked.

*As built (J1)* (Nemesis: `tools/bot.php`, `composer.json`, `botfarm.json`, `tools/README.md`; here: `Import/Importer`):
- **`composer bot-farm`** is `tools/bot.php --farm`: it calls `farm run` with `BOT_SEEDS` and those of the manifest's `env_allowed`
  that are set in the shell, then whatever follows `--`. So `BOT_SEEDS=… BOT_BRANCH=… composer bot-farm` reads like the old
  command, and a failure's `Replay:` line still starts with its environment, which `Replays::env` reads.
- **Removed**: `composer bot`, `bot-remote`, `BotRemote.php`, `replay-failures.sh` (now `farm cluster replay`) and
  `setup-bot-linux.sh` (now `install.sh`). `bot-coverage` and `bot-report` stay.
- **`farm import` ran out of memory** (PHP's 128 MB) on Nemesis's 30,564 lines: it held them all decoded. It reads the log a line at
  a time now and keeps only where each line starts, as Robinson's log (111 MB, J2) wouldn't fit even as text. fiftyfirststate's
  `bot-remote sync` had crashed the same way.
- **G5**: `doc/test-failures.md`'s findings A to I are notes on clusters 3, 16, 17, 18, 20 and 21. Statuses were not changed.
- **51st State (J1b)** went the same way. The Oracle computer's 10,010 games were synced first, then its scripts removed. Its
  `Validate` has no rule ids, so the first thing it found goes into the failure's message, which tells the clusters apart. For
  coverage, `tools/bot-runs/stop` still ends a run early.

*As built (J2)* (Robinson, as J1; here: `Import/LegacyFailure`, `Projects/Manifest`):
- **Names**: `scenario 7, 1p×2, seed 5`. `1p` stands for 1 character, so an import label may now be empty (§4.1). Lines older than
  the `characters` field import with a null there, which the test reads as 1, so they can be replayed.
- **Rule ids** like `E8.4.3`, `6` and `CP` are read from old failures too; without that, every Validate failure was one cluster. No
  Nemesis or 51st State failure changed its id (checked on all 1,250 imported ones).
- **Imported**: 274,353 games and 485 failures, in 13 s and 47 MB. 10 failures have no file any more, only their first line.
- **A failure's file may have `×` in its name** (`s1-1p×4-…`): the export and the import refused such paths. The ticker takes the fix
  only after a restart of the server.
- **Checked on `lenovo`**: 70 Robinson and 20 Nemesis games. They did not take turns: `lenovo` had leased all 90 at once, and an agent
  played what it held in the order it came. The server's fair share only acted on leases. Now a leased job carries its run's
  `priority` and `weight` (§4.3, §4.5 changed), and the agent shares its workers by them. An agent does so once it is updated
  (`farm agent publish`).
- **G5**: the tracker's findings are notes on 39 clusters (two of them only say that nobody has looked yet). Statuses were not changed. The file is a single line now; the old text
  is kept in Robinson's `tools/bot-runs/test-failures-until-2026-12-24.md`, as its `doc/` is not in git.
- **Robinson has CI**, and `composer install` there needs the kit: a step clones this repo, which is public, next to it. **Push this
  repo before Robinson** when the kit has changed.

*As built (J3)* (`doc/ADDING_A_PROJECT.md`; `tests/Server/Projects/AddingAProjectTest` keeps its example manifest valid):
- **Tried on Bomb Busters** in a scratch clone, with a farm database of its own: kit, `BotRuns`, `RandomPlayTest`, manifest, import (5,307 games,
  177 failures), a run created, its bundle unpacked and a batch played from it, passing and failing. Not tried: `tools/bot.php`, a real agent.
  Bomb Busters itself was moved in J3c.
- Trickerion and Andromeda's Edge have a bot by now (Q-BF-2 says otherwise). Checked on paper, plus `botfarm-kit list` on both.
- **`botfarm.json` was missing from PhpStorm's upload exclusions** in Nemesis, 51st State and Robinson, whose automatic upload is on.
- **Nothing refuses a `schema_prefix` another project has** (§13, 2); the checklist says to look.

*As built (J3c)* (Bomb Busters, by the checklist, as J1b):
- **Imported**: 5,308 games and 177 failures, as clusters 84 to 92. The 67 games the log has of seed 135 have the names and data `botfarm-kit list` gives.
- **First run on the farm**: seed 136, 76 games, on `lenovo`.
- **G5**: the tracker had no findings, only the bot's baseline, so there was nothing to note. The old text is kept in Bomb Busters's
  `tools/bot-runs/test-failures-until-2026-12-24.md`, as its `doc/` is not in git.
- The 38 old `Validate` failures are one cluster (92): their log lines don't say what was found.
- `bot-farm` checks the knobs (`BOT_INSIGHT=0,5`) before it starts a run.

**J3b · Games that play both ways.** *Pavel does this one himself, with Claude in those repositories (2026-12-24): both have a bot
already and are to get the latest updates.* Leaving the scripts for the farm is only for the games Pavel develops alone. Trickerion
and Andromeda's Edge have other developers, who have no farm:
- Nothing of the old way is removed or changes its behaviour, and nothing they run may need `bga-botfarm`: not `composer install`,
  not the autoloader, not a test. Without `BOTFARM_JOBS` and `BOTFARM_RESULTS`, a game is logged by `BotRuns::record` as now.
- **The kit can't be a path repository there** (D-BF-6): `composer install` fails when `../bga-botfarm` is missing. It is copied (Q-BF-12).
- A failure's `Replay:` line keeps `composer bot -- --filter …`, which works for everyone; the farm reads only its environment.
- A game played by a script on Pavel's Mac is in `runs.jsonl` only: the farm's `new:` knows it after `farm import`.
- `tools/README.md` describes the scripts first, then the farm as Pavel's own addition.

*As built (J3b, Trickerion)* (2026-12-25; Andromeda's Edge is not done):
- **The kit is copied** (Q-BF-12) to `tools/botfarm-kit/`, with an `autoload.php` that `RandomPlayTest` requires: no Composer change but the script
  `bot-farm`, so nobody has to run `composer install` after a pull. `CopiesTest` compares the copy with the kit.
- **Playing a failure again** works both ways: `composer bot-replay` and `tools/replay-failures.sh` read the files the farm exports too.
- **Its messages** name the checks that ran: `Validate/Rules after …`, then `Validate/Rules/Undo after …`. `Signature` reads any such list as
  `Validate after …`; `LegacyFailure` knows rule ids of two letters and a number (`PR2`).
- **Tried**: a clone with no farm next to it (`composer install`, `bot`, `bot-replay`, `replay-failures.sh`); 18 games the same as without the change.
- **Imported**: 56,991 games and 149 failures, clusters 96 to 108.

**J5 · The bot in kw-boilerplate.** *Planned 2026-12-24. Four commits, J5a to J5d, in `~/BGA/kw-boilerplate` but for J5d's texts here.
Q-BF-13 to Q-BF-15 (§11) are answered.*

**What was found** (the four games on the farm, side by side):
- `BotRuns`, `bot.php` and `BotCoverage` do the same in all four, yet 91 to 257 lines differ per file and pair. Much of it comes from one
  thing: each game's own fields (`option, players, opponent`; `scenario, players, characters`; …) are parameters of every method.
  So nothing can be copied whole, and a fix is ported by hand four times.
- `RandomPlayTest` is the same frame four times (loop, checks per move, failure's text, result to the farm) around a few parts of the game's own.
- The boilerplate's example game **can't be finished**: `NextPlayer` has `$gameEnd = false`. A bot has nothing to play to an end.

**The shape** (Q-BF-13): the shared part goes into a folder of its own, `tools/bot/` (`BgaTools\Bot\`), **free of game code**, as
`tools/harness/` is. A sync copies it whole, and block K can move it into a package together with the harness.

| File in `tools/bot/` | What it does | Taken from |
|---|---|---|
| `BotTestCase.php` | abstract test: the game loop, the checks after every move, a player who quits, the climb and its branches, the failure's text and structure, `tearDown()` memory, one result per game to `FarmResults` or to the log | Nemesis (branches, `sendToFarm()`), 51st State (quits, page-load checksums, progression) |
| `BotRuns.php` | the log: `code()`, `entry()`, `record()`, `each()`, `games()`, `parseSeeds()`, `newSeeds()`, the replay line. The game's own fields are **one keyed array**, `['players' => 3, 'seed' => 7]`, never parameters | 51st State, Robinson (`each()`) |
| `Share.php` | a seeded draw per game and knob (`BOT_BRANCH=0.25`), each with a mix of its own; refuses `0,5` | Nemesis `BotRuns::share()` and the three `SEED_MIX` |
| `Bot.php` | base of the game's `RandomPlayer`: the bot's own generator, `pick()`, `chance()` | all four |
| `BotCoverage.php` (J5c, with `bot.php`) | coverage and `never-run.txt`; unused cards only if the game logs them | 51st State |

| The game's own, in `tools/tests/Game/` | What a new game fills in |
|---|---|
| `RandomPlayer.php` | a random move among those the client offers; `PLAYED` and `NOT_PLAYED` with reasons |
| `RandomPlayTest.php` | extends `BotTestCase`: the list of games and their names, table options, `reached()` (round and end reason), the most moves a game may take; the seams of the knobs (what "can't lose" switches off, which decks can be stacked, which round to branch at) |
| `BotCompletenessTest.php` | every action of every state is in `PLAYED` or `NOT_PLAYED` (it runs in `composer test`) |

**Knobs.** `BOT_BRANCH`, `BOT_CANT_LOSE` and `BOT_QUIT`. "Can't lose" does nothing until the game names its seam (Q-BF-15), and its key is in the log
from the first game on. **No stacked decks** (Pavel, 2026-12-24): a random card put on a shuffled deck leaves it a shuffled deck, so Nemesis's
stacking changes nothing, nor does Robinson's but for its Events. Instead there is a hook, `arrangeTable()`, for a rare *pattern* worth forcing
(Bomb Busters's hands). Nemesis and Robinson keep theirs: without it, their old seeds would play other games.

**J5a · An example game that ends.** `NextPlayer` goes to `EndScore` when somebody has 10 points (Q-BF-14); `getGameProgression()` follows
the best score. Tests: a whole game to its end, 100 % progression. To look up first, not to guess: `PlayerTurn::zombie()` says a zombie turn
"cannot end the game", and here one could score the last point (BGA's Zombie_Mode page). Pavel's staged changes there (pcov, B14, B15) are
committed before this one.

*As built (J5a)* (`WINNING_SCORE`, `Players::getBestScore()`, `NextPlayer`, `PlayerTurn::zombie()`):
- **A player who has quit passes instead of scoring the last point.** BGA's Zombie_Mode page couldn't be read (the docs site answers scripts with
  404); forum posts say a zombie turn may not end the game. `debug_playMoves` still plays to the end, as nobody has quit there.
- So a bot game ends only by a player who is still there: J5b's quits must leave at least one.

**J5b · The bot.** `tools/bot/`, the three files above, `tools/tests/Bot/`, the kit in `composer.json` (path repository, `require-dev`), the
`BgaTools\Bot\` autoload line. Played with PHPUnit alone at this point. To watch:
- `botfarm-kit list` calls the provider without the test bootstrap: a constants file it needs is loaded in the provider.
- `Validate`'s rule ids (`P1: …`) are in the assertion's diff, so the `check_pattern` goes with it (step 3 of J3's checklist).
- The bot's generator is never seeded with the game's seed as it is, or both draw the same numbers.
- Memory: every row of the table in the boilerplate's `tools/README.md` holds in `BotTestCase`, so that a new game can't forget one.

*As built (J5b)* (`tools/bot/`, `tools/tests/Bot/`; the example's `RandomPlayer`, `RandomPlayTest`, `BotCompletenessTest`):
- A game's data set is `[seed, ...fields]`, so `--seed-arg` is 0 in every new game.
- `Branching` and `CantLose` are no classes: a few lines of `BotTestCase` on top of `Share`.
- `Harness::loadPage()` got 51st State's `$around` (H20), to see what a page load writes from inside its rolled-back read.
- **Checked**: seeds 1 to 100 (300 games) clean, with quits and branches; a broken rule, a refused move, an endless game and a page load that writes are
  all found. `composer install` in kw-boilerplate now needs `../bga-botfarm`.
- kw-boilerplate's `tools/README.md` and `CLAUDE.md` still say there is no bot: J5c.

**J5c · The farm and the texts.**
- `botfarm.json` with the placeholder names, `tools/bot.php` (`--farm`, `--report`, `--coverage`), Composer's `bot-farm`, `bot-report`,
  `bot-coverage`, `.idea/runConfigurations/Bot_farm.xml` and `Bot_coverage.xml`. `bot.php` reads the schema prefix from `botfarm.json`: one place.
- **`BotManifestTest`**: the manifest's `name` is the game's, and `schema_prefix` is `bga_harness_<name>_bot`. The farm doesn't refuse a prefix two
  games share (§13, 2), and a copied repository is exactly how that would happen. Now `composer test` fails instead.
- `tools/README.md`: "The random-play bot" is rewritten: what to fill in and in which order, how to play, the first farm run
  (`farm project add`, `BOT_SEEDS=1-20 composer bot-farm`), triage with `farm failures`, when to use which knob (measure first).
- `CLAUDE.md`: "No bot yet" goes. In come: a commit that adds a state or an action adds its move to `RandomPlayer`; findings go to
  `farm cluster note`; `tools/bot/` stays free of game code. Phase 0 gets `botfarm.json`. `planning.md`: the bot's block is filling in, not building.
  Main `README.md`: the names table and "the coming random-play bot".
- `tools/CHANGELOG.md`: "No bot code here yet" goes; B1 to B5, B9 to B11, B14 and B15 are now newest here; new entries for the shared folder and the
  quits. B6, B7, B8, B12 and B13 stay in their games. **`sync-status.php` looks for a pattern in one path**, `tools/tests/Game/…`: it has
  to accept `tools/bot/…` as well, or every new game "lacks" what it has.

*As built (J5c)* (`botfarm.json`, `tools/bot.php`, `tools/bot/BotCoverage.php`, `tools/tests/Bot/BotManifestTest.php`, the texts):
- **`tools/bot.php` has no game code**: it reads the name, the schema prefix and the allowed variables from `botfarm.json`, and the report
  groups games by whatever fields they log.
- `BotManifestTest` also checks that every knob is in `env_allowed`, that `results.import.data` fits the test, and that `botfarm.json` is on PhpStorm's
  upload exclusions.
- `bot-farm` refuses a bad knob (`BOT_BRANCH=0,5`) before it calls the farm.
- **Checked**: the server's own parser takes the manifest; a batch played with the manifest's worker command; coverage with pcov. Not checked: the
  PhpStorm run configurations, and a real run (J5d).

**J5d · Proof on a new game.** A copy of the boilerplate in `~/BGA/`, renamed by its own phase 0, and then **only what its README says**: `composer
install`, `composer test`, `farm project add`, 20 seeds on a real client. Then a bug put in on purpose: it must come up as one cluster, and
`farm cluster replay` must play it again. Every step where the README wasn't enough is corrected there. The copy and its project go away afterwards
(how the farm forgets a project is to be looked up; otherwise a farm database of its own, as in J3). Here: `doc/ADDING_A_PROJECT.md`'s row for new
games becomes a pointer to the boilerplate's README, and *As built (J5)*.

*As built (J5d)* (2026-12-24, trial project `bottrial`, played on `lenovo`):
- The renamed copy passed `composer test`, `composer phpstan` and `BOT_SEEDS=1-5` on the Mac with nothing left to fix. The README needed no correction.
- Seeds 1–20 on the client: 60 games passed in under 30 s, at 20 MB peak (`worker_budget_mb` is 300).
- A planted exception with the player's id in its message, seeds 21–40: 27 failures, one cluster. `farm cluster replay` failed 27 of 27 with the bug,
  and passed 27 of 27 without it.
- **Not proven**: filling in a real game's `RandomPlayer`, as the copy plays the boilerplate's example turn; the local client's ports and the
  CSS prefix, which the copy kept.
- **`farm project remove <name> [--yes] [--json]`** (`Projects\ProjectRemover`, migration 005) deletes the project's rows, bundles, export state, its name
  in the clients' settings, and other clusters' links to its clusters; the clients that played it get `purge_workspace`. Without `--yes` it only says
  what would go. The repo and the events stay.
- It refuses while a run is unfinished, and while a client that played the project is not online: SQLite gives the highest ids again after a delete, so
  results still held by that client could land on another game's job.

**Not in J5:**
- **Moving the four games to `tools/bot/`.** They work, and their log lines and cluster history depend on their present format. It is block K's
  question, together with the harness (Q-BF-10).
- **A new game with other developers.** The kit's path repository stops their `composer install` (Q-BF-12), and today no such new game exists. The README
  points to *Games with other developers* in `doc/ADDING_A_PROJECT.md`.
- **The skills.** `bga-test-harness` (its table of projects, "until then ask Pavel before starting a bot", sections 6 and 9) needs new wording. J5c's
  summary has the text, and Pavel puts it in.

---

## 11. Open questions (ask before the commit named)

- ~~**Q-BF-1**~~ CLOSED 2026-12-05 (Pavel): `bga-botfarm`, CLI `farm`. Pavel creates the repo
  (`~/BGA/bga-botfarm`); whether it goes to GitHub is his call later and changes nothing here.
- ~~**Q-BF-2**~~ CLOSED 2026-12-05 (Pavel): the 4th project is **Trickerion** (`~/BGA/bga-trickerion`).
  It has no harness or bot yet; that comes later and is not part of BF. J3 shrinks to
  `doc/ADDING_A_PROJECT.md` (the checklist a future harness/bot for Trickerion or Bomb Busters
  follows to join the farm), verified on paper against Trickerion's layout, with no Trickerion code.
- ~~**Q-BF-3**~~ CLOSED 2026-12-05 (Pavel): Tailscale, on the condition that it's free. The
  Personal plan was free for personal use at last check (Claude's knowledge, not re-checked). H1
  confirms it on tailscale.com/pricing before anything is installed, and stops to ask Pavel if it
  isn't. *Confirmed 2026-12-23: free, for non-commercial use.*
- ~~**Q-BF-4**~~ CLOSED 2026-12-05 (Pavel): Composer path repository
  `../bga-botfarm/packages/bot-kit`, symlinked (D-BF-6). It assumes every game repo sits next to
  `bga-botfarm` in `~/BGA/`. If it causes trouble, switch to a VCS repository; only D3/J2's
  `composer.json` lines and C2's vendor key change.
- ~~**Q-BF-5**~~ CLOSED 2026-12-05 (Pavel): no dashboard password. UI requests are allowed from
  localhost and the tailnet (`100.64.0.0/10`) only; Tailscale identity is enough, since only Pavel's
  devices are on it.
- ~~**Q-BF-6**~~ CLOSED 2026-12-22 (Pavel): macOS notifications only. Another channel (ntfy.sh, Telegram) would be a
  second `Notify\Channel`.
- ~~**Q-BF-7**~~ CLOSED 2026-12-24 (Pavel): 11 GB of the laptop's 16. Not used while H3 is postponed.
- ~~**Q-BF-8**~~ CLOSED 2026-12-24 (Pavel): no. `composer bot` and `bot-remote` are both removed, and `composer bot-farm`
  is the only way to play. Coverage on another computer is dropped until block L; `composer bot-coverage` plays on the Mac.
- **Q-BF-9** (C4): import the whole history (Nemesis 17,912 games and 1,084 failure files;
  Robinson's), or start empty? Proposed: import, since `new:` needs it.
- **Q-BF-10** (block K): start the shared harness package right after J, or after a few weeks of
  the farm in use?
- ~~**Q-BF-12**~~ CLOSED 2026-12-25 (Pavel): the kit is copied into those games, as `tools/botfarm-kit/`, with an `autoload.php` of its own, so their
  `composer.json` gets no dependency. `tests/Kit/CopiesTest` fails when a copy on this computer isn't the kit any more.
- ~~**Q-BF-13**~~ CLOSED 2026-12-24 (Pavel): the bot's shared code lives in `tools/bot/` in kw-boilerplate, free of game code, copied whole by a
  sync and moved into a package by block K. Not in the kit: a change there could break every game's bot on the same day.
- ~~**Q-BF-14**~~ CLOSED 2026-12-24 (Pavel): yes, the example game ends at 10 points.
- ~~**Q-BF-15**~~ CLOSED 2026-12-24 (Pavel): "can't lose" is there, switched off until the game names its seam. Stacked decks are dropped (§10, *J5*, Knobs).
- ~~**Q-BF-11**~~ CLOSED 2026-12-06 (Pavel): Robinson's browser bot (`tools/bga-client`, Playwright)
  is out of scope for BF, possible later as block M.

---

## 12. Commit sequence

Dependencies:
```
A1 ─ A2 ─┬─ B1 ─ B2 ─ B3 ─ B4 ─ B5
         │              └────────┬─ C1 ─ C2 ─ C3 ─ C4
         ├─ D1 ─ D2 ─ D3 (Nemesis repo; needs C1's manifest format)
         └─ E1 ─ E2 ─ E3 (needs C2) ─ E4 (needs B4, D1) ─ E5 ─ E6 (needs C3) ─ E7
 F1 (needs B4, C3) ─ F2 ─ F3 ─ F4 ─ F5
 G1 (needs B4, C4) ─ G2 ─ G3 (needs F2) ─ G4 (needs C3) ─ G5 (with J)
 H1 ─ H2 (needs E7) ─ H5 ─ H6 ─ H7   (H3 dropped, H4 postponed; H5–H7 block nothing)
 J1 … J4, J5a ─ J5b ─ J5c ─ J5d (needs everything above, except what is postponed)
 K, L later
```
**Milestone 1 (walking skeleton) = through E4 + C3**: a run created by `farm run` on the Mac,
played by an agent on the Mac, results in the DB and exported to Nemesis's `runs.jsonl`. Pavel
checks it before F and H start.

| # | Contents | Read before | Done when |
|---|---|---|---|
| A1 | Repo skeleton, CLAUDE.md, PROTOCOL.md (§5) | §0–§4 | `composer test` and `composer phpstan` green on an empty project |
| A2 | Common: Json, Clock, Seeds, CodeId, Log, Protocol DTOs (§5) | Nemesis `tools/tests/Game/BotRuns.php` (parseSeeds), `tools/bot.php` (compactSeeds) | DTO round-trip and seed tests pass |
| B1 | Store, Migrator, migration 001, repositories (§6.1) | §4.7 | 25,000-job insert under 2 s in a test |
| B2 | Kernel, Router, Request/Response, Auth (§6.1) | §4.3 | in-process requests: 401 without a token, JSON errors |
| B3 | Enroll tokens, enroll, heartbeat, commands, ClientStatus (§6.1) | §4.3, D-BF-11 | status boundaries and once-only command delivery tested |
| B4 | Scheduler and result ingest (§6.1, §4.4, §4.5) | §4.4, §4.5 | the scenario list in B4 all tested |
| B5 | Ticker, server start/stop/status, launchd, caffeinate (§6.1) | D-BF-11 | Pavel: `botfarm-server start`, `status` shows both processes, dashboard placeholder answers on 8787 |
| C1 | Manifest validation, `farm project add/list/show/refresh` (§6.2) | §4.1 | every invalid manifest gives a clear message |
| C2 | Snapshot, src and vendor bundles, download endpoints (§6.2) | Nemesis `BotRemote::snapshot()` | fixture repo tests; Nemesis sizes written in §6.2 |
| C3 | `farm run/stop/pause/resume`, RunService, `new:` from DB (§6.2) | Nemesis `bot.php`, `BotRuns::newSeeds` | a run created against a fake `list` |
| C4 | Exporter, `farm import` (§6.2) | Nemesis `BotRuns::record`, `writeFailure` | export byte-identical to a real line; import → export round trip |
| D1 | Kit: FarmCases, FarmResults, `botfarm-kit list` (§7.1) | Nemesis `RandomPlayTest::games()`/`seeds()` | fake test class tests |
| D2 | Kit: FailureReport, MemoryHygiene (§7.1) | Nemesis `RandomPlayTest` GC_EVERY and failure writing | nested-exception and frame tests |
| D3 | **Nemesis repo**: kit wired in, `botfarm.json` (§7.1) | Nemesis `RandomPlayTest`, `BotRuns`, `composer.json` | the three hand checks in D3 |
| E1 | Agent skeleton, enroll, heartbeat loop, Metrics (§7.2) | §4.3 | parsers tested on real fixtures from the laptop and the Mac |
| E2 | MySQL manager (§7.2) | all three repos' `start-db.sh` | Pavel: `botfarm-agent mysql start/status/stop` on the Mac |
| E3 | Workspaces (§7.2) | §4.3 bundles | fake-server tests |
| E4 | Worker pool, results tailing, crash/timeout/cancel/drain (§7.2) | §4.2, §4.4 | fake-worker tests; **Milestone 1** check with Pavel |
| E5 | Memory guard, previous-boot journal check, diagnostics (§7.2) | §1 | scripted-metrics tests |
| E6 | Prefetch, spool, offline; Integration FarmTest (§7.2) | D-BF-11 | FarmTest green under 60 s |
| E7 | Releases, self-update, launcher rollback (§7.7) | §7.7 | update and rollback tests |
| F1 | UI API state and actions (§8) | §4.3 commands | state shape and every action tested |
| F2 | Overview page (§8) | `frontend-design` skill | Pavel: the page live with the Mac agent running |
| F3 | Run page with tallies (§8) | Nemesis `bot.php` `report()`/`tally()` | tallies equal `composer bot-report` for the same run |
| F4 | Client page, charts, settings (§8) | | Pavel: change max workers from the page and see the agent follow |
| F5 | Alerts (§8) | | Pavel: `kill -9` of the agent gives a "lost" notification after 2 min; `systemctl --user stop` gives none |
| G1 | Signature, clusterer, regressions (§10) | Nemesis `doc/test-failures.md`, `tools/bot-runs/failures/` | fixtures group as that file says |
| G2 | Triage model and CLI (§10) | | every transition and JSON shape tested |
| G3 | Failures UI, viewer, notes (§10) | | Pavel: notes and merge from the page |
| G4 | Replay a cluster (§10) | Nemesis `tools/replay-failures.sh` | a replay run created with per-job env; summary shown |
| H1 | Tailscale doc, `doctor`, WSL spike (§9.1) | | spike result written in §9.1 |
| H2 | Linux/WSL installer, systemd user unit (§9.2) | Nemesis `tools/harness/setup-bot-linux.sh` | Pavel: a fresh WSL distro to enrolled agent in one command |
| H3 | *Dropped 2026-12-24.* Windows host script (§9.2) | BotRemote's WSL keep-alive comment | Pavel: reboot without login, the client is back within 2 min |
| H4 | *Postponed 2026-12-24.* Mac client mode (§9.2) | | Pavel: the Mac appears paused; un-pause plays |
| H5 | The agent's goodbye arrives at a shutdown; `lenovo` and `dell` off for a night (§9.3) | §9.3 | a restart of `lenovo` gives no "lost"; Pavel: both are back by themselves after two nights off |
| H6 | Off until a time, from the client page (§9.3) | §4.3, H5's result | every state and refusal tested; Pavel: switch `lenovo` off for an hour from the dashboard |
| H7 | Off when idle, on at set times (§9.3) | H6 | each rule in §9.3 tested; Pavel: a week without going to the attic |
| J1 | **Nemesis**: `composer bot-farm`, remove BotRemote and `bot-remote`, README, PhpStorm run configs, import history, G5 for Nemesis | Nemesis README "The bot on another computer" | a night run from the dashboard on the laptop; Pavel's morning report |
| J1b | **51st State** (`bga-fiftyfirststate`; Pavel, 2026-12-24): as J1. `results.import` gained `labels` and optional parts (§4.1) | Nemesis after J1 | games played on the farm under the names the imported ones have; Pavel: a night run |
| J2 | **Robinson**: kit adapter (its `RandomPlayTest`/`BotRuns` differ), manifest, import, G5 | Robinson `tools/tests/Game/*`, `doc/test-failures.md` | a Robinson run and a Nemesis run share the laptop fairly |
| J3 | `doc/ADDING_A_PROJECT.md`: the checklist for a game joining the farm (manifest, kit wiring, schema prefix, import, G5), for Bomb Busters, and for games with other developers (J3b) | `~/BGA/bga-trickerion` layout, Bomb Busters `tools/` | Pavel reads it; every step names the file it touches |
| J3b | **Trickerion and Andromeda's Edge: both ways** (§10, *J3b*; Pavel, 2026-12-24; he does it himself, in those repositories). Other developers run their bots without a farm, so the scripts stay (`composer bot`, `bot-remote`, `BotRemote.php`, `replay-failures.sh`, `setup-bot-linux.sh`) and `composer bot-farm` comes next to them | Q-BF-12; Nemesis and 51st State after J1 and J1b; both games' `RandomPlayTest`, `BotRuns`, `bot.php` | in a clone with no `bga-botfarm` next to it, `composer install`, `composer test` and `composer bot` work as before; on Pavel's Mac `composer bot-farm` plays |
| J3c | **Bomb Busters** (`bga-bombbusters`; Pavel, 2026-12-24): as J1b, by the checklist: kit, manifest, `composer bot-farm`, the scripts removed, README, PhpStorm run configs, import, G5 | `doc/ADDING_A_PROJECT.md`; 51st State's commit `2fa1629`; Bomb Busters `tools/README.md`, `doc/test-failures.md` | `composer test` green there; games played by an agent under the names the imported ones have; Pavel: a night run |
| J4 | The laptop moved over: old clones, `~/rss.sh`, `~/.rc-test-mysql` cleaned up after a week of farm use | | Pavel's go |
| J5 | **Last step of BF (Pavel, 2026-12-24): the bot goes into kw-boilerplate**, as code and as knowledge. New games start from kw-boilerplate, with a bot, and are tested by it. Planned in §10, *J5*, as the four commits below | §10 *J5*; `~/BGA/kw-boilerplate/tools/README.md` and `CHANGELOG.md` (*Bot*); J3's checklist | J5d is done |
| J5a | **kw-boilerplate**: the example game can be played to its end | Q-BF-14; its `modules/php/States/`, `tools/tests/Game/PlayerTurnTest.php` | `composer test` green there, with a whole game played |
| J5b | **kw-boilerplate**: `tools/bot/` (free of game code), the example's `RandomPlayer`, `RandomPlayTest`, `BotCompletenessTest`, the kit | Q-BF-13, Q-BF-15; `RandomPlayTest`, `BotRuns`, `Branching`, `CantLose` of Nemesis; `RandomPlayTest` and `BotCoverage` of 51st State | seeds 1–20 play clean with PHPUnit; a rule broken on purpose gives a failure with its rule id and a replay line |
| J5c | **kw-boilerplate**: `botfarm.json`, `bot.php`, the commands, `BotManifestTest`, README, `CLAUDE.md`, `planning.md`, CHANGELOG, `sync-status.php` | 51st State's `tools/bot.php` and `tools/README.md`; `doc/ADDING_A_PROJECT.md` | `botfarm-kit list` and a batch played by hand (step 5 of the checklist); `sync-status.php` finds the bot's entries in the boilerplate itself |
| J5d | A new game made from kw-boilerplate, by its README only; the texts here | J5a–J5c | its first farm run is played on a client; a bug put in on purpose becomes one cluster and is replayed; Pavel reads the README |

### 12.1 Later blocks (planned in detail when started)

**K · Shared harness package** (`packages/harness`, `kuwizard/bga-harness`).
- **K1**: move the identical files (`Db.php`, `DbState.php` (5 lines differ from Bomb Busters:
  reconcile), `Jsonc.php`, `bootstrap.php`, `bga_tables.sql`, `paratest-timed.php`) and a
  `botfarm-db start` that replaces `start-db.sh` locally, through the agent's `Mysql` class.
- **K2+**: converge `Harness.php` (~950–1030 lines per game, 1,250–1,300 lines of diff between
  them) and `framework.php` (740–1,020 lines; Nemesis runs BGA's older hybrid state machine,
  Robinson and Bomb Busters the new `GameState` classes). The method is to diff the three per
  method, sort each difference into game-specific, state-machine-variant, or one game fixed it
  first, and ship one commit per file family, with each game's full suite run before and after.
  Its own plan, written at K's start, after Q-BF-10.

**L · Coverage on the farm.** Workers with pcov write per-batch `.cov` files. The agent uploads
them, the server merges with `phpcov` per run and serves the HTML report and `never-run.txt` (port
`BotCoverage`). It is planned when needed: today's `composer bot-coverage` keeps working locally
until then.

**M · Browser bot jobs** (Q-BF-11): Robinson's Playwright client tests as a job type.

---

## 13. The ways this silently goes wrong

1. **A seed that isn't the same game.** The job must carry the exact code, and the worker must run
   the bundle of that code, never a newer workspace. E3 keys workspaces by code. The duplicate
   check (§4.4) catches drift.
2. **Two projects, one MySQL, same schema names.** Each manifest's `schema_prefix` must be
   distinct. C1 was to refuse a prefix used by another project, but it doesn't (found in J3): check by hand.
3. **Exported lines in a different order or shape than `BotRuns::record`**, which breaks
   `composer bot-report`. C4's byte-identical test is the guard.
4. **A memory kill counted as a game failure**, polluting clusters. Memory and crash errors are
   `job_errors`, never `failures`.
5. **The guard killing in a loop** when MySQL alone is too big. After 3 kills in 10 min the agent
   pauses itself and alerts, rather than churn.
6. **Leases expiring because the server slept**, not the client. D-BF-11's 2-min grace, and
   accepting late results.
7. **A fixed cluster "regressing" on old code still being played.** G1 checks ancestry before
   reopening.
8. **The kit pulled into production.** It is `require-dev` only. BGA deploys don't include
   `vendor/` dev deps, but check that the deploy script/SFTP sync excludes `vendor/` in each game
   (J1–J3).
9. **WSL time drift after Windows sleep**, which makes `finished_at` wrong. Heartbeats carry agent
   time; the server stores its own receive time and shows skew over 30 s as a warning (H1
   `doctor`).
10. **An enroll token in shell history.** Tokens are one-time and expire in 24 h; the installer
    reads it from the query string served by the server, not from a command line.
