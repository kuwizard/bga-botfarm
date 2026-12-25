<?php

declare(strict_types=1);

namespace Botfarm\Server\Notify;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Time;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Event;
use Botfarm\Server\Store\Store;

/**
 * F5's alerts: after each tick, what is new since the last one.
 *
 * - **Events** of {@see AlertKind::fromEvents()} alert as they come, read from a cursor.
 * - **Lost and back** follow the client's state: `client_lost` is written after 60 s, the alert waits for
 *   2 min, and a client is only "back" when it was reported lost. A shutdown goodbye writes neither event (§4.3).
 * - **New clusters** are read from a cursor too, all the new ones in one alert.
 *
 * One alert per kind and client in 10 min. A `memory_kill` within that is dropped: the client's page lists it.
 * Lost, back and clusters wait instead, and go out later if they are still true, so the last word is never
 * wrong. Each finished run counts by itself: two runs ending together are two alerts. So does each regressed
 * cluster: it regresses once, until someone marks it fixed again.
 *
 * What was handled is kept in `server_meta`, so a restarted ticker neither repeats nor misses anything. It is
 * saved before sending: an alert lost to a crash is better than one repeated every 5 s.
 */
final class Alerts implements Notify
{
    public const string STATE_KEY = 'alerts.state';
    public const int LOST_AFTER_S = 120;
    public const int LIMIT_S = 600;
    /** macOS shows about four lines. */
    private const int MAX_MESSAGE = 200;

    private readonly Meta $meta;
    private readonly AlertSettings $settings;
    private readonly Events $events;
    private readonly Clients $clients;
    private readonly Clusters $clusters;

    /** @var array<int, true> clients reported lost and not back yet */
    private array $lost = [];
    /** @var array<string, string> when each `kind:whose` was last sent, within {@see LIMIT_S} */
    private array $sent = [];
    /** @var list<array{AlertKind, string}> to send at the end of this tick */
    private array $outbox = [];

    public function __construct(Store $store, private readonly Channel $channel, private readonly Log $log)
    {
        $this->meta = new Meta($store);
        $this->settings = new AlertSettings($this->meta);
        $this->events = new Events($store);
        $this->clients = new Clients($store);
        $this->clusters = new Clusters($store);
    }

    public function afterTick(\DateTimeImmutable $now): void
    {
        $stored = $this->meta->get(self::STATE_KEY);
        $lastEvent = $this->events->maxId();
        $lastCluster = $this->clusters->maxId();
        // The very first tick with alerts: the past is not news
        $state = $stored === null ? ['event' => $lastEvent, 'cluster' => $lastCluster] : Json::decodeObject($stored, self::STATE_KEY);
        $this->load($state, $now);
        $this->outbox = [];

        // min: SQLite gives ids again once the newest rows are pruned
        $this->fromEvents(min(self::int($state['event'] ?? null), $lastEvent), $lastEvent, $now);
        $this->lostAndBack($now);
        $cluster = $this->newClusters(self::int($state['cluster'] ?? null), $lastCluster, $now);

        $new = Json::encode(['event' => $lastEvent, 'cluster' => $cluster, 'lost' => array_keys($this->lost), 'sent' => (object) $this->sent], self::STATE_KEY);
        if ($new !== $stored) {
            $this->meta->set(self::STATE_KEY, $new);
        }
        foreach ($this->outbox as [$kind, $message]) {
            $why = $this->channel->send($kind->title(), $message);
            if ($why === null) {
                $this->log->info('alert_sent', $message, ['alert' => $kind->value]);
            } else {
                $this->log->warn('alert_failed', "Could not send an alert: {$why}", ['alert' => $kind->value, 'message' => $message]);
            }
        }
    }

    /** @param array<string, mixed> $state */
    private function load(array $state, \DateTimeImmutable $now): void
    {
        $this->lost = [];
        foreach (is_array($state['lost'] ?? null) ? $state['lost'] : [] as $id) {
            $this->lost[self::int($id)] = true;
        }
        $this->sent = [];
        foreach (is_array($state['sent'] ?? null) ? $state['sent'] : [] as $key => $at) {
            if (is_string($at) && $now->getTimestamp() - Time::parse($at)->getTimestamp() < self::LIMIT_S) {
                $this->sent[(string) $key] = $at;
            }
        }
    }

    private function fromEvents(int $after, int $upTo, \DateTimeImmutable $now): void
    {
        $kinds = array_map(static fn(AlertKind $k): string => $k->value, AlertKind::fromEvents());
        foreach ($this->events->between($after, $upTo, $kinds) as $event) {
            $kind = AlertKind::from($event->kind);
            $whose = $kind === AlertKind::ClusterRegressed ? "event {$event->id}" : $event->runId ?? (string) $event->clientId;
            if (!$this->add($kind, $whose, $this->describe($event), $now)) {
                $this->log->info('alert_limited', "Not sent, there was one within 10 min: {$event->text}", ['alert' => $event->kind, 'client' => $event->clientId]);
            }
        }
    }

    private function describe(Event $event): string
    {
        $client = $event->clientId === null ? null : $this->clients->get($event->clientId);

        return ($client === null ? '' : "{$client->name}: ") . $event->text;
    }

    private function lostAndBack(\DateTimeImmutable $now): void
    {
        $clients = $this->clients->all();
        // A client retired while lost has no "back" to wait for
        $this->lost = array_intersect_key($this->lost, array_flip(array_map(static fn(Client $c): int => $c->id, $clients)));
        foreach ($clients as $client) {
            $last = $this->events->lastOfKinds($client->id, [AlertKind::ClientLost->value, AlertKind::ClientBack->value]);
            $reported = isset($this->lost[$client->id]);
            if ($last?->kind === AlertKind::ClientLost->value && !$reported) {
                $silent = $now->getTimestamp() - ($client->lastSeen ?? $client->enrolledAt)->getTimestamp();
                // Silent on purpose until its clock should have started it (H6): the event says so
                $wasOff = isset($client->lastHeartbeat['goodbye']['until']);
                $message = $wasOff ? $last->text : "No heartbeat from {$client->name} for " . Time::duration($silent);
                if ($silent >= self::LOST_AFTER_S && $this->add(AlertKind::ClientLost, (string) $client->id, $message, $now)) {
                    $this->lost[$client->id] = true;
                }
            } elseif ($last?->kind === AlertKind::ClientBack->value && $reported && $this->add(AlertKind::ClientBack, (string) $client->id, $last->text, $now)) {
                unset($this->lost[$client->id]);
            }
        }
    }

    /** @return int the last cluster handled */
    private function newClusters(int $after, int $upTo, \DateTimeImmutable $now): int
    {
        $new = $this->clusters->createdAfter($after);
        if ($new === []) {
            return $upTo;
        }
        $message = (count($new) === 1 ? '' : count($new) . ' new clusters: ')
            . implode('; ', array_map(static fn(array $c): string => "{$c['project']}: {$c['title']}", $new));

        return $this->add(AlertKind::NewCluster, '', $message, $now) ? $new[count($new) - 1]['id'] : $after;
    }

    /** @return bool whether it was handled (sent, or its kind is off); false when it is too soon after the last one */
    private function add(AlertKind $kind, string $whose, string $message, \DateTimeImmutable $now): bool
    {
        if (!$this->settings->isOn($kind)) {
            return true;
        }
        $key = "{$kind->value}:{$whose}";
        if (isset($this->sent[$key])) {
            return false;
        }
        $this->sent[$key] = Time::format($now);
        $line = explode("\n", $message, 2)[0]; // previous_boot_oom goes on with 20 lines of journal
        $this->outbox[] = [$kind, mb_strlen($line) > self::MAX_MESSAGE ? mb_substr($line, 0, self::MAX_MESSAGE - 1) . '…' : $line];

        return true;
    }

    private static function int(mixed $value): int
    {
        return is_int($value) ? $value : 0;
    }
}
