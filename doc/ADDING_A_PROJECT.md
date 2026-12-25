# Adding a game to the farm

The checklist for a BGA game whose random-play bot joins the farm. Every step names the files it touches; paths are in the
game's repository unless they start with `bga-botfarm/`. The reasons are in [`PLAN.md`](PLAN.md): §4.1 (the manifest), §4.2 (the
kit's files), §4.6 (failures).

**Which steps:**

| The game | Do |
|---|---|
| Pavel's own, with the old scripts (as Bomb Busters had) | steps 1 to 10 |
| New, made from kw-boilerplate since 2026-12-24 (it has `tools/bot/`) | nothing here: *Making it play this game* in its own `tools/README.md` |
| Pavel's own and older, with no bot yet | `tools/bot/` from kw-boilerplate (its `tools/CHANGELOG.md`, *Bot*), then steps 1 to 9. Skip what only removes or imports old things |
| With other developers (Trickerion, Andromeda's Edge) | *Games with other developers* below, which changes some steps |

**Copy from** `bga-fiftyfirststate` (commit `2fa1629`: the whole move in one commit, one log line per game, `Validate` without
rule ids). For branched games or rule ids copy from `bga-nemesisretaliation` (`e5c9cd1`, then `c560969`) or `bga-robinsoncrusoe`.

**Bomb Busters** was moved by this list (2026-12-24). Its values are the examples here.

## Before you start

- **`botfarm.json` is on PhpStorm's upload exclusions** (`.idea/deployment.xml`; Settings → Deployment → Options → *Exclude items by name*), before step 4
  creates it: with automatic upload on, it goes to BGA at once. `vendor`, `tools`, `composer.json` and `composer.lock` must be there too.
- The repository sits next to `bga-botfarm` in `~/BGA/`.
- `tools/tests/Game/RandomPlayTest.php` exists, in PHPUnit group `bot`. Its static data provider yields
  `name => [arguments]`, one game per seed, reads `BOT_SEEDS`, and has the seed at a fixed index. A game's name is unique and the
  same on every computer.
- `tools/tests/Game/BotRuns.php` has `code()` that returns `BOT_CODE` when it is set. A client has no git repository.
- The harness (`tools/harness/Harness.php`) takes its schema prefix from `HARNESS_DB_SCHEMA` and has `release()`.
- `tools/tests/phpunit.xml` sets `memory_limit` to 1G.
- `composer test` is green.
- If the game played on another computer with the old scripts: `composer bot-remote sync`, to bring its games home before
  step 6 removes the script and step 9 imports the log.

## The steps

### 1. The kit: `composer.json`, `composer.lock`

```json
"repositories": [
    {"type": "path", "url": "../bga-botfarm/packages/bot-kit", "options": {"symlink": true}}
],
"require-dev": {
    "kuwizard/bga-bot-kit": "*@dev"
}
```

Then `composer update kuwizard/bga-bot-kit`, which leaves the other packages as they are. Keep it in `require-dev`: the kit must
never reach production.

If the repository has CI (`.github/workflows/ci.yml`), `composer install` there needs the kit too: clone `bga-botfarm` next to it
first, as Robinson's does. After a change to the kit, push `bga-botfarm` before the game.

### 2. The log line without the log: `tools/tests/Game/BotRuns.php`

On the farm a worker writes nothing into `tools/bot-runs/`: it hands the line to the kit, and the server writes the line and the
failure's file on the Mac.

- Split `record()`: a new `entry(…)` returns the array `record()` logs and writes nothing. `record()` calls it, writes the failure's
  file and appends the line.
- Split `writeFailure()` too, so that `entry()` can fill in `file` (a path from the repository's root) without writing the file.
- `replayCommand()`: `composer bot -- --filter '…'` becomes `composer bot-farm -- --only '…'`. Keep the variables in front. A replay on
  the farm reads them from this line.
- If a test checks the command (`tools/tests/Game/BotRunsTest.php` in 51st State), change it as well.

### 3. The test: `tools/tests/Game/RandomPlayTest.php`

- **The games.** `use FarmCases;`. Rename the provider's body to `gamesFromSeeds()`, and make the provider
  `return self::farmCases(fn() => self::gamesFromSeeds());`.
- **Its constants.** `botfarm-kit list` calls the provider without the test bootstrap. A game file it needs has to be loaded in
  `gamesFromSeeds()` with `require_once` (`modules/php/constants.inc.php` in Nemesis, `modules/php/Data/Missions.php` in Bomb Busters).
- **Memory and time.** In `setUp()`: `MemoryHygiene::startGame();` and `$this->startedAt = hrtime(true);`. After each move:
  `MemoryHygiene::afterMove(count($this->moves));`, in place of the game's own `gc_collect_cycles()` every N moves. In `tearDown()`: drop
  the table, `release()` the harness, `unset($this->h)`, `gc_collect_cycles()`. When the trait `PlaysTheGame` has a `tearDown()`
  (Bomb Busters, 51st State), import it under another name and call it: `use PlaysTheGame { tearDown as private dropTheTable; }`.
- **The result.** Where the test called `BotRuns::record()`, call a `record()` of its own: without `FarmResults::enabled()` it calls
  `BotRuns::record()` as before, otherwise `FarmResults::record()` with `BotRuns::entry(…)` and, for a failure, the next point.
- **The failure.** `FailureReport::fromThrowable()`, with `kind`, `moves`, `trace`, `text` (what the failure's file holds) and, if the
  test keeps them, `args`. Check two things, as clusters depend on them:
  - `kind` is matched on how this game's messages start: `Validate after …` in most, `Validate/Rules after …` in Trickerion.
  - What `Validate` found is in the assertion's diff, not in its message. With rule ids (`C2: …`), pass the message with the diff and a
    `check_pattern` (Nemesis, Robinson). Without them (Bomb Busters, 51st State), add the first find to the message. Otherwise every
    `Validate` failure is one cluster.
- **Several lines for one game** (branches): one job is one result. The last line is the entry, the ones before it go into its
  `branches` (Nemesis's `sendToFarm()`).

### 4. The manifest: `botfarm.json`

Bomb Busters's:

```json
{
  "name": "bombbusters",
  "title": "Bomb Busters",
  "requires": { "php": ">=8.4", "extensions": ["mysqli", "mbstring"], "mysql": "8.4" },
  "bundle": { "exclude": ["img/", "doc/", "src/", "tools/bot-runs/", "tools/bga-client/", "node_modules/"] },
  "bot": {
    "list": ["php", "vendor/bin/botfarm-kit", "list", "--test", "BgaTools\\Tests\\Game\\RandomPlayTest", "--provider", "games", "--seed-arg", "2"],
    "worker": ["php", "-d", "pcov.enabled=0", "vendor/bin/phpunit", "-c", "tools/tests/phpunit.xml", "--group", "bot", "--filter", "RandomPlayTest", "--do-not-cache-result", "--no-progress"],
    "batch_size": 10,
    "job_timeout_s": 1800,
    "worker_budget_mb": 300,
    "schema_prefix": "bga_harness_bb_bot",
    "env": { "HARNESS_TRACE": "0", "XDEBUG_MODE": "off" },
    "env_allowed": ["BOT_INSIGHT", "BOT_CANT_LOSE", "BOT_STACKED", "HARNESS_SNAPSHOTS", "HARNESS_KEEP_DB"]
  },
  "results": {
    "export_dir": "tools/bot-runs",
    "tally": ["round", "end"],
    "splits": {
      "Can lose": "cantLose == false",
      "Can't lose": "cantLose == true"
    },
    "import": { "name": "mission {mission}, {players}p, seed {seed}", "data": ["mission", "players", "seed"] }
  },
  "replay": "BOT_SEEDS={seed} {env} composer bot-farm -- --only '{name}'"
}
```

What to change for another game:

| Key | What to put |
|---|---|
| `name` | `[a-z0-9-]+`. It can't change later: runs refer to it |
| `requires` | what the game code and the harness need; a client that lacks it isn't given this game |
| `bundle.exclude` | big folders the server code doesn't read. Git-ignored files are never sent; untracked ones are |
| `bot.list` | the test class, its provider, and the index of the seed in the data set, from 0 |
| `bot.schema_prefix` | the one `tools/bot.php` used (`HARNESS_DB_SCHEMA`), different from the tests' own. **No other game may have it, and the farm doesn't check**: `grep schema_prefix ~/BGA/*/botfarm.json`. Taken: `bga_harness_nemesis_bot`, `bga_harness_fs_bot`, `bga_harness_robinson_bot`, `bga_harness_bb_bot` (Bomb Busters). `bga_harness_tr_bot` (Trickerion). Meant for: `bga_harness_ae_bot` (Andromeda's Edge) |
| `bot.env_allowed` | every variable the bot reads, `BOT_SEEDS` aside. **One that stands in a failure's `Replay:` line and is missing here makes `farm cluster replay` refuse the cluster** |
| `results.tally`, `splits` | keys of the log line counted on the run page. Splits know `==`, `!=` and `&&` (§4.1) |
| `results.import` | how `bot.list` names a game, from the fields of an old log line. `labels` and `[…]` for values that read differently in the name (51st State, Robinson) |

After any later change to this file: `farm project refresh <name>`. The server keeps its own copy.

### 5. Try it here, before the farm knows the game

```bash
BOT_SEEDS=1 php vendor/bin/botfarm-kit list --test 'BgaTools\Tests\Game\RandomPlayTest' --provider games --seed-arg 2
```

It prints one JSON line per game and nothing else. Then play two of them as an agent would (MySQL up, `tools/harness/start-db.sh`), with
the names and data the list printed:

```bash
printf '%s\n' '{"job":1,"name":"mission 1, 2p, seed 1","data":[1,2,1]}' '{"job":2,"name":"mission 1, 3p, seed 1","data":[1,3,1]}' > /tmp/jobs.jsonl
BOTFARM_JOBS=/tmp/jobs.jsonl BOTFARM_RESULTS=/tmp/results.jsonl BOT_RUN=try BOT_CODE=try HARNESS_DB_SCHEMA=bga_harness_bb_bot \
  HARNESS_TRACE=0 XDEBUG_MODE=off vendor/bin/phpunit -c tools/tests/phpunit.xml --group bot --filter RandomPlayTest
```

- `/tmp/results.jsonl` gets one line per game, and `tools/bot-runs/runs.jsonl` gets none.
- Add a line to `tools/tests/Game/Checks/Validate.php` that always fails, and play again: `failure.message` names what was found, `kind` is
  `validate`, `text` has the `Replay:` line. Take the line out again.
- `composer test` is still green.

### 6. The commands: `tools/bot.php`, `composer.json`

- `tools/bot.php`: copy 51st State's `farm()` function and its modes `--farm`, `--report` and `--coverage`. Keep this game's own `report()`,
  its schema prefix, and whatever it checks before coverage (Bomb Busters's knobs).
- `composer.json`, `scripts`: `bot-farm` (`@php tools/bot.php --farm`) comes in, `bot` and `bot-remote` go, `bot-report` and `bot-coverage` stay.
- Delete `tools/tests/Game/BotRemote.php`, `tools/replay-failures.sh` (now `farm cluster replay`) and `tools/harness/setup-bot-linux.sh` (now the
  agent's installer).
- `grep -rnE 'composer bot\b|bot-remote|BotRemote|replay-failures|setup-bot-linux' tools README.md .gitignore .github` finds the comments
  left over, among them `tools/tests/Game/BotCoverage.php`, `tools/tests/phpunit.xml` and `tools/harness/start-db.sh`.

### 7. The texts and the IDE: `tools/README.md`, `README.md`, `.idea/`

- `tools/README.md` (Robinson: `README.md`): the bot's section, after 51st State's. How to play, where failures are triaged, how to debug one
  game here with PHPUnit. *The bot on another computer* goes. Say that code ids of uncommitted code differ from before the move: the farm's
  count new files too.
- `.idea/runConfigurations/` (local, not in git): `Bot_farm.xml` (`tools/bot.php --farm`, `BOT_SEEDS=new:100`) and `Bot_coverage.xml` replace
  `Bot_local`, `Bot_remote`, `Bot_sync_remote`, `Bot_stop_remote` and `Bot_coverage_remote`.

### 8. Git

`git add` the new `botfarm.json` and everything changed or deleted. Pavel commits. A run takes the working tree as it is, so steps 9 and 10 don't
have to wait for the commit.

### 9. Register, import, play: nothing in the repository changes but `tools/bot-runs/`

```bash
farm project add ~/BGA/bga-bombbusters
farm import bombbusters                                         # the old log, before the first run: `new:` skips its seeds
farm failures bombbusters                                       # do the clusters make sense?
BOT_SEEDS=new:2 composer bot-farm                               # in the game's repository
```

- The import says how many games and failures it read. Bomb Busters: 5,307 games, 177 failures (4 without their file), under a second.
- One imported name must be exactly what `botfarm-kit list` prints for the same game. If not, `results.import` is wrong: the `--only`
  command of an old failure then finds no game, and a wrong `data` makes a replay play another one. Get it right before the import, as a second
  one doesn't change the games already there.
- Old `Validate` failures without rule ids come in as one cluster (38 of Bomb Busters's 177), since their log line doesn't say what was
  found. New ones get clusters of their own.
- On the run's page: the games end, tallies and splits have numbers, the lines arrive in `tools/bot-runs/runs.jsonl` with `client` and `job`, and
  `composer bot-report` reads them.
- After a longer run, compare the peak memory with `worker_budget_mb` and the longest game with `job_timeout_s`.

### 10. Failures move to the farm: `doc/test-failures.md`, `CLAUDE.md` (G5)

- Put each finding of `doc/test-failures.md` as a note on its cluster: `farm cluster note <id> --author claude -`, the text on stdin. Find the
  cluster by its message and frame (`farm failures <name>`, `farm cluster show <id>`). Don't change statuses. Pavel checks the mapping.
- Keep what is no failure, like Bomb Busters's *Bot baseline*: it has no cluster to go to.
- The file becomes a single line that points to `http://localhost:8787/failures?project=<name>` and `farm failures <name>`. If `doc/` isn't in
  git, as in Bomb Busters, first copy the old text to `tools/bot-runs/test-failures-until-<date>.md`.
- `CLAUDE.md`, if the repository has one: triage with `farm failures <name> --json`, findings with `farm cluster note`, never in a Markdown file.

## Games with other developers

Trickerion and Andromeda's Edge (PLAN.md §10, *J3b*). **Trickerion was moved by this table (2026-12-25): copy from it.** The others have no farm, so the farm comes **next to** the scripts. Nothing they run may
need `bga-botfarm`: not `composer install`, not the autoloader, not a test.

| Step | What is different |
|---|---|
| 1, `composer.json` | **Not the path repository**: `composer install` fails without `../bga-botfarm`. The kit is copied instead (Q-BF-12): `packages/bot-kit/src` and `bin` to `tools/botfarm-kit/`, with Trickerion's `tools/botfarm-kit/autoload.php`, which `RandomPlayTest.php` requires. Add the game to `tests/Kit/CopiesTest.php` |
| 2, `BotRuns.php` | the `entry()` split is the same. `replayCommand()` stays `composer bot -- --filter …`, which works for everyone. The farm reads only its variables |
| 3, `RandomPlayTest.php` | the same. Without `BOTFARM_JOBS` and `BOTFARM_RESULTS` it must log as before. Trickerion's `BOT_REPLAY` branch stays in `gamesFromSeeds()`, and its `kind` has to match `Validate/`, as more checks join the list (`Validate/Rules/Undo after`) |
| 4, `botfarm.json` | `bot.list` runs `tools/botfarm-kit/bin/botfarm-kit`; both games: `--seed-arg 2`, `"import": {"name": "{players}p {variant}, seed {seed}", "data": ["players", "variant", "seed"]}`, `env_allowed` with `BOT_FULL_DIFF`. Leave out what only makes sense at the computer that plays: `BOT_REPLAY`, `BOT_KEEP_FAILED`, `BOT_TIMING`, `BOT_STOP_AFTER` |
| 6, `tools/bot.php`, `composer.json` | only **add** `--farm` and `bot-farm`. Nothing is removed: `bot`, `bot-remote`, `BotRemote.php`, `replay-failures.sh`, `setup-bot-linux.sh` stay. `farm()` says so when there is no farm next to the repository |
| 7, `tools/README.md` | the scripts first, then the farm as Pavel's addition |
| 9, import | a game Pavel plays with a script is only in `runs.jsonl`: run `farm import <name>` again before a `new:` run on the farm |
| 10, failures | Pavel's go to the farm. What the others read stays in the repository (`tools/bugs.md` in Andromeda's Edge) |

Last check, for these games only: clone the repository into an empty folder with no `bga-botfarm` next to it, and run `composer install`,
`composer test` and `BOT_SEEDS=1 composer bot` there.

Checked so far, on paper but for one thing: `botfarm-kit list` prints both games' lists from their repositories as they are.
