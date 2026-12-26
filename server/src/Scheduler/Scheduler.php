<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\Bundle;
use Botfarm\Common\Protocol\BundleFile;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\LeasedJob;
use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Store\StoreException;
use Botfarm\Server\Ui\Sync;

/**
 * Hands out jobs (§4.5) and takes back the leases of clients that went quiet (§4.4).
 *
 * A lease is one transaction (`BEGIN IMMEDIATE`, so no other writer runs in between). Jobs go out
 * in whole batches: each batch is `batch_size` jobs of one run (so of one code), and goes to the
 * candidate run that is most behind on fair share at that moment. So one big lease (a prefetch) is
 * split fairly between runs and still batches cleanly on the agent (Pavel, 2026-12-05).
 *
 * Once a run has no pending games, a client with a free worker takes some from the one that would finish last.
 */
final class Scheduler
{
    /** §4.4: a lease lasts 5 min; each heartbeat's `held` pushes it on by as much. */
    public const int LEASE_S = Heartbeats::LEASE_EXTENSION_S;

    /** D-BF-11: no lease expires in the server's first 2 min, so returning agents can re-send `held`. */
    public const int START_GRACE_S = 120;

    /**
     * How much of its speed share of a run's unfinished games a client may hold (§4.5 step 5). The
     * rest stays pending, so that a client whose speed was guessed too low, or that comes later,
     * still finds games: without it two clients took a whole run and the third got none (2026-12-25).
     */
    public const float SHARE_HELD = 0.5;

    /** However small its share, a client may hold this much work (and a game per worker). */
    public const int MIN_HELD_S = 30;

    private readonly Runs $runs;
    private readonly Jobs $jobs;
    private readonly Projects $projects;
    private readonly Codes $codes;
    private readonly Clients $clients;
    private readonly Commands $commands;
    private readonly Meta $meta;
    private readonly RunLifecycle $lifecycle;
    private readonly Away $away;
    private readonly Results $results;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->runs = new Runs($store);
        $this->jobs = new Jobs($store);
        $this->projects = new Projects($store);
        $this->codes = new Codes($store);
        $this->clients = new Clients($store);
        $this->commands = new Commands($store);
        $this->meta = new Meta($store);
        $this->lifecycle = new RunLifecycle($store);
        $this->away = new Away($store, $clock);
        $this->results = new Results($store);
    }

    public function lease(Client $client, LeaseRequest $request): LeaseResponse
    {
        return $this->store->transaction(function () use ($client, $request): LeaseResponse {
            $now = $this->clock->now();
            $settings = self::settings($client);
            $want = $request->want;
            if ($settings->paused || self::workers($client, $settings) === 0) {
                return new LeaseResponse([], []);
            }
            $isAway = $this->away->isOn();
            $candidates = $this->candidates($client, $settings, $isAway);
            $all = $candidates;
            $speeds = new Speeds($this->results);
            $budgets = $this->jobs->leaseBudgetCounts(array_keys($candidates), $client->id);
            $offlineBudget = $this->offlineDemand($candidates, $client, $budgets, $speeds);
            $ordinaryWant = $request->want;
            $shares = [];
            /** @var array<string, int> $caps how many games of an ordinary run the client may hold */
            $caps = [];
            $members = $candidates === [] ? [] : $this->clients->all();
            $present = $this->present($members, $now);
            foreach ($candidates as $id => $candidate) {
                if ($candidate->offlineHours !== null) {
                    // Going offline now, a share kept for a computer that is off would never be played
                    $shares[$id] = self::share($client, $this->eligible($candidate->run, $candidate->project, $candidate->rules, $isAway ? $present : $members), $candidate->run->projectId, $speeds);
                    continue;
                }
                $fleet = $this->eligible($candidate->run, $candidate->project, $candidate->rules, $present);
                if (array_any($fleet, static fn(Client $member): bool => $member->id !== $client->id)) {
                    $caps[$id] = $this->heldCap($client, $settings, $fleet, $budgets[$id] ?? ['pending' => 0, 'leased' => 0], $candidate->run->projectId, $speeds);
                }
            }

            /** @var array<string, list<int>> $leased job ids by run, in the order they were handed out */
            $leased = [];
            /** @var array<string, Candidate> $used */
            $used = [];
            while (($ordinaryWant > 0 || array_sum($offlineBudget) > 0) && $candidates !== []) {
                $key = self::pick($candidates);
                $candidate = $candidates[$key];
                $offlineExtra = max(0, ($offlineBudget[$key] ?? 0));
                $normalPart = min($ordinaryWant, $candidate->batchSize);
                $extraPart = min($offlineExtra, max(0, $candidate->batchSize - $normalPart));
                $size = $normalPart + $extraPart;
                if ($size === 0) {
                    unset($candidates[$key]);
                    continue;
                }
                if ($candidate->offlineHours !== null) {
                    $count = $budgets[$key] ?? ['pending' => 0, 'leased' => 0, 'client_leased' => 0];
                    $share = $shares[$key] ?? 0.0;
                    $alreadyLeasedHere = $count['client_leased'] + count($leased[$key] ?? []);
                    $allowance = max(0, (int) ceil(($count['pending'] + $count['leased']) * $share) - $alreadyLeasedHere);
                    $size = min($size, $allowance);
                    if ($size === 0) {
                        unset($candidates[$key]);
                        continue;
                    }
                } elseif (isset($caps[$key])) {
                    $size = min($size, $caps[$key] - ($budgets[$key]['client_leased'] ?? 0) - count($leased[$key] ?? []));
                    if ($size <= 0) {
                        unset($candidates[$key]);
                        continue;
                    }
                }
                $ids = $this->jobs->pendingIds($candidate->run->id, $size);
                $changed = $this->jobs->lease($ids, $client->id, $now->modify('+' . self::LEASE_S . ' seconds'), $now);
                if ($changed !== count($ids)) {
                    // Can't happen inside BEGIN IMMEDIATE; if it ever does, roll the whole lease back
                    throw new StoreException("Lease of run {$candidate->run->id}: chose " . count($ids) . " pending jobs, {$changed} changed");
                }
                if ($ids !== []) {
                    $leased[$candidate->run->id] = [...$leased[$candidate->run->id] ?? [], ...$ids];
                    $used[$candidate->run->id] = $candidate;
                    $candidate->leased += count($ids);
                    $fromNormal = min($ordinaryWant, count($ids));
                    $ordinaryWant -= $fromNormal;
                    if ($candidate->offlineHours !== null) {
                        $offlineBudget[$key] = max(0, ($offlineBudget[$key] ?? 0) - count($ids));
                    }
                }
                if (count($ids) < $size) {
                    unset($candidates[$key]); // its pending jobs ran out
                }
            }

            if ($isAway && $leased === []) {
                $this->away->took($client);
            }
            if (!$isAway && $leased === [] && $want > 0 && ($this->jobs->leasedCountsByClient()[$client->id] ?? 0) < self::workers($client, $settings)) {
                uasort($all, static fn(Candidate $a, Candidate $b): int => self::before($a, $b) ? -1 : 1);
                foreach ($all as $id => $candidate) {
                    if ($candidate->offlineHours !== null || ($budgets[$id]['pending'] ?? 0) > 0) {
                        continue;
                    }
                    $ids = $this->rebalance($client, $candidate, $present, $speeds, $now);
                    if ($ids !== []) {
                        $leased[$candidate->run->id] = $ids;
                        $used[$candidate->run->id] = $candidate;
                        break;
                    }
                }
            }

            return $this->reply($leased, $used, $now);
        });
    }

    /**
     * §4.5 step 8: moves games of a run with none pending from the client that would finish last to this one, so that
     * both finish at about the same time. The games being played stay. Their worker is killed with the rest of its
     * batch and starts them again, so games move only when the holder then finishes at least a game's length sooner.
     *
     * @param list<Client> $present
     * @return list<int> the jobs leased to this client
     */
    private function rebalance(Client $client, Candidate $candidate, array $present, Speeds $speeds, \DateTimeImmutable $now): array
    {
        $heldBy = $this->jobs->leasedByClient($candidate->run->id);
        $fleet = $this->eligible($candidate->run, $candidate->project, $candidate->rules, $present);
        $rates = $speeds->among($fleet, $candidate->run->projectId);
        if (!isset($rates[$client->id])) {
            return [];
        }
        $mine = count($heldBy[$client->id] ?? []);
        $minutesLeft = static fn(Client $member): float => count($heldBy[$member->id] ?? []) / $rates[$member->id];
        $holders = array_values(array_filter($fleet, static fn(Client $member): bool => $member->id !== $client->id && isset($heldBy[$member->id])));
        usort($holders, static fn(Client $a, Client $b): int => $minutesLeft($b) <=> $minutesLeft($a));
        foreach ($holders as $holder) {
            $held = $heldBy[$holder->id];
            $count = (int) floor((count($held) * $rates[$client->id] - $mine * $rates[$holder->id]) / ($rates[$holder->id] + $rates[$client->id]));
            $running = $holder->lastHeartbeat['running'] ?? null;
            $playing = is_array($running) ? array_column($running, 'job') : [];
            $movable = array_values(array_diff($held, $playing));
            $count = min($count, count($movable));
            // A game's length on the holder is its workers over its speed, so this many of its games take as long
            if ($count < Speeds::workers($holder)) {
                continue;
            }
            $ids = array_slice($movable, -$count);
            $this->jobs->setState($ids, JobState::Pending);
            $this->commands->add($holder->id, CommandKind::CancelJobs->value, ['jobs' => $ids], $now);
            $this->jobs->lease($ids, $client->id, $now->modify('+' . self::LEASE_S . ' seconds'), $now);

            return $ids;
        }

        return [];
    }

    /** @param array<string, Candidate> $candidates
     *  @param array<string, array{pending: int, leased: int, client_leased: int}> $budgets
     *  @return array<string, int> additional requested jobs by run
     */
    private function offlineDemand(array $candidates, Client $client, array $budgets, Speeds $speeds): array
    {
        $demand = [];
        foreach ($candidates as $candidate) {
            if ($candidate->offlineHours === null) {
                continue;
            }
            $rate = $speeds->of($client, $candidate->run->projectId);
            $counts = $budgets[$candidate->run->id] ?? ['pending' => 0, 'leased' => 0, 'client_leased' => 0];
            $target = (int) ceil($rate * 60 * $candidate->offlineHours);
            $demand[$candidate->run->id] = min($counts['pending'], max(0, $target - $counts['client_leased']));
        }

        return $demand;
    }

    /**
     * §4.5 step 5: how many games of a run the client may hold while others could play it too.
     *
     * @param list<Client> $fleet the clients that could play it now, this one among them
     * @param array{pending: int, leased: int, ...} $count
     */
    private function heldCap(Client $client, ClientSettings $settings, array $fleet, array $count, int $projectId, Speeds $speeds): int
    {
        $share = self::share($client, $fleet, $projectId, $speeds);

        return max(
            self::workers($client, $settings),
            (int) ceil($speeds->of($client, $projectId) * self::MIN_HELD_S / 60),
            (int) ceil(($count['pending'] + $count['leased']) * $share * self::SHARE_HELD),
        );
    }

    /**
     * Those that may still ask for games ({@see ClientStatus::mayLease()}). A share kept for a computer
     * that is switched off would only make the others hold less.
     *
     * @param list<Client> $members
     * @return list<Client>
     */
    private function present(array $members, \DateTimeImmutable $now): array
    {
        $startedAt = Sync::serverStart($this->meta, $now);

        return array_values(array_filter($members, static fn(Client $member): bool => ClientStatus::of($member, $now, $startedAt)->mayLease()));
    }

    /**
     * The members that may play the run, by step 1's rules.
     *
     * @param list<Client> $members
     * @return list<Client>
     */
    private function eligible(Run $run, string $project, ProjectRules $rules, array $members): array
    {
        return array_values(array_filter($members, static fn(Client $member): bool =>
            $run->isFor($member->name) && self::whyNot($member, $project, $rules) === null));
    }

    /** H7: whether a lease would find games for it, whatever it holds already. */
    public function hasGamesFor(Client $client): bool
    {
        $settings = self::settings($client);
        if (self::workers($client, $settings) === 0) {
            return false;
        }
        $runs = array_keys($this->candidates($client, $settings, $this->away->isOn()));

        return array_any($this->jobs->leaseBudgetCounts($runs, $client->id), static fn(array $count): bool => $count['pending'] > 0);
    }

    /** Why the client could play no run of the project, by its settings and what it has installed; null when it could. */
    public static function whyNot(Client $client, string $project, ProjectRules $rules): ?string
    {
        $settings = self::settings($client);

        return match (true) {
            !in_array('*', $settings->projects, true) && !in_array($project, $settings->projects, true) => "its settings don't allow {$project}",
            $settings->paused => 'it is paused',
            self::workers($client, $settings) === 0 => 'its max workers is 0',
            default => $rules->requires->unmetBy($client->info),
        };
    }

    /**
     * After a change of who may play a run (§4.5 step 7): games held by a client that may not play it any more, or
     * above what a client may hold now, go back to the queue. A client that had the run for itself holds an hour of
     * it, so without this one that joins would find nothing to play.
     *
     * The batches being played are left to finish: `cancel_jobs` kills a worker with every game of its batch.
     *
     * @return list<int> the jobs taken back
     */
    public function takeBack(string $runId): array
    {
        return $this->store->transaction(function () use ($runId): array {
            $run = $this->runs->get($runId) ?? throw new StoreException("No run {$runId}");
            $project = $this->projects->get($run->projectId) ?? throw new StoreException("Run {$runId} has no project");
            $rules = ProjectRules::of($project);
            $now = $this->clock->now();
            if ($this->away->isOn()) {
                $this->away->askAgain();
            }
            $heldBy = $this->jobs->leasedByClient($runId);
            $count = $this->jobs->leaseBudgetCounts([$runId], 0)[$runId] ?? ['pending' => 0, 'leased' => 0];
            $members = $this->clients->all();
            $taken = [];
            foreach ($members as $client) {
                $held = $heldBy[$client->id] ?? [];
                if ($held === []) {
                    continue;
                }
                $cap = $run->isFor($client->name) ? $this->capNow($client, $run, $project->name, $rules, $members, $count, $now) : 0;
                if ($cap === null || count($held) <= $cap) {
                    continue;
                }
                $ids = array_slice(array_values(array_diff($held, $this->playing($client, $held, $rules, $now))), $cap - count($held));
                if ($ids === []) {
                    continue;
                }
                // `attempt` stays, as when a lease expires: a result of the old lease is told from one of the next
                $this->jobs->setState($ids, JobState::Pending);
                $this->commands->add($client->id, CommandKind::CancelJobs->value, ['jobs' => $ids], $now);
                $taken = [...$taken, ...$ids];
            }

            return $taken;
        });
    }

    /**
     * How many games of the run a client that may play it may hold, by the rule its next lease goes by; null = no limit.
     *
     * @param list<Client> $members
     * @param array{pending: int, leased: int, ...} $count
     */
    private function capNow(Client $client, Run $run, string $project, ProjectRules $rules, array $members, array $count, \DateTimeImmutable $now): ?int
    {
        $here = $this->eligible($run, $project, $rules, $this->present($members, $now));
        // One that is gone, or only finishing what it has, keeps it: its leases expire if it doesn't come back
        if (!array_any($here, static fn(Client $member): bool => $member->id === $client->id)) {
            return null;
        }
        $settings = self::settings($client);
        $isAway = $this->away->isOn();
        $speeds = new Speeds($this->results);
        if ($isAway || $run->offlineHours !== null) {
            $share = self::share($client, $isAway ? $here : $this->eligible($run, $project, $rules, $members), $run->projectId, $speeds);

            return max(self::workers($client, $settings), (int) ceil(($count['pending'] + $count['leased']) * $share));
        }

        return count($here) === 1 ? null : $this->heldCap($client, $settings, $here, $count, $run->projectId, $speeds);
    }

    /**
     * The games in the client's running batches. A heartbeat names only the game each worker is at; the rest of its
     * batch are the next ones held. One that started since the heartbeat is missed: it is cancelled, and played elsewhere.
     *
     * @param list<int> $held the client's games of one run, by id
     * @return list<int>
     */
    private function playing(Client $client, array $held, ProjectRules $rules, \DateTimeImmutable $now): array
    {
        $state = ClientStatus::of($client, $now, Sync::serverStart($this->meta, $now))->state;
        $running = $client->lastHeartbeat['running'] ?? null;
        if (!is_array($running) || !in_array($state, [ClientState::Online, ClientState::Lagging], true)) {
            return [];
        }
        $batchSize = self::settings($client)->batchSizeOverride ?? $rules->batchSize;
        $playing = [];
        foreach ($running as $game) {
            $at = is_array($game) ? array_search($game['job'] ?? null, $held, true) : false;
            if ($at !== false) {
                $playing = [...$playing, ...array_slice($held, $at, $batchSize)];
            }
        }

        return array_values(array_unique($playing));
    }

    /**
     * The client's part of the fleet's speed at the project's games ({@see Speeds::among()}).
     *
     * @param list<Client> $fleet
     */
    private static function share(Client $client, array $fleet, int $projectId, Speeds $speeds): float
    {
        $rates = $speeds->among($fleet, $projectId);

        return isset($rates[$client->id]) ? $rates[$client->id] / array_sum($rates) : 0.0;
    }

    /**
     * Returns leases that ran out to the queue, `attempt` unchanged (§4.4): their client went
     * quiet. Nothing expires in the server's first {@see START_GRACE_S}, nor while it is {@see Away}. A job of a run being
     * stopped is cancelled instead. Called by the ticker (B5).
     *
     * @return list<int> the jobs whose lease expired
     */
    public function expireLeases(\DateTimeImmutable $serverStartedAt): array
    {
        return $this->store->transaction(function () use ($serverStartedAt): array {
            $now = $this->clock->now();
            if ($this->away->isOn() || $now->getTimestamp() < $serverStartedAt->getTimestamp() + self::START_GRACE_S) {
                return [];
            }
            $ids = $this->jobs->expiredLeaseIds($now);
            $runs = [];
            foreach ($this->jobs->byIds($ids) as $job) {
                $runs[$job->runId] ??= $this->runs->get($job->runId)?->status;
                $this->lifecycle->requeue($job, $runs[$job->runId], countAttempt: true, at: $now);
            }
            foreach (array_keys($runs) as $runId) {
                $this->lifecycle->refresh($runId, $now);
            }

            return $ids;
        });
    }

    /**
     * §4.5 step 1: `queued` and `running` runs (a queued run has had no job leased yet, and this is
     * how it starts), of a project the client may play, naming the client or any, whose
     * requirements it meets, and whose code is bundled.
     *
     * @return array<string, Candidate> by run id
     */
    private function candidates(Client $client, ClientSettings $settings, bool $isAway): array
    {
        $candidates = [];
        foreach ($this->runs->all([RunStatus::Queued, RunStatus::Running]) as $run) {
            $project = $this->projects->get($run->projectId);
            $code = $this->codes->get($run->codeId);
            if ($project === null || $code === null) {
                // Foreign keys prevent it
                // @codeCoverageIgnoreStart
                throw new StoreException("Run {$run->id} points at a missing project or code");
                // @codeCoverageIgnoreEnd
            }
            if (!in_array('*', $settings->projects, true) && !in_array($project->name, $settings->projects, true)) {
                continue;
            }
            if (!$run->isFor($client->name)) {
                continue;
            }
            $rules = ProjectRules::of($project);
            if ($rules->requires->unmetBy($client->info) !== null) {
                continue;
            }
            $vendor = $code->vendorKey === null ? null : $this->codes->vendor($code->vendorKey);
            if ($code->srcSha256 === null || $code->srcBytes === null || $vendor === null) {
                continue; // not bundled yet (C2): the agent couldn't play it
            }
            $bundle = new Bundle(
                new BundleFile(self::srcUrl($project->name, $code->code), $code->srcSha256, $code->srcBytes),
                new BundleFile(self::vendorUrl($vendor->key), $vendor->sha256, $vendor->bytes),
            );
            $candidates[$run->id] = new Candidate($run, $project->name, $code->code, $rules, $settings->batchSizeOverride ?? $rules->batchSize, $bundle,
                $isAway ? max(Away::HOURS, $run->offlineHours ?? 0.0) : $run->offlineHours);
        }
        foreach ($this->jobs->leasedCounts(array_keys($candidates)) as $runId => $count) {
            $candidates[$runId]->leased = $count;
        }

        return $candidates;
    }

    /**
     * §4.5 step 2: higher priority first; then the fewest jobs leased right now per unit of weight
     * (fair share); then the older run.
     *
     * @param non-empty-array<string, Candidate> $candidates
     */
    private static function pick(array $candidates): string
    {
        $best = null;
        foreach ($candidates as $key => $c) {
            if ($best === null || self::before($c, $candidates[$best])) {
                $best = $key;
            }
        }

        return $best;
    }

    private static function before(Candidate $a, Candidate $b): bool
    {
        if ($a->run->priority !== $b->run->priority) {
            return $a->run->priority > $b->run->priority;
        }
        if ($a->share() !== $b->share()) {
            return $a->share() < $b->share();
        }

        return [$a->run->createdAt, $a->run->id] < [$b->run->createdAt, $b->run->id];
    }

    /**
     * Starts the runs leased from for the first time, and builds the reply.
     *
     * @param array<string, list<int>> $leased
     * @param array<string, Candidate> $used
     */
    private function reply(array $leased, array $used, \DateTimeImmutable $now): LeaseResponse
    {
        $jobs = [];
        $bundles = [];
        foreach ($leased as $runId => $ids) {
            $candidate = $used[$runId];
            if ($candidate->run->status === RunStatus::Queued) {
                $this->runs->setStatus($runId, RunStatus::Running);
            }
            $this->runs->markStarted($runId, $now);
            $bundles["{$candidate->project}/{$candidate->code}"] = $candidate->bundle;
            foreach ($this->jobs->byIds($ids) as $job) {
                if ($job->state !== JobState::Leased) {
                    throw new StoreException("Job {$job->id} is {$job->state->value} right after its lease"); // @codeCoverageIgnore
                }
                $jobs[] = new LeasedJob(
                    $job->id, $runId, $candidate->project, $candidate->code, $job->name, $job->data, $job->seed,
                    $job->envIn($candidate->run), $candidate->batchSize, $candidate->rules->jobTimeoutS, $job->attempt,
                    $candidate->run->priority, $candidate->run->weight,
                );
            }
        }

        return new LeaseResponse($jobs, $bundles);
    }

    /** Relative to the server; the agent prefixes its server URL. Served by C2. */
    public static function srcUrl(string $project, string $code): string
    {
        return "/api/agent/bundle/{$project}/{$code}/src.tar.gz";
    }

    public static function vendorUrl(string $key): string
    {
        return "/api/agent/bundle/vendor/{$key}.tar.gz";
    }

    public static function settings(Client $client): ClientSettings
    {
        try {
            return ClientSettings::fromArray($client->settings, "clients.settings of {$client->name}");
        } catch (ProtocolException $e) {
            throw new StoreException($e->getMessage(), 0, $e); // the server's own data: a 500
        }
    }

    /** `max_workers`, or the agent's automatic target (2 × threads, §7.4) when it is null. */
    public static function workers(Client $client, ClientSettings $settings): int
    {
        if ($settings->maxWorkers !== null) {
            return $settings->maxWorkers;
        }
        $threads = $client->info['threads'] ?? null;

        return 2 * (is_int($threads) && $threads > 0 ? $threads : 1);
    }
}
