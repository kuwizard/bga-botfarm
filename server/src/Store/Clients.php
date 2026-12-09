<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Time;
use Botfarm\Server\Store\Record\Client;

/** `clients`. Enrollment and status rules are in `Botfarm\Server\Clients`. */
final class Clients
{
    public function __construct(private readonly Store $store)
    {
    }

    /**
     * @param array<string, mixed> $info
     * @param array<string, mixed> $settings
     */
    public function add(string $name, ?string $location, string $tokenHash, array $info, array $settings, \DateTimeImmutable $at): int
    {
        return $this->store->insert(
            'INSERT INTO clients (name, location, token_hash, info, settings, enrolled_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$name, $location, $tokenHash, Store::jsonObject($info, 'client info'), Store::jsonObject($settings, 'client settings'), Time::format($at)],
        );
    }

    public function get(int $id): ?Client
    {
        $row = $this->store->one('SELECT * FROM clients WHERE id = ?', [$id]);

        return $row === null ? null : Client::fromRow($row);
    }

    public function byName(string $name): ?Client
    {
        $row = $this->store->one('SELECT * FROM clients WHERE name = ?', [$name]);

        return $row === null ? null : Client::fromRow($row);
    }

    /** Retired clients included: the caller decides what retired means for it. */
    public function byTokenHash(string $tokenHash): ?Client
    {
        $row = $this->store->one('SELECT * FROM clients WHERE token_hash = ?', [$tokenHash]);

        return $row === null ? null : Client::fromRow($row);
    }

    /** @return list<Client> by name */
    public function all(bool $withRetired = false): array
    {
        $where = $withRetired ? '' : 'WHERE retired_at IS NULL';

        return array_map(Client::fromRow(...), $this->store->all("SELECT * FROM clients {$where} ORDER BY name"));
    }

    /** Latest throughput estimate supplied on heartbeat, if any. */
    public function ratePerMinute(Client $client): ?float
    {
        $rate = $client->lastHeartbeat['rate_per_min'] ?? null;

        return is_int($rate) || is_float($rate) ? max(0.0, (float) $rate) : null;
    }

    /** @param array<string, mixed> $info */
    public function setInfo(int $id, array $info, string $agentVersion): void
    {
        $this->store->execute(
            'UPDATE clients SET info = ?, agent_version = ? WHERE id = ?',
            [Store::jsonObject($info, 'client info'), $agentVersion, $id],
        );
    }

    /** @param array<string, mixed> $settings */
    public function setSettings(int $id, array $settings): void
    {
        $this->store->execute('UPDATE clients SET settings = ? WHERE id = ?', [Store::jsonObject($settings, 'client settings'), $id]);
    }

    /** @param array<string, mixed> $heartbeat the body as received; only the latest is kept */
    public function recordHeartbeat(int $id, \DateTimeImmutable $at, array $heartbeat, string $agentVersion): void
    {
        $this->store->execute(
            'UPDATE clients SET last_seen = ?, last_heartbeat = ?, agent_version = ? WHERE id = ?',
            [Time::format($at), Store::jsonObject($heartbeat, 'heartbeat'), $agentVersion, $id],
        );
    }

    /**
     * Enrolling again under a name that exists: a new token, the new machine's info, and no longer
     * retired. Settings, history and `last_seen` stay.
     *
     * @param array<string, mixed> $info
     */
    public function reenroll(int $id, ?string $location, string $tokenHash, array $info, string $agentVersion): void
    {
        $this->store->execute(
            'UPDATE clients SET location = ?, token_hash = ?, info = ?, agent_version = ?, retired_at = NULL WHERE id = ?',
            [$location, $tokenHash, Store::jsonObject($info, 'client info'), $agentVersion, $id],
        );
    }

    /** Re-enrolling under the same name gives a new token. */
    public function setToken(int $id, string $tokenHash): void
    {
        $this->store->execute('UPDATE clients SET token_hash = ? WHERE id = ?', [$tokenHash, $id]);
    }

    public function retire(int $id, ?\DateTimeImmutable $at): void
    {
        $this->store->execute('UPDATE clients SET retired_at = ? WHERE id = ?', [$at === null ? null : Time::format($at), $id]);
    }
}
