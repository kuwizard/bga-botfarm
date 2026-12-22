<?php

declare(strict_types=1);

namespace Botfarm\Server\Ui;

use Botfarm\Common\Clock;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\ClientService;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Export\Exporter;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Store;

/**
 * The Sync button (D-BF-7): asks every online client to upload its spooled results, and exports what
 * is in the database now. What the clients upload in answer (within a heartbeat, 5 s) is exported by
 * the ticker as usual, so it isn't in the counts.
 */
final readonly class Sync
{
    /** `server_meta`: the last sync's report, shown next to the button. */
    public const string LAST_KEY = 'ui.last_sync';

    public function __construct(private Store $store, private Clock $clock, private Log $log)
    {
    }

    /** @return array<string, mixed> `{at, clients: [name…], export: {lines, failure_files, waiting, errors}}` */
    public function run(): array
    {
        $now = $this->clock->now();
        $startedAt = self::serverStart(new Meta($this->store), $now);
        $service = new ClientService($this->store, $this->clock);
        $asked = [];
        foreach ((new Clients($this->store))->all() as $client) {
            if (ClientStatus::of($client, $now, $startedAt)->state === ClientState::Online) {
                $service->command($client->id, CommandKind::FlushSpool);
                $asked[] = $client->name;
            }
        }
        $export = (new Exporter($this->store, $this->clock, $this->log))->pending()->toArray();
        $report = ['at' => Time::format($now), 'clients' => $asked, 'export' => ['errors' => (object) $export['errors']] + $export];
        (new Meta($this->store))->set(self::LAST_KEY, Json::encode($report, 'sync'));

        return $report;
    }

    /** When the server started or woke (D-BF-11); `$now` before the ticker's first tick. */
    public static function serverStart(Meta $meta, \DateTimeImmutable $now): \DateTimeImmutable
    {
        $started = $meta->get(Ticker::STARTED_KEY);

        return $started !== null && Time::isValid($started) ? Time::parse($started) : $now;
    }
}
