<?php

declare(strict_types=1);

namespace Botfarm\Server\Clients;

use Botfarm\Common\Protocol\AgentState;
use Botfarm\Common\Protocol\GoodbyeReason;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Client;

/**
 * A client's status (§4.3), computed from the server's own receive times only: the agent's clock
 * may drift (WSL after Windows sleep, §13.9), so it is never compared with the server's.
 *
 * - `online` under 15 s since the last heartbeat; `lagging` 15–60 s; `lost` over 60 s, but only
 *   once the server has been up for over 2 min (D-BF-11: a server that slept gives returning
 *   clients time to call in before anyone is declared lost); `offline` once lost for over 30 min.
 * - Lost begins at the later of `last_seen + 60 s` and `server start + 2 min`. So after a night
 *   with the Mac asleep, a client that never comes back shows `lost` for 30 min before `offline`,
 *   instead of going straight to `offline` (Pavel, 2026-12-05).
 * - A goodbye with `reason: shutdown` is `offline` at once, until the next heartbeat.
 * - A goodbye with `reason: power_off` is `off` until 10 min after the time it gave. A client that isn't
 *   back by then is lost, from that moment, so it gets the same event and alert as any lost one (H6).
 * - A goodbye with `reason: restart` shows `online` with {@see $restarting} until
 *   `restarting_until` (2 min), and after that the rules above, with lost beginning then.
 * - A client enrolled but never heard from counts from its enroll time.
 */
final readonly class ClientStatus
{
    public const int ONLINE_UNDER_S = 15;
    public const int LOST_AFTER_S = 60;
    /** D-BF-11: no one is declared lost in the server's first 2 min. */
    public const int SERVER_GRACE_S = 120;
    public const int OFFLINE_AFTER_LOST_S = 1800;
    /** H6: how late a client may come back from `power_off`: its start, Wi-Fi and MySQL take a minute or two. */
    public const int BACK_GRACE_S = 600;

    public function __construct(
        public ClientState $state,
        /** Said goodbye to restart and is expected back (shown alongside, as `paused` is) */
        public bool $restarting,
        /** settings.paused */
        public bool $paused,
        /** Its last heartbeat's state was `draining` */
        public bool $draining,
        /** Its last heartbeat's state was `updating` */
        public bool $updating,
        /** The agent stopped work after repeated memory kills. */
        public bool $memoryPaused,
        /** When it became lost; null unless lost or offline by time */
        public ?\DateTimeImmutable $lostSince,
        /** When its clock starts it, from a `power_off` goodbye; also set once it is lost because it didn't */
        public ?\DateTimeImmutable $offUntil,
    ) {
    }

    public static function of(Client $client, \DateTimeImmutable $now, \DateTimeImmutable $serverStartedAt): self
    {
        $heartbeat = $client->lastHeartbeat ?? [];
        $agentState = AgentState::tryFrom(is_string($heartbeat['state'] ?? null) ? $heartbeat['state'] : '');
        $goodbye = $heartbeat['goodbye'] ?? null;
        $reason = is_array($goodbye) && is_string($goodbye['reason'] ?? null) ? GoodbyeReason::tryFrom($goodbye['reason']) : null;
        $offUntil = $reason === GoodbyeReason::PowerOff ? self::time($goodbye['until'] ?? null) : null;
        $status = static fn(ClientState $state, bool $restarting = false, ?int $lostSince = null): self => new self(
            $state,
            $restarting,
            ($client->settings['paused'] ?? false) === true,
            $agentState === AgentState::Draining,
            $agentState === AgentState::Updating,
            $agentState === AgentState::MemoryPaused,
            $lostSince === null ? null : (new \DateTimeImmutable("@{$lostSince}"))->setTimezone(new \DateTimeZone('UTC')),
            $offUntil,
        );

        if ($reason === GoodbyeReason::Shutdown) {
            return $status(ClientState::Offline);
        }
        $dueBack = $offUntil?->modify('+' . self::BACK_GRACE_S . ' seconds');
        if ($dueBack !== null && $now <= $dueBack) {
            return $status(ClientState::Off);
        }
        $restartingUntil = $reason === GoodbyeReason::Restart ? self::time($heartbeat['restarting_until'] ?? null) : null;
        if ($restartingUntil !== null && $now <= $restartingUntil) {
            return $status(ClientState::Online, restarting: true);
        }

        $lastContact = $client->lastSeen ?? $client->enrolledAt;
        $age = $now->getTimestamp() - $lastContact->getTimestamp();
        if ($age < self::ONLINE_UNDER_S) {
            return $status(ClientState::Online);
        }
        $graceEnds = $serverStartedAt->getTimestamp() + self::SERVER_GRACE_S;
        if ($age <= self::LOST_AFTER_S || $now->getTimestamp() <= $graceEnds) {
            return $status(ClientState::Lagging);
        }
        $lostSince = max($lastContact->getTimestamp() + self::LOST_AFTER_S, $graceEnds, $restartingUntil?->getTimestamp() ?? 0, $dueBack?->getTimestamp() ?? 0);

        return $status($now->getTimestamp() - $lostSince > self::OFFLINE_AFTER_LOST_S ? ClientState::Offline : ClientState::Lost, lostSince: $lostSince);
    }

    /** It may ask for games: it is here, and neither paused nor finishing what it holds. */
    public function mayLease(): bool
    {
        return in_array($this->state, [ClientState::Online, ClientState::Lagging], true)
            && !$this->paused && !$this->draining && !$this->memoryPaused;
    }

    private static function time(mixed $value): ?\DateTimeImmutable
    {
        return is_string($value) && Time::isValid($value) ? Time::parse($value) : null;
    }
}
