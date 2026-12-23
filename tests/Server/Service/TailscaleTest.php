<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Service;

use Botfarm\Common\FrozenClock;
use Botfarm\Server\Service\Tailscale;
use Botfarm\Server\Service\TailscaleDevice;
use Botfarm\Server\Service\TailscaleStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TailscaleTest extends TestCase
{
    private FakeOs $os;

    protected function setUp(): void
    {
        $this->os = new FakeOs(new FrozenClock('2026-12-05T12:00:00Z'));
        $this->os->programs['tailscale'] = '/usr/local/bin/tailscale';
    }

    private function answer(string $output, int $code = 0): Tailscale
    {
        $this->os->runner = static fn(array $command): array => [$code, $output];

        return new Tailscale($this->os);
    }

    public function testStatus(): void
    {
        $json = (string) file_get_contents(__DIR__ . '/fixtures/tailscale-status.json');
        $status = $this->answer($json . "Warning: client version \"1.90\" != tailscaled server version \"1.88\"\n")->status();

        self::assertNotNull($status);
        self::assertSame([['/usr/local/bin/tailscale', 'status', '--json']], $this->os->ran);
        self::assertTrue($status->running());
        self::assertSame('pavels-mac.tail1234.ts.net', $status->host());
        self::assertSame('100.101.102.103', $status->self?->ip, 'the IPv4 one');
        self::assertSame(['attic-laptop', 'abroad-pc'], array_map(static fn(TailscaleDevice $d): string => $d->name(), $status->peers));
        self::assertNull($status->peers[0]->keyExpiry);
        self::assertSame('2027-06-01', $status->peers[1]->keyExpiry?->format('Y-m-d'));
    }

    public function testStatusThatIsMissingOrIncomplete(): void
    {
        foreach (['', 'failed to connect to local Tailscale service', '{"Version": "1.90.0"}', '{broken}'] as $output) {
            self::assertNull($this->answer($output, 1)->status(), $output);
        }
        $stopped = $this->answer('{"BackendState": "NeedsLogin", "Self": {"DNSName": ""}, "Peer": null}', 1)->status();
        self::assertNotNull($stopped);
        self::assertSame(['NeedsLogin', false, null, []], [$stopped->state, $stopped->running(), $stopped->host(), $stopped->peers]);

        // Without MagicDNS the name means nothing to a client
        $noDns = TailscaleStatus::parse('{"BackendState": "Running", "Self": {"DNSName": "mac.t.ts.net.", "TailscaleIPs": ["100.64.0.1"]}}');
        self::assertSame('100.64.0.1', $noDns?->host());

        $this->os->programs = [];
        self::assertNull((new Tailscale($this->os))->status(), 'not installed');
    }

    public function testDevicesWithoutAUsableAddressAreLeftOut(): void
    {
        foreach ([null, ['DNSName' => 'a.b.'], ['DNSName' => 'a.b.', 'TailscaleIPs' => ['fd7a::1', '192.168.1.5', '127.0.0.1', 7]]] as $data) {
            self::assertNull(TailscaleDevice::of($data));
        }
        $device = TailscaleDevice::of(['DNSName' => 'a.b.', 'TailscaleIPs' => ['100.64.0.1'], 'KeyExpiry' => '0001-01-01T00:00:00Z']);
        self::assertSame(['', null], [$device?->hostName, $device?->keyExpiry]);
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function pings(): iterable
    {
        yield 'direct at last' => ["pong from attic-laptop (100.64.0.7) via DERP(fra) in 80ms\npong from attic-laptop (100.64.0.7) via 192.168.1.9:41641 in 4ms\n", '4ms, direct'];
        yield 'direct over IPv6' => ["pong from a (100.64.0.7) via [2a01::5]:41641 in 9ms\n", '9ms, direct'];
        yield 'relay only' => ["pong from a (100.64.0.7) via DERP(fra) in 80ms\ndirect connection not established\n", '80ms, relayed by DERP(fra)'];
        yield 'nothing' => ["ping \"100.64.0.7\" timed out\nno reply\n", null];
    }

    #[DataProvider('pings')]
    public function testPing(string $output, ?string $expected): void
    {
        self::assertSame($expected, $this->answer($output, 1)->ping('100.64.0.7'));
        self::assertSame([['/usr/local/bin/tailscale', 'ping', '--c=3', '--timeout=3s', '100.64.0.7']], $this->os->ran);
    }
}
