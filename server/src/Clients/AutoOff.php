<?php

declare(strict_types=1);

namespace Botfarm\Server\Clients;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\AgentState;
use Botfarm\Common\Protocol\ClientInfo;
use Botfarm\Common\Protocol\ClientSettings;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Protocol\PowerMode;
use Botfarm\Common\Time;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Store\ClientPower;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Store;

/**
 * Switches off the clients that have nothing to do, until their next start time (PLAN.md §9.3, H7). Only those
 * whose settings say so (`off_after_min`), and whatever is unclear keeps a client on.
 *
 * It goes by the same {@see ClientService::powerOff()} as the button, so its checks hold here too, and so do the
 * agent's: the clock is set and read back before anything is switched off.
 */
final class AutoOff
{
    /** After each start or waking up, and each start time that finds it on, so that a wrong setting can be changed from the dashboard. */
    public const int MIN_ON_S = 1800;
    /** With a start nearer than this it stays on: it would hardly be off. */
    public const int MIN_AHEAD_S = 1800;
    /** After a command that came to nothing, or was cancelled with End drain. */
    public const int RETRY_S = 1800;

    private readonly ClientPower $power;
    private readonly Commands $commands;
    private readonly Events $events;
    private readonly Jobs $jobs;
    private readonly ClientService $service;
    private readonly Scheduler $scheduler;

    public function __construct(Store $store, private readonly Clock $clock)
    {
        $this->power = new ClientPower($store);
        $this->commands = new Commands($store);
        $this->events = new Events($store);
        $this->jobs = new Jobs($store);
        $this->service = new ClientService($store, $clock);
        $this->scheduler = new Scheduler($store, $clock);
    }

    /** Called by the ticker for each client. @return bool whether it was told to go off */
    public function tick(Client $client, \DateTimeImmutable $serverStartedAt): bool
    {
        $settings = self::settings($client);
        if ($settings->offAfterMin === null) {
            return false;
        }
        $now = $this->clock->now();
        $isIdle = $this->busyWith($client, $settings, $serverStartedAt) === null;
        $since = $this->power->get($client->id)['idle_since'];
        if ($isIdle !== ($since !== null)) {
            $this->power->setIdleSince($client->id, $isIdle ? $now : null);
        }
        $plan = $this->plan($client, $serverStartedAt, $now);
        if ($plan === null || $plan['off_at'] === null || $plan['off_at'] > $now || $plan['next_start'] === null) {
            return false;
        }
        $until = Time::format($plan['next_start']);
        try {
            $this->service->powerOff($client->id, $until);
            // @codeCoverageIgnoreStart
        } catch (ClientError) {
            return false; // a check that plan() doesn't know: the next tick tries again
            // @codeCoverageIgnoreEnd
        }
        $this->events->add($client->id, null, EventLevel::Info, 'auto_off', "{$client->name} has had nothing to do for {$settings->offAfterMin} min: told to go off until {$until}", $now);

        return true;
    }

    /**
     * What will happen to it, for its page.
     *
     * @param ?\DateTimeImmutable $now the caller's, when it compares `off_at` with it: the real clock moves between two readings
     *
     * @return ?array{next_start: ?\DateTimeImmutable, off_at: ?\DateTimeImmutable, stays_on: ?string} null when it isn't
     *         set to switch itself off; `off_at`: if nothing comes until then; `stays_on`: why there is no `off_at`
     */
    public function plan(Client $client, \DateTimeImmutable $serverStartedAt, ?\DateTimeImmutable $now = null): ?array
    {
        $settings = self::settings($client);
        if ($settings->offAfterMin === null) {
            return null;
        }
        $now ??= $this->clock->now();
        $power = $this->power->get($client->id);
        $starts = $settings->starts === null ? null : Starts::parse($settings->starts, $settings->startsZone);
        $next = $starts?->next($now);
        $why = $this->cannot($client, $settings, $power['came_back']) ?? $this->busyWith($client, $settings, $serverStartedAt);
        $offAt = null;
        if ($why === null && $starts !== null) {
            // Not idle by the ticker's count yet: from now on
            $offAt = max(
                $now,
                ($starts->last($now) ?? $now->modify('-1 day'))->modify('+' . self::MIN_ON_S . ' seconds'),
                ($power['idle_since'] ?? $now)->modify("+{$settings->offAfterMin} minutes"),
                ($power['on_since'] ?? $now)->modify('+' . self::MIN_ON_S . ' seconds'),
                $this->lastTry($client->id)?->modify('+' . self::RETRY_S . ' seconds') ?? $now,
            );
            // As it will be when it goes off: `every 6 h` counts from then
            $next = $starts->next($offAt);
            if ($next->getTimestamp() - $offAt->getTimestamp() < self::MIN_AHEAD_S) {
                $why = 'its next start is less than ' . intdiv(self::MIN_AHEAD_S, 60) . ' minutes after it would go off';
                $offAt = null;
            }
        }

        return ['next_start' => $next, 'off_at' => $offAt, 'stays_on' => $why];
    }

    /**
     * What Pavel has to change first.
     *
     * @param list<string> $cameBack
     */
    private function cannot(Client $client, ClientSettings $settings, array $cameBack): ?string
    {
        $power = $client->info['power'] ?? null;

        return match (true) {
            $settings->powerOff === null => 'its settings don’t say how it goes off',
            $settings->starts === null => 'no start time is set',
            $power !== ClientInfo::POWER_READY => 'it can’t start itself again: ' . (is_string($power) ? $power : 'run the installer on it once more'),
            !in_array($settings->powerOff->value, $cameBack, true) => 'it hasn’t come back by its clock yet, '
                . ($settings->powerOff === PowerMode::Off ? 'from being switched off' : 'from sleep') . '. Try it once: switch it off from here for a few minutes',
            $settings->paused => 'it is paused',
            default => null,
        };
    }

    /** Why it isn't idle; null when it is. */
    private function busyWith(Client $client, ClientSettings $settings, \DateTimeImmutable $serverStartedAt): ?string
    {
        $state = ClientStatus::of($client, $this->clock->now(), $serverStartedAt)->state;
        if ($state !== ClientState::Online) {
            return "it is {$state->value}";
        }
        $heartbeat = $client->lastHeartbeat ?? [];
        $logins = $heartbeat['logins'] ?? null;

        return match (true) {
            !is_int($logins) => 'its agent doesn’t say whether someone is logged in there: update it',
            $logins > 0 => 'someone is logged in there',
            ($heartbeat['state'] ?? null) !== AgentState::Idle->value => 'it is busy',
            ($heartbeat['held'] ?? []) !== [] || ($heartbeat['spooled'] ?? 0) !== 0 || $this->holdsJobs($client->id) => 'it has games to finish or upload',
            $this->hasCommandWaiting($client->id) => 'it has a command to answer',
            !$settings->paused && $this->scheduler->hasGamesFor($client) => 'there are games for it',
            default => null,
        };
    }

    private function holdsJobs(int $clientId): bool
    {
        return ($this->jobs->leasedCountsByClient()[$clientId] ?? 0) > 0;
    }

    private function hasCommandWaiting(int $clientId): bool
    {
        return array_any($this->commands->recent($clientId, 20), static fn($c): bool => $c->ackedAt === null);
    }

    private function lastTry(int $clientId): ?\DateTimeImmutable
    {
        return $this->commands->lastOfKind($clientId, CommandKind::PowerOff->value)?->createdAt;
    }

    private static function settings(Client $client): ClientSettings
    {
        return ClientSettings::fromArray(ClientService::settingsOf($client), "clients.settings of {$client->name}");
    }
}
