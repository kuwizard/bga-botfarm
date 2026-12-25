<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

use Botfarm\Common\Clock;
use Botfarm\Common\Seeds;
use Botfarm\Common\Time;
use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\Bundler;
use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Bundles\CodeBundles;
use Botfarm\Server\Bundles\Pruner;
use Botfarm\Server\Bundles\Snapshotter;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Projects\ProjectRegistry;
use Botfarm\Server\Scheduler\ProjectRules;
use Botfarm\Server\Scheduler\RunLifecycle;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\Store;

/**
 * Creating, stopping, pausing and resuming runs (PLAN.md §6.2 C3). `farm` and the dashboard (F1)
 * both call it, so they can't differ.
 */
final class RunService
{
    /** A spec that expands to more games than this is a typo, not a run (`1-99999999`). */
    public const int MAX_SEEDS = 100_000;
    /** How often `new:` seeds are picked before giving up, when other runs keep taking them meanwhile. */
    public const int MAX_PICKS = 5;

    public function __construct(
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly ProjectRegistry $projects,
        private readonly CodeBundles $bundles,
        private readonly Pruner $pruner,
        private readonly GameLister $lister,
        private readonly RunLifecycle $lifecycle,
        private readonly Runs $runs,
        private readonly Jobs $jobs,
        private readonly Clients $clients,
    ) {
    }

    /** The service on a store, with the real snapshotter and bundler: what `farm` and the dashboard use. */
    public static function on(Store $store, Clock $clock, BundleStore $bundles, GameLister $lister = new ProcessGameLister()): self
    {
        $codes = new Codes($store);
        $runs = new Runs($store);

        return new self(
            $store,
            $clock,
            new ProjectRegistry(new Projects($store), $clock),
            new CodeBundles(new Snapshotter(), new Bundler($bundles), $codes, $clock),
            new Pruner($bundles, $codes, $runs),
            $lister,
            new RunLifecycle($store),
            $runs,
            new Jobs($store),
            new Clients($store),
        );
    }

    /**
     * Snapshots and bundles the repo, picks the seeds, lists the games, and inserts the run with its
     * jobs. Nothing is stopped or stored until the games are listed and the bundle is built.
     *
     * Listing and bundling take seconds, too long to hold the database. So `new:` seeds are checked again when the run
     * is stored, and picked anew if another run took one of them meanwhile.
     *
     * @throws RunError
     * @throws \Botfarm\Server\Projects\ProjectError when the project isn't registered
     */
    public function create(RunOptions $options): CreatedRun
    {
        $project = $this->projects->get($options->project);
        $env = $this->checkEnv($project, $options->env);
        $this->checkSettings($options);
        $only = $options->only === null ? null : self::onlyPattern($options->only);

        for ($pick = 1; ; $pick++) {
            try {
                return $this->pickAndStart($project, $options, $env, $only);
            } catch (SeedsTaken $e) {
                if ($pick >= self::MAX_PICKS) {
                    throw $e;
                }
            }
        }
    }

    /**
     * @param array<string, string> $env
     * @throws RunError
     */
    private function pickAndStart(Project $project, RunOptions $options, array $env, ?string $only): CreatedRun
    {
        $seeds = $this->pickSeeds($project, $options->seeds);
        $games = $this->lister->list($project, Seeds::compact($seeds), $env);
        if ($only !== null) {
            $games = array_values(array_filter($games, static fn(array $game): bool => preg_match($only, $game['name']) === 1));
        }
        if ($games === []) {
            throw new RunError(
                "No games to play: bot.list gave none for seeds {$options->seeds}" . ($options->only === null ? '' : " matching /{$options->only}/"),
            );
        }

        // Seeds named one by one may be played again; only `new:` promises they weren't
        return $this->start($project, $options, $env, $games, fresh: str_starts_with($options->seeds, 'new:') ? $seeds : []);
    }

    /**
     * A run of exactly these games, each with its own environment: a cluster's replay (G4). The options' seeds, env and
     * `only` count for nothing.
     *
     * @param non-empty-list<array{name: string, data: list<mixed>, seed: int, env: array<string, string>}> $games
     * @param ?string $code one bundled before; null = the repo as it is now
     * @throws RunError
     * @throws \Botfarm\Server\Projects\ProjectError when the project isn't registered
     */
    public function createOf(array $games, RunOptions $options, ?string $code = null): CreatedRun
    {
        $project = $this->projects->get($options->project);
        foreach ($games as $game) {
            $this->checkEnv($project, $game['env']);
        }
        $this->checkSettings($options);

        return $this->start($project, $options, [], $games, $code);
    }

    /**
     * @param array<string, string> $env
     * @param non-empty-list<array{name: string, data: list<mixed>, seed: int, env?: ?array<string, string>}> $games
     * @param list<int> $fresh seeds no run may have taken
     * @throws RunError
     * @throws SeedsTaken when one did; nothing is stopped or stored then
     */
    private function start(Project $project, RunOptions $options, array $env, array $games, ?string $bundled = null, array $fresh = []): CreatedRun
    {
        try {
            $code = $bundled === null ? $this->bundles->prepare($project) : $this->bundles->existing($project, $bundled);
        } catch (BundleException $e) {
            throw new RunError($bundled === null ? "Cannot bundle {$project->name}: {$e->getMessage()}" : $e->getMessage(), 0, $e);
        }

        $now = $this->clock->now();
        // The write lock is held from the check to the insert, so no other run can take the seeds in between
        [$id, $replaced] = $this->store->transaction(function () use ($project, $code, $options, $env, $games, $fresh, $now): array {
            // Before the stops: they cancel games, whose seeds would then look free
            if ($fresh !== [] && array_intersect($fresh, $this->jobs->playedSeeds($project->id)) !== []) {
                throw new SeedsTaken("Other runs of {$project->name} keep taking the new seeds; try again");
            }
            $replaced = [];
            foreach ($options->replace ? $this->runs->activeIds($project->id) : [] as $active) {
                if ($this->lifecycle->stop($active, $now)) {
                    $replaced[] = $active;
                }
            }
            $id = $this->freeId($project->name, $now);
            $this->runs->create(
                $id, $project->id, $code->id, Seeds::compact(array_column($games, 'seed')), count($games), $now,
                priority: $options->priority, weight: $options->weight, env: $env, onlyFilter: $options->only,
                clients: $options->clients, offlineHours: $options->offlineHours, origin: $options->origin, note: $options->note,
            );
            $this->jobs->insertMany($id, $games);

            return [$id, $replaced];
        });
        // After the insert, so the new code is among the kept ones
        $this->pruner->prune($project);

        $run = $this->runs->get($id) ?? throw new \LogicException("Run {$id} vanished after it was created");

        return new CreatedRun($run, $code->code, $replaced, $this->off($run, $project));
    }

    /** @return array<string, string> client → until when it is off, of those that could play the run */
    private function off(Run $run, Project $project): array
    {
        $now = $this->clock->now();
        $off = [];
        foreach ($this->clients->all() as $client) {
            $status = ClientStatus::of($client, $now, $now);
            if ($status->state === ClientState::Off && $status->offUntil !== null && $run->isFor($client->name)
                && Scheduler::whyNot($client, $project->name, ProjectRules::of($project)) === null) {
                $off[$client->name] = Time::format($status->offUntil);
            }
        }

        return $off;
    }

    /** @throws RunError */
    public function stop(string $runId): Run
    {
        return $this->change($runId, 'stop', fn(): bool => $this->lifecycle->stop($runId, $this->clock->now()));
    }

    /** @throws RunError */
    public function pause(string $runId): Run
    {
        return $this->change($runId, 'pause', fn(): bool => $this->lifecycle->pause($runId));
    }

    /** @throws RunError */
    public function resume(string $runId): Run
    {
        return $this->change($runId, 'resume', fn(): bool => $this->lifecycle->resume($runId, $this->clock->now()));
    }

    /**
     * The same games with the same settings on the repo as it is now, instead of the project's active
     * runs (`farm run --replace`). The games come from the run's seeds and `--only`, listed again; a replay's are taken
     * over as they are, and it stays its cluster's replay.
     *
     * @throws RunError
     * @throws \Botfarm\Server\Projects\ProjectError
     */
    public function restartOnCurrent(string $runId, string $origin): CreatedRun
    {
        $run = $this->fetch($runId);
        $project = (new Projects($this->store))->get($run->projectId) ?? throw new \LogicException("Run {$runId} has no project"); // a foreign key

        $options = new RunOptions(
            $project->name, $run->seeds, $run->env, $run->onlyFilter, $run->clients, $run->priority, $run->weight, $run->offlineHours,
            replace: true, note: $run->note, origin: $run->isReplay() ? (string) $run->origin : $origin,
        );
        if (!$run->isReplay()) {
            return $this->create($options);
        }
        $games = array_map(static fn(array $game): array => [...$game, 'env' => $game['env'] ?? []], $this->jobs->games($runId));

        return $this->createOf($games === [] ? throw new RunError("{$runId} has no games") : $games, $options);
    }

    /** Counts from the next lease on; the games already handed out stay where they are. @throws RunError */
    public function setPriority(string $runId, int $priority): Run
    {
        return $this->change($runId, 'change the priority of', fn(): bool => $this->whileActive($runId, fn() => $this->runs->setPriority($runId, $priority)));
    }

    /**
     * Which clients may play it. Games held by the others go back to the queue, except those being played
     * ({@see Scheduler::takeBack()}).
     *
     * @param ?list<string> $clients names; null = any
     * @throws RunError
     */
    public function setClients(string $runId, ?array $clients): Run
    {
        $this->checkClients($clients);

        return $this->changeClients($runId, static fn(): ?array => $clients);
    }

    /**
     * One more client for an active run. It gets its share at once, from what the others hold too.
     *
     * @throws RunError also when the client could play none of its games
     */
    public function includeClient(string $runId, string $name): Run
    {
        $this->checkClients([$name]);

        return $this->changeClients($runId, function (Run $run) use ($name): array {
            if ($run->clients === null || $run->isFor($name)) {
                throw new RunError("{$name} may play {$run->id} already");
            }
            $why = $this->playersOf($run)[$name];

            return $why === null ? [...$run->clients, $name] : throw new RunError("Cannot include {$name} in {$run->id}: {$why}");
        });
    }

    /**
     * One client less for an active run. A run any client may play then names the others, so one enrolled later
     * isn't among them.
     *
     * @throws RunError also when no other client could play it
     */
    public function excludeClient(string $runId, string $name): Run
    {
        $this->checkClients([$name]);

        return $this->changeClients($runId, function (Run $run) use ($name): array {
            if (!$run->isFor($name)) {
                throw new RunError("{$name} doesn't play {$run->id}");
            }
            $players = $this->playersOf($run);
            $others = array_values(array_diff($run->clients ?? array_keys($players), [$name]));
            if (!array_any($others, static fn(string $other): bool => array_key_exists($other, $players) && $players[$other] === null)) {
                throw new RunError("Cannot exclude {$name} from {$run->id}: no other client could play it");
            }

            return $others;
        });
    }

    /** @return array<string, ?string> each enrolled client, and why it could not play the run, if so */
    private function playersOf(Run $run): array
    {
        $project = (new Projects($this->store))->get($run->projectId) ?? throw new \LogicException("Run {$run->id} has no project"); // a foreign key
        $rules = ProjectRules::of($project);
        $players = [];
        foreach ($this->clients->all() as $client) {
            $players[$client->name] = Scheduler::whyNot($client, $project->name, $rules);
        }

        return $players;
    }

    /**
     * @param \Closure(Run): ?list<string> $choose called with the run as it is under the write lock
     * @throws RunError
     */
    private function changeClients(string $runId, \Closure $choose): Run
    {
        return $this->change($runId, 'change the clients of', fn(): bool => $this->whileActive($runId, function () use ($runId, $choose): void {
            $this->runs->setClients($runId, $choose($this->fetch($runId)));
            (new Scheduler($this->store, $this->clock))->takeBack($runId);
        }));
    }

    /** @param callable(): void $apply */
    private function whileActive(string $runId, callable $apply): bool
    {
        return $this->store->transaction(function () use ($runId, $apply): bool {
            if (!in_array($this->fetch($runId)->status, [RunStatus::Queued, RunStatus::Running, RunStatus::Paused], true)) {
                return false;
            }
            $apply();

            return true;
        });
    }

    /** @param callable(): bool $apply */
    private function change(string $runId, string $verb, callable $apply): Run
    {
        $before = $this->fetch($runId);
        if (!$apply()) {
            throw new RunError("Cannot {$verb} {$runId}: it is {$before->status->value}");
        }

        return $this->fetch($runId);
    }

    /** @throws RunError */
    private function fetch(string $runId): Run
    {
        return $this->runs->get($runId) ?? throw new RunError("No run {$runId}");
    }

    /**
     * @return list<int>
     * @throws RunError
     */
    private function pickSeeds(Project $project, string $spec): array
    {
        if (preg_match('/^new:([1-9]\d{0,5})$/D', $spec, $m) === 1) {
            $count = (int) $m[1];
            if ($count > self::MAX_SEEDS) {
                throw new RunError("new:{$count} is more than " . self::MAX_SEEDS . ' games');
            }

            return Seeds::newSeeds($count, $this->jobs->playedSeeds($project->id));
        }
        $part = '\d{1,9}(?:-\d{1,9})?';
        if (preg_match("/^{$part}(?:,{$part})*$/D", $spec) !== 1) {
            throw new RunError("--seeds must be new:N or a spec like 7, 3,9, 1-20 or 1-3,7, got \"{$spec}\"");
        }
        $size = 0;
        foreach (explode(',', $spec) as $range) {
            [$from, $to] = array_map(intval(...), explode('-', $range) + [1 => $range]);
            $size += abs($to - $from) + 1;
            if ($size > self::MAX_SEEDS) {
                throw new RunError("--seeds {$spec} is more than " . self::MAX_SEEDS . ' games');
            }
        }

        return Seeds::parse($spec);
    }

    /**
     * @param array<string, string> $env
     * @return array<string, string>
     * @throws RunError
     */
    private function checkEnv(Project $project, array $env): array
    {
        $bot = $project->manifest['bot'] ?? [];
        $allowed = is_array($bot) && is_array($bot['env_allowed'] ?? null) ? array_values($bot['env_allowed']) : [];
        foreach (array_keys($env) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw new RunError(
                    "{$key} is not in {$project->name}'s bot.env_allowed (" . ($allowed === [] ? 'it allows none' : implode(', ', $allowed)) . ')',
                );
            }
        }

        return $env;
    }

    /** @throws RunError */
    private function checkSettings(RunOptions $options): void
    {
        if ($options->weight <= 0.0) {
            throw new RunError("--weight must be above 0, got {$options->weight}");
        }
        if ($options->offlineHours !== null && $options->offlineHours <= 0.0) {
            throw new RunError("--offline-hours must be above 0, got {$options->offlineHours}");
        }
        $this->checkClients($options->clients);
    }

    /**
     * @param ?list<string> $clients
     * @throws RunError
     */
    private function checkClients(?array $clients): void
    {
        if ($clients === []) {
            throw new RunError('--clients is empty; leave it out to let any client play');
        }
        foreach ($clients ?? [] as $name) {
            $client = $this->clients->byName($name);
            if ($client === null || $client->retiredAt !== null) {
                $enrolled = array_map(static fn(Client $c): string => $c->name, $this->clients->all());
                throw new RunError("No client named \"{$name}\" (enrolled: " . ($enrolled === [] ? 'none' : implode(', ', $enrolled)) . ')');
            }
        }
    }

    /** The regex goes between `~`, so a user's slashes need no escaping. */
    private static function onlyPattern(string $regex): string
    {
        $pattern = '~' . str_replace('~', '\~', $regex) . '~u';
        if (@preg_match($pattern, '') === false) {
            throw new RunError("--only is not a valid regular expression: /{$regex}/");
        }

        return $pattern;
    }

    /** `<project>/<YYYYMMDD-HHMMSS>` (D-BF-10); a second run in the same second takes the next second. */
    private function freeId(string $project, \DateTimeImmutable $at): string
    {
        do {
            $id = "{$project}/" . $at->setTimezone(new \DateTimeZone('UTC'))->format('Ymd-His');
            $at = $at->modify('+1 second');
        } while ($this->runs->get($id) !== null);

        return $id;
    }
}
