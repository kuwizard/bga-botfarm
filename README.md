# bga-botfarm

Runs the random-play bot of Pavel's Board Game Arena games on any number of computers, and shows
it all in one web page.

- A **server** on the Mac hands out games to play, keeps every result and failure in a SQLite
  database, and serves the dashboard.
- An **agent** on each client computer plays the games it is given, for the projects it is
  allowed, and updates itself.
- A small **kit** (`packages/bot-kit`) inside each game repo lets its PHPUnit bot play a batch of
  games handed out by the farm.

The plan, with the reasons behind every decision, is [`doc/PLAN.md`](doc/PLAN.md). The agent ↔
server contracts are in [`doc/PROTOCOL.md`](doc/PROTOCOL.md). How the computers reach each other
(Tailscale), and `bin/botfarm-server doctor`, are in [`doc/NETWORK.md`](doc/NETWORK.md). How a game joins the
farm is in [`doc/ADDING_A_PROJECT.md`](doc/ADDING_A_PROJECT.md).

## A new client

Put the computer on the tailnet ([`doc/NETWORK.md`](doc/NETWORK.md) §2), then on the Mac:

```sh
bin/farm agent publish   # once, and after each change of the agent
bin/farm enroll-token    # prints the command to run on the client (Ubuntu, or Ubuntu in WSL 2)
```

## Development

Requires PHP 8.4+ with `pdo_sqlite`, `curl`, `pcntl`, `posix` and `zlib`.

```sh
composer install
composer test      # PHPUnit
composer phpstan   # PHPStan, level 8 with strict rules
```
