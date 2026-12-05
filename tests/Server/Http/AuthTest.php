<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Http;

use Botfarm\Server\Http\Auth;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Store\Clients;
use Botfarm\Tests\Server\Store\StoreTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

final class AuthTest extends StoreTestCase
{
    private Auth $auth;
    private Clients $clients;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clients = new Clients($this->store);
        $this->auth = new Auth($this->clients);
    }

    public function testHashToken(): void
    {
        self::assertSame(hash('sha256', 'secret'), Auth::hashToken('secret'));
    }

    public function testAgentWithItsToken(): void
    {
        $id = $this->clients->add('attic-laptop', null, Auth::hashToken('laptop-token'), [], [], $this->clock->now());
        $this->clients->add('mac', null, Auth::hashToken('mac-token'), [], [], $this->clock->now());

        $client = $this->auth->agent(new Request('POST', '/', [], ['Authorization' => 'Bearer laptop-token']));
        self::assertSame([$id, 'attic-laptop'], [$client->id, $client->name]);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function refusedAgents(): iterable
    {
        yield 'no header' => [[], 'Missing "Authorization: Bearer <token>"'];
        yield 'not a bearer' => [['Authorization' => 'Basic bWFjOg=='], 'Missing "Authorization: Bearer <token>"'];
        yield 'unknown token' => [['Authorization' => 'Bearer guessed'], 'Unknown client token; enroll again'];
        yield 'the stored hash itself' => [['Authorization' => 'Bearer ' . Auth::hashToken('laptop-token')], 'Unknown client token; enroll again'];
        yield 'retired' => [['Authorization' => 'Bearer old-token'], 'Client old-laptop is retired'];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('refusedAgents')]
    public function testRefusedAgents(array $headers, string $message): void
    {
        $this->clients->add('attic-laptop', null, Auth::hashToken('laptop-token'), [], [], $this->clock->now());
        $old = $this->clients->add('old-laptop', null, Auth::hashToken('old-token'), [], [], $this->clock->now());
        $this->clients->retire($old, $this->clock->now());

        try {
            $this->auth->agent(new Request('POST', '/api/agent/heartbeat', [], $headers));
            self::fail('No exception');
        } catch (HttpError $e) {
            self::assertSame([401, 'unauthorized', $message, ['WWW-Authenticate' => 'Bearer']], [$e->status, $e->error, $e->getMessage(), $e->headers]);
        }
    }

    /** @return iterable<string, array{string, bool}> */
    public static function addresses(): iterable
    {
        yield 'localhost' => ['127.0.0.1', true];
        yield 'loopback range' => ['127.255.0.9', true];
        yield 'IPv6 localhost' => ['::1', true];
        yield 'mapped localhost' => ['::ffff:127.0.0.1', true];
        yield 'tailnet start' => ['100.64.0.0', true];
        yield 'tailnet' => ['100.101.102.103', true];
        yield 'tailnet end' => ['100.127.255.255', true];
        yield 'mapped tailnet' => ['::ffff:100.100.1.1', true];
        yield 'below the tailnet' => ['100.63.255.255', false];
        yield 'above the tailnet' => ['100.128.0.0', false];
        yield 'LAN' => ['192.168.1.20', false];
        yield 'mapped LAN' => ['::ffff:192.168.1.20', false];
        yield 'public' => ['8.8.8.8', false];
        yield 'IPv6 public' => ['2001:db8::1', false];
        yield 'IPv6 any' => ['::', false];
        yield 'empty' => ['', false];
        yield 'garbage' => ['localhost', false];
    }

    #[DataProvider('addresses')]
    public function testUiAddresses(string $address, bool $allowed): void
    {
        self::assertSame($allowed, Auth::isUiAddress($address));
        try {
            $this->auth->ui(new Request('GET', '/', [], [], '', $address));
            self::assertTrue($allowed, 'Not refused');
        } catch (HttpError $e) {
            self::assertFalse($allowed, 'Refused');
            self::assertSame([403, 'forbidden', "The dashboard answers on localhost and the tailnet only, not {$address}"], [$e->status, $e->error, $e->getMessage()]);
        }
    }

    /** @return iterable<string, array{string, array<string, string>, bool}> */
    public static function origins(): iterable
    {
        yield 'no Origin (curl, the CLI)' => ['POST', ['Host' => 'localhost:8787'], true];
        yield 'same origin' => ['POST', ['Host' => 'localhost:8787', 'Origin' => 'http://localhost:8787'], true];
        yield 'same origin, any case' => ['POST', ['Host' => 'Mac.tail1234.ts.net:8787', 'Origin' => 'http://mac.tail1234.ts.net:8787'], true];
        yield 'same origin, default port' => ['POST', ['Host' => 'mac', 'Origin' => 'http://mac'], true];
        yield 'another site' => ['POST', ['Host' => 'localhost:8787', 'Origin' => 'https://evil.example'], false];
        yield 'another port' => ['POST', ['Host' => 'localhost:8787', 'Origin' => 'http://localhost:3000'], false];
        yield 'opaque origin' => ['POST', ['Host' => 'localhost:8787', 'Origin' => 'null'], false];
        yield 'no Host' => ['DELETE', ['Origin' => 'http://localhost:8787'], false];
        yield 'GET from another site' => ['GET', ['Host' => 'localhost:8787', 'Origin' => 'https://evil.example'], true];
        yield 'HEAD from another site' => ['HEAD', ['Host' => 'localhost:8787', 'Origin' => 'https://evil.example'], true];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('origins')]
    public function testUiCrossSiteWrites(string $method, array $headers, bool $allowed): void
    {
        try {
            $this->auth->ui(new Request($method, '/api/ui/runs', [], $headers));
            self::assertTrue($allowed, 'Not refused');
        } catch (HttpError $e) {
            self::assertFalse($allowed, 'Refused');
            self::assertSame([403, 'Cross-site request from ' . $headers['Origin'] . ' refused'], [$e->status, $e->getMessage()]);
        }
    }
}
