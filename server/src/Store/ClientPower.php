<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

use Botfarm\Common\Protocol\PowerMode;
use Botfarm\Common\Time;

/** `client_power` (H7): a client without a row has just been seen for the first time. */
final class ClientPower
{
    public function __construct(private readonly Store $store)
    {
    }

    /** @return array{on_since: ?\DateTimeImmutable, idle_since: ?\DateTimeImmutable, came_back: list<string>} */
    public function get(int $clientId): array
    {
        $row = $this->store->one('SELECT * FROM client_power WHERE client_id = ?', [$clientId]);
        if ($row === null) {
            return ['on_since' => null, 'idle_since' => null, 'came_back' => []];
        }
        $row = new Row($row, 'client_power');

        return [
            'on_since' => $row->timeOrNull('on_since'),
            'idle_since' => $row->timeOrNull('idle_since'),
            'came_back' => array_values(array_filter(explode(',', $row->string('came_back')), static fn(string $m): bool => $m !== '')),
        ];
    }

    /** It has just started or woken up: what it did before counts no more. */
    public function started(int $clientId, \DateTimeImmutable $at): void
    {
        $this->store->execute(
            'INSERT INTO client_power (client_id, on_since) VALUES (?, ?) ON CONFLICT(client_id) DO UPDATE SET on_since = excluded.on_since, idle_since = NULL',
            [$clientId, Time::format($at)],
        );
    }

    public function setIdleSince(int $clientId, ?\DateTimeImmutable $since): void
    {
        $this->store->execute('UPDATE client_power SET idle_since = ? WHERE client_id = ?', [$since === null ? null : Time::format($since), $clientId]);
    }

    public function setCameBack(int $clientId, PowerMode $mode, bool $did): void
    {
        $modes = array_diff($this->get($clientId)['came_back'], [$mode->value]);
        if ($did) {
            $modes[] = $mode->value;
        }
        sort($modes);
        $this->store->execute('UPDATE client_power SET came_back = ? WHERE client_id = ?', [implode(',', $modes), $clientId]);
    }
}
