<?php

declare(strict_types=1);

namespace Botfarm\Server\Releases;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Release;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;

/** The agent version every client should run (§7.7): set by `farm agent publish` and the dashboard (F1). */
final readonly class TargetVersion
{
    public function __construct(private Store $store, private Clock $clock)
    {
    }

    /** null when none is set, or its release isn't registered: the same rule as the heartbeat's reply. */
    public function get(): ?Release
    {
        $version = (new Meta($this->store))->get(Heartbeats::TARGET_KEY);

        return $version === null ? null : (new Releases($this->store))->get($version);
    }

    /** @param ?Release $release null = no target: clients stay on the version they run */
    public function set(?Release $release): void
    {
        $this->store->transaction(function () use ($release): void {
            (new Meta($this->store))->set(Heartbeats::TARGET_KEY, $release?->version);
            $text = $release === null ? 'Clients stay on the agent they run' : 'Clients should run agent ' . (new Releases($this->store))->label($release->version);
            (new Events($this->store))->add(null, null, EventLevel::Info, 'agent_target', $text, $this->clock->now());
        });
    }
}
