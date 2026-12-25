<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

use Botfarm\Common\Clock;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Ui\Sync;

/**
 * `botfarm-server doctor` (H1, §9.1): can the clients reach this server, and the Mac them? It only
 * looks and says what to do; it changes nothing.
 *
 * `fail` is something that stops a client that should be playing; `warn` is worth fixing, or a client
 * that is simply turned off.
 *
 * @phpstan-type Check array{check: string, level: 'ok'|'warn'|'fail', text: string}
 */
final readonly class Doctor
{
    /** §13.9: WSL's clock drifts after Windows sleeps, and `finished_at` with it. */
    public const int MAX_SKEW_S = 30;

    private const float PROBE_TIMEOUT_S = 3.0;

    private Tailscale $tailscale;

    /** @param string $hostname this Mac's, to know its own agent by */
    public function __construct(
        private Store $store,
        private Clock $clock,
        private Os $os,
        private int $port,
        private string $hostname,
    ) {
        $this->tailscale = new Tailscale($os);
    }

    /**
     * @param list<string> $listening `<address>:<port>` of the listeners that run
     * @return non-empty-list<Check>
     */
    public function checks(array $listening): array
    {
        $status = $this->tailscale->status();

        return [
            ...$this->tailscaleChecks($status),
            ...$this->addressChecks($listening, $status),
            ...$this->clientChecks($status),
        ];
    }

    /** @return non-empty-list<Check> */
    private function tailscaleChecks(?TailscaleStatus $status): array
    {
        if ($this->tailscale->program() === null) {
            return [self::fail('tailscale', 'not installed on this Mac: only its own agent can reach the server (doc/NETWORK.md, step 1)')];
        }
        if ($status === null) {
            return [self::fail('tailscale', 'installed, but `tailscale status --json` gave no status: is the app running?')];
        }
        if (!$status->running() || $status->self === null) {
            return [self::fail('tailscale', "not connected (state {$status->state}): open the Tailscale app and connect, or run `tailscale up`")];
        }
        $checks = [self::ok('tailscale', "up, this Mac is {$status->self->dnsName} ({$status->self->ip})")];
        if (!$status->magicDns) {
            $checks[] = self::warn('tailscale', 'MagicDNS is off, so names don\'t work: turn it on in the admin console (DNS)');
        }

        return [...$checks, ...$this->keyChecks('tailscale', $status->self)];
    }

    /**
     * @param list<string> $listening
     * @return list<Check>
     */
    private function addressChecks(array $listening, ?TailscaleStatus $status): array
    {
        if ($listening === []) {
            return [self::fail('addresses', 'the server isn\'t running: `botfarm-server start`')];
        }
        $checks = [];
        foreach ($listening as $listen) {
            $address = trim(substr($listen, 0, (int) strrpos($listen, ':')), '[]');
            if ($address !== '::1' && !str_starts_with($address, '127.') && !Tailscale::isTailnetIp($address)) {
                $checks[] = self::fail('addresses', "listening on {$listen}, which is neither this Mac nor the tailnet: unset BOTFARM_SERVER_BIND and restart (D-BF-4)");
            }
        }
        $wanted = ["127.0.0.1:{$this->port}"];
        if ($status !== null && $status->running() && $status->self !== null) {
            $wanted[] = "{$status->self->ip}:{$this->port}";
        }
        foreach ($wanted as $listen) {
            if (!in_array($listen, $listening, true)) {
                $checks[] = self::fail('addresses', "not listening on {$listen}: the server looks its addresses up every minute, so try again in one, then restart it");
                continue;
            }
            $http = $this->os->httpStatus("http://{$listen}/", self::PROBE_TIMEOUT_S);
            $checks[] = $http === 200
                ? self::ok('addresses', "{$listen} answers")
                : self::fail('addresses', "{$listen} " . ($http === null ? 'does not answer' : "answers {$http}") . ': see ~/.botfarm/server/logs/');
        }
        if ($status?->host() !== null) {
            $checks[] = self::ok('addresses', "clients use http://{$status->host()}:{$this->port}");
        }

        return $checks;
    }

    /** @return list<Check> */
    private function clientChecks(?TailscaleStatus $status): array
    {
        $now = $this->clock->now();
        $startedAt = Sync::serverStart(new Meta($this->store), $now);
        $clients = (new Clients($this->store))->all();
        $checks = [];
        foreach ($clients as $client) {
            $state = ClientStatus::of($client, $now, $startedAt)->state;
            $checks[] = $this->heartbeatCheck($client, $state, $now);
            if ($status !== null && $status->running()) {
                array_push($checks, ...$this->networkChecks($client, $state, $status));
            }
        }

        return $clients === [] ? [self::ok('clients', 'none enrolled yet: `farm enroll-token`')] : $checks;
    }

    /** @return Check */
    private function heartbeatCheck(Client $client, ClientState $state, \DateTimeImmutable $now): array
    {
        if ($client->lastSeen === null) {
            return self::warn($client->name, 'enrolled, but its agent has never called');
        }
        $ago = Time::duration(max(0, $now->getTimestamp() - $client->lastSeen->getTimestamp())) . ' ago';
        if ($state === ClientState::Off) {
            return self::ok($client->name, "switched off from the dashboard, last heartbeat {$ago}");
        }
        if ($state === ClientState::Offline) {
            return self::warn($client->name, "offline, last heartbeat {$ago}");
        }
        if ($state !== ClientState::Online) {
            return self::fail($client->name, "{$state->value}, last heartbeat {$ago}: is its agent running, and does the Mac's firewall let php in?");
        }
        $time = $client->lastHeartbeat['time'] ?? null;
        if (!is_string($time) || !Time::isValid($time)) {
            return self::warn($client->name, "heartbeat {$ago}; agent {$client->agentVersion} doesn't send its clock: update it (`farm agent publish`), or restart it if it runs from a checkout");
        }
        // Both ends of the same heartbeat, so how old it is doesn't matter
        $skew = Time::parse($time)->getTimestamp() - $client->lastSeen->getTimestamp();
        if (abs($skew) > self::MAX_SKEW_S) {
            return self::warn($client->name, "heartbeat {$ago}; its clock is " . Time::duration(abs($skew)) . ($skew > 0 ? ' ahead' : ' behind')
                . ', and so are its games\' times (WSL after Windows slept? `sudo hwclock -s` there)');
        }

        return self::ok($client->name, "heartbeat {$ago}, clock within " . self::MAX_SKEW_S . ' s');
    }

    /** @return list<Check> */
    private function networkChecks(Client $client, ClientState $state, TailscaleStatus $status): array
    {
        $hostname = is_string($client->info['hostname'] ?? null) ? $client->info['hostname'] : '';
        if ($hostname !== '' && strcasecmp($hostname, $this->hostname) === 0) {
            return []; // the Mac's own agent: it calls localhost
        }
        $device = null;
        foreach ($status->peers as $peer) {
            if (strcasecmp($peer->name(), $client->name) === 0) {
                $device = $peer;
                break;
            }
            // Windows and its WSL share a host name, so this may be the wrong one of two: only a hint
            if ($hostname !== '' && strcasecmp($peer->hostName, $hostname) === 0) {
                $device ??= $peer;
            }
        }
        $rename = "run `sudo tailscale set --hostname={$client->name}` on it";
        if ($device === null) {
            return [self::warn($client->name, "no device of the tailnet has its name, so ssh and ping can't find it: {$rename}")];
        }
        $checks = [];
        if (strcasecmp($device->name(), $client->name) !== 0) {
            $checks[] = self::warn($client->name, "the tailnet calls it {$device->name()}, so the dashboard's ssh command doesn't work: {$rename}");
        }
        if ($state !== ClientState::Offline && $state !== ClientState::Off) {
            $answer = $this->tailscale->ping($device->ip);
            $checks[] = $answer === null
                ? self::fail($client->name, "{$device->ip} doesn't answer `tailscale ping`")
                : self::ok($client->name, "{$device->ip} answers in {$answer}");
        }

        return [...$checks, ...$this->keyChecks($client->name, $device)];
    }

    /** @return list<Check> */
    private function keyChecks(string $check, TailscaleDevice $device): array
    {
        return $device->keyExpiry === null ? [] : [self::warn($check,
            "its Tailscale key expires on {$device->keyExpiry->format('Y-m-d')}, and it drops off the tailnet then: disable key expiry in the admin console (Machines)")];
    }

    /** @return Check */
    private static function ok(string $check, string $text): array
    {
        return ['check' => $check, 'level' => 'ok', 'text' => $text];
    }

    /** @return Check */
    private static function warn(string $check, string $text): array
    {
        return ['check' => $check, 'level' => 'warn', 'text' => $text];
    }

    /** @return Check */
    private static function fail(string $check, string $text): array
    {
        return ['check' => $check, 'level' => 'fail', 'text' => $text];
    }
}
