<?php

declare(strict_types=1);

namespace Botfarm\Server\Scheduler;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\Bundle;
use Botfarm\Common\Protocol\BundleFile;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\LeasedJob;
use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Client;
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
    private readonly Meta $meta;
    private readonly RunLifecycle $lifecycle;
    private readonly Away $away;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->runs = new Runs($store);
        $this->jobs = new Jobs($store);
        $this->projects = new Projects($store);
        $this->codes = new Codes($store);
        $this->clients = new Clients($store);
        $this->meta = new Meta($store);
        $this->lifecycle = new RunLifecycle($store);
        $this->away = new Away($store, $clock);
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
            $budgets = $this->jobs->leaseBudgetCounts(array_keys($candidates), $client->id);
            $offlineBudget = $this->offlineDemand($candidates, $client, $budgets);
            $ordinaryWant = $request->want;
            $shares = [];
            /** @var array<string, int> $caps how many games of an ordinary run the client may hold */
            $caps = [];
            $members = $candidates === [] ? [] : $this->clients->all();
            $present = $this->present($members, $now);
            foreach ($candidates as $id => $candidate) {
                if ($candidate->offlineHours !== null) {
                    // Going offline now, a share kept for a computer that is off would never be played
                    $shares[$id] = $this->share($client, $this->eligible($candidate, $isAway ? $present : $members));
                    continue;
                }
                $fleet = $this->eligible($candidate, $present);
                if (array_any($fleet, static fn(Client $member): bool => $member->id !== $client->id)) {
                    $caps[$id] = $this->heldCap($client, $settings, $fleet, $budgets[$id] ?? ['pending' => 0, 'leased' => 0]);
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

            return $this->reply($leased, $used, $now);
        });
    }

    /** @param array<string, Candidate> $candidates
     *  @param array<string, array{pending: int, leased: int, client_leased: int}> $budgets
     *  @return array<string, int> additional requested jobs by run
     */
    private function offlineDemand(array $candidates, Client $client, array $budgets): array
    {
        $demand = [];
        foreach ($candidates as $candidate) {
            if ($candidate->offlineHours === null) {
                continue;
            }
            $rate = $this->clientRate($client);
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
    private function heldCap(Client $client, ClientSettings $settings, array $fleet, array $count): int
    {
        $share = $this->share($client, $fleet);

        return max(
            self::workers($client, $settings),
            (int) ceil($this->clientRate($client) * self::MIN_HELD_S / 60),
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
     * The members that may play the candidate's run, by step 1's rules.
     *
     * @param list<Client> $members
     * @return list<Client>
     */
    private function eligible(Candidate $candidate, array $members): array
    {
        return array_values(array_filter($members, static function (Client $member) use ($candidate): bool {
            $settings = self::settings($member);

            return !$settings->paused && self::workers($member, $settings) > 0
                && (in_array('*', $settings->projects, true) || in_array($candidate->project, $settings->projects, true))
                && ($candidate->run->clients === null || in_array($member->name, $candidate->run->clients, true))
                && $candidate->rules->requires->unmetBy($member->info) === null;
        }));
    }

    /**
     * The client's part of the fleet's measured throughput (fallback: workers × 2 games/min).
     *
     * @param list<Client> $fleet
     */
    private function share(Client $client, array $fleet): float
    {
        $clientRate = 0.0;
        $fleetRate = 0.0;
        foreach ($fleet as $member) {
            $rate = $this->clientRate($member);
            $fleetRate += $rate;
            if ($member->id === $client->id) {
                $clientRate = $rate;
            }
        }

        return $clientRate <= 0.0 ? 0.0 : $clientRate / $fleetRate; // the fleet's includes it
    }

    private function clientRate(Client $client): float
    {
        $settings = self::settings($client);
        return $this->clients->ratePerMinute($client) ?? (self::workers($client, $settings) * 2.0);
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
            if ($run->clients !== null && !in_array($client->name, $run->clients, true)) {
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

    private static function settings(Client $client): ClientSettings
    {
        try {
            return ClientSettings::fromArray($client->settings, "clients.settings of {$client->name}");
        } catch (ProtocolException $e) {
            throw new StoreException($e->getMessage(), 0, $e); // the server's own data: a 500
        }
    }

    /** `max_workers`, or the agent's automatic target (2 × threads, §7.4) when it is null. */
    private static function workers(Client $client, ClientSettings $settings): int
    {
        if ($settings->maxWorkers !== null) {
            return $settings->maxWorkers;
        }
        $threads = $client->info['threads'] ?? null;

        return 2 * (is_int($threads) && $threads > 0 ? $threads : 1);
    }
}
