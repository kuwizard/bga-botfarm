<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Service;

use Botfarm\Common\Time;
use Botfarm\Server\Service\Doctor;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Meta;
use Botfarm\Tests\Server\Store\StoreTestCase;

final class DoctorTest extends StoreTestCase
{
    private const array LISTENING = ['127.0.0.1:8787', '100.101.102.103:8787'];
    private const string PONG = "pong from x (100.64.0.7) via 192.168.1.9:41641 in 4ms\n";

    private FakeOs $os;
    private string $status;
    private string $pong = self::PONG;

    protected function setUp(): void
    {
        parent::setUp();
        $this->status = (string) file_get_contents(__DIR__ . '/fixtures/tailscale-status.json');
        $this->os = new FakeOs($this->clock);
        $this->os->programs['tailscale'] = '/usr/local/bin/tailscale';
        $this->os->runner = fn(array $command): array => [0, $command[1] === 'ping' ? $this->pong : $this->status];
        // Long up: no grace for silent clients (D-BF-11)
        (new Meta($this->store))->set(Ticker::STARTED_KEY, Time::format($this->clock->now()->modify('-1 day')));
    }

    /**
     * @param list<string> $listening
     * @return list<string> `<level> <check>: <text>`
     */
    private function doctor(array $listening = self::LISTENING): array
    {
        $checks = (new Doctor($this->store, $this->clock, $this->os, 8787, 'Pavels-Mac.local'))->checks($listening);

        return array_map(static fn(array $c): string => "{$c['level']} {$c['check']}: {$c['text']}", $checks);
    }

    /** @param array<string, mixed> $heartbeat */
    private function enrolled(string $name, ?int $secondsAgo, array $heartbeat = [], string $hostname = 'elsewhere'): void
    {
        $clients = new Clients($this->store);
        $id = $clients->add($name, null, "hash-{$name}", ['hostname' => $hostname], [], $this->clock->now()->modify('-2 days'));
        if ($secondsAgo !== null) {
            $clients->recordHeartbeat($id, $this->clock->now()->modify("-{$secondsAgo} seconds"), $heartbeat, '0.1.0');
        }
    }

    /** @param list<string> $lines */
    private static function assertLine(string $start, array $lines): void
    {
        self::assertNotSame([], array_filter($lines, static fn(string $l): bool => str_starts_with($l, $start)), "{$start}\nnot in\n" . implode("\n", $lines));
    }

    public function testAllWell(): void
    {
        $this->enrolled('attic-laptop', 3, ['time' => Time::format($this->clock->now()->modify('-1 second'))]);

        self::assertSame([
            'ok tailscale: up, this Mac is pavels-mac.tail1234.ts.net (100.101.102.103)',
            'ok addresses: 127.0.0.1:8787 answers',
            'ok addresses: 100.101.102.103:8787 answers',
            'ok addresses: clients use http://100.101.102.103:8787',
            'ok attic-laptop: heartbeat 3 s ago, clock within 30 s',
            'ok attic-laptop: 100.64.0.7 answers in 4ms, direct',
        ], $this->doctor());
        self::assertSame(['http://127.0.0.1:8787/', 'http://100.101.102.103:8787/'], $this->os->probed);
    }

    public function testTailscaleTrouble(): void
    {
        $this->enrolled('attic-laptop', 3);

        $this->status = '{"BackendState": "Stopped"}';
        $lines = $this->doctor(['127.0.0.1:8787']);
        self::assertLine('fail tailscale: not connected (state Stopped)', $lines);
        self::assertCount(3, $lines, 'no address of the tailnet is asked for, and no client is pinged');

        $this->status = 'no daemon';
        self::assertLine('fail tailscale: installed, but', $this->doctor());

        $this->status = '{"BackendState": "Running", "Self": {"DNSName": "mac.t.ts.net.", "TailscaleIPs": ["100.101.102.103"], "KeyExpiry": "2027-01-02T00:00:00Z"}}';
        $lines = $this->doctor();
        self::assertLine('warn tailscale: MagicDNS is off', $lines);
        self::assertLine('warn tailscale: its Tailscale key expires on 2027-01-02', $lines);
        self::assertLine('ok addresses: clients use http://100.101.102.103:8787', $lines);

        $this->os->programs = [];
        self::assertLine('fail tailscale: not installed on this Mac', $this->doctor());
    }

    public function testAddresses(): void
    {
        self::assertLine('fail addresses: the server isn\'t running', $this->doctor([]));

        $lines = $this->doctor(['127.0.0.1:8787', '[::1]:8787', '192.168.1.5:8787', '0.0.0.0:8787']);
        self::assertLine('fail addresses: listening on 192.168.1.5:8787, which is neither', $lines);
        self::assertLine('fail addresses: listening on 0.0.0.0:8787, which is neither', $lines);
        self::assertLine('fail addresses: not listening on 100.101.102.103:8787', $lines);
        self::assertStringNotContainsString('::1', implode("\n", $lines));
        self::assertLine('ok clients: none enrolled yet', $lines);

        $this->os->http = 500;
        self::assertLine('fail addresses: 127.0.0.1:8787 answers 500', $this->doctor());
        $this->os->http = null;
        self::assertLine('fail addresses: 127.0.0.1:8787 does not answer', $this->doctor());
    }

    public function testClocks(): void
    {
        foreach (['at-limit' => 30, 'ahead' => 31, 'behind' => -7200] as $name => $skew) {
            // Its heartbeat came 4 s ago: the skew is against that moment, not against now
            $this->enrolled($name, 4, ['time' => Time::format($this->clock->now()->modify(($skew - 4) . ' seconds'))]);
        }
        $this->enrolled('old-agent', 4);
        $this->enrolled('garbled', 4, ['time' => 'noon']);

        $lines = $this->doctor();
        self::assertLine('ok at-limit: heartbeat 4 s ago, clock within 30 s', $lines);
        self::assertLine('warn ahead: heartbeat 4 s ago; its clock is 31 s ahead', $lines);
        self::assertLine('warn behind: heartbeat 4 s ago; its clock is 2 h 0 min behind', $lines);
        self::assertLine('warn old-agent: heartbeat 4 s ago; agent 0.1.0 doesn\'t send its clock', $lines);
        self::assertLine('warn garbled: heartbeat 4 s ago; agent 0.1.0 doesn\'t send its clock', $lines);
    }

    public function testSilentClients(): void
    {
        $this->pong = "no reply\n";
        $this->enrolled('attic-laptop', 300);
        $this->enrolled('abroad-pc', 90000);
        $this->enrolled('never', null);
        $this->enrolled('asleep', 7200, ['state' => 'stopping', 'goodbye' => ['reason' => 'power_off', 'until' => Time::format($this->clock->now()->modify('+1 hour'))]]);

        $lines = $this->doctor();
        self::assertLine('fail attic-laptop: lost, last heartbeat 5 min ago', $lines);
        self::assertLine('fail attic-laptop: 100.64.0.7 doesn\'t answer `tailscale ping`', $lines);
        self::assertLine('warn abroad-pc: offline, last heartbeat 25 h 0 min ago', $lines);
        self::assertLine('warn abroad-pc: its Tailscale key expires on 2027-06-01', $lines);
        self::assertLine('ok asleep: switched off from the dashboard, last heartbeat 2 h 0 min ago', $lines);
        self::assertLine('warn never: enrolled, but its agent has never called', $lines);
        self::assertCount(1, array_filter($this->os->ran, static fn(array $c): bool => $c[1] === 'ping'), 'a computer that is off isn\'t pinged');
    }

    public function testNamesOnTheTailnet(): void
    {
        $this->enrolled('mac', 3, hostname: 'pavels-mac.local');
        $this->enrolled('laptop', 3, hostname: 'desktop-attic');
        $this->enrolled('stranger', 3);

        $lines = $this->doctor();
        self::assertCount(1, array_filter($lines, static fn(string $l): bool => str_contains($l, ' mac: ')), 'its own agent needs no network');
        self::assertLine('warn laptop: the tailnet calls it attic-laptop, so the dashboard\'s ssh command doesn\'t work: run `sudo tailscale set --hostname=laptop`', $lines);
        self::assertLine('ok laptop: 100.64.0.7 answers', $lines);
        self::assertLine('warn stranger: no device of the tailnet has its name', $lines);
    }
}
