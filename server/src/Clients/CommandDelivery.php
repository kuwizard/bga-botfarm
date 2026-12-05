<?php

declare(strict_types=1);

namespace Botfarm\Server\Clients;

use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\Command;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Store;

/**
 * Commands ride back on heartbeat replies (D-BF-3) and are acked through `/ack` (§4.3).
 *
 * Each command goes out once. If no ack arrives within 60 s (a reply lost on the way, an agent
 * that restarted before acting), it goes out again on the next heartbeat. So the agent may see a
 * command twice and must treat its id as done once acked; every command kind is safe to repeat.
 */
final class CommandDelivery
{
    public const int REDELIVER_AFTER_S = 60;

    private readonly Commands $commands;

    public function __construct(Store $store)
    {
        $this->commands = new Commands($store);
    }

    /** @return list<Command> the commands to send now, marked sent */
    public function take(int $clientId, \DateTimeImmutable $now): array
    {
        $due = $this->commands->due($clientId, $now->modify('-' . self::REDELIVER_AFTER_S . ' seconds'));
        $this->commands->markSent(array_map(static fn($c): int => $c->id, $due), $now);

        return array_map(static fn($c): Command => new Command($c->id, $c->kind, $c->args ?? []), $due);
    }

    /**
     * Records the outcomes; an id without one is `done`. Unknown ids, another client's, and ids
     * acked before are ignored: an ack sent twice changes nothing.
     *
     * @return int how many commands were acked now
     */
    public function ack(int $clientId, AckRequest $ack, \DateTimeImmutable $now): int
    {
        $count = 0;
        foreach ($ack->commandIds as $id) {
            $count += $this->commands->ack($clientId, $id, $ack->outcome[$id] ?? 'done', $now);
        }

        return $count;
    }
}
