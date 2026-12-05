<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Service;

use Botfarm\Common\Log;
use Botfarm\Server\Service\Serve;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Meta;
use Botfarm\Tests\Server\Store\StoreTestCase;

final class ServeTest extends StoreTestCase
{
    private FakeOs $os;
    private Meta $meta;
    private Log $log;
    /** @var list<array{time: string, level: string, kind: string, text: string, context?: array<string, mixed>}> */
    private array $records = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->os = new FakeOs($this->clock);
        $this->meta = new Meta($this->store);
        $this->log = new Log(null, $this->clock);
        $this->log->onRecord(function (array $record): void {
            $this->records[] = $record;
        });
    }

    /** @param array<string, string> $env */
    private function serve(array $env = ['BOTFARM_SERVER_BIND' => '127.0.0.1']): Serve
    {
        return new Serve($this->os, $this->meta, $this->clock, $this->log, '/repo', '/home/farm', $env);
    }

    /** @return list<string> the texts of the records of this kind */
    private function texts(string $kind): array
    {
        return array_values(array_map(static fn(array $r): string => $r['text'], array_filter($this->records, static fn(array $r): bool => $r['kind'] === $kind)));
    }

    /** @return list<string> the `-S` address of each listener started */
    private function started(): array
    {
        return array_map(static fn(array $c): string => $c['command'][7], $this->os->children);
    }

    public function testPort(): void
    {
        self::assertSame(8787, Serve::port([]));
        self::assertSame(18787, Serve::port(['BOTFARM_SERVER_PORT' => '18787']));
        foreach (['0', 'abc', '70000', '', '8787 '] as $bad) {
            self::assertSame(8787, Serve::port(['BOTFARM_SERVER_PORT' => $bad]), $bad);
        }
    }

    public function testAddresses(): void
    {
        self::assertSame(['127.0.0.1', '127.0.0.2'], $this->serve(['BOTFARM_SERVER_BIND' => ' 127.0.0.1, 127.0.0.2,'])->addresses());
        self::assertSame(['127.0.0.1'], $this->serve([])->addresses(), 'no Tailscale');
        self::assertSame([], $this->os->ran);

        $answer = [0, "100.101.102.103\n"];
        $this->os->runner = static function (array $command) use (&$answer): array {
            return $answer;
        };
        $this->os->programs['tailscale'] = '/opt/homebrew/bin/tailscale';
        self::assertSame(['127.0.0.1', '100.101.102.103'], $this->serve([])->addresses());
        self::assertSame([['/opt/homebrew/bin/tailscale', 'ip', '-4']], $this->os->ran);

        // The app's binary when there is no CLI on the PATH
        $this->os->programs = ['Tailscale' => '/Applications/Tailscale.app/Contents/MacOS/Tailscale'];
        self::assertSame(['127.0.0.1', '100.101.102.103'], $this->serve([])->addresses());

        // Tailscale down, a LAN address, garbage, loopback: localhost only, never the LAN (D-BF-4)
        foreach ([[1, "Tailscale is stopped.\n"], [0, "192.168.1.5\n"], [0, "nonsense\n"], [0, "127.0.0.1\n"], [0, '']] as $case) {
            $answer = $case;
            self::assertSame(['127.0.0.1'], $this->serve([])->addresses(), $case[1]);
        }
    }

    public function testStartsOneListenerPerAddressAndStopsThemAllOnSignal(): void
    {
        $this->os->stopOnSleep = 3;
        $listen = null;
        $this->os->onSleep = function (int $n) use (&$listen): void {
            $listen ??= $this->meta->get(Serve::LISTEN_KEY);
        };

        $code = $this->serve(['BOTFARM_SERVER_BIND' => '127.0.0.1,100.64.0.5,::1', 'BOTFARM_SERVER_PORT' => '18787'])->run();

        self::assertSame(0, $code);
        self::assertSame('2026-12-05T12:00:00Z', $this->meta->get(Ticker::STARTED_KEY));
        self::assertSame(['127.0.0.1:18787', '100.64.0.5:18787', '[::1]:18787'], $this->started());
        $child = $this->os->children[0];
        self::assertSame([
            PHP_BINARY, '-q', '-d', 'log_errors=1', '-d', 'error_log=/home/farm/logs/php-errors.log',
            '-S', '127.0.0.1:18787', '/repo/server/public/router.php',
        ], $child['command']);
        self::assertSame(['/repo', '/home/farm/logs/http.out', '8', '18787'], [
            $child['cwd'], $child['log'], $child['env']['PHP_CLI_SERVER_WORKERS'] ?? null, $child['env']['BOTFARM_SERVER_PORT'] ?? null,
        ]);
        self::assertSame('{"127.0.0.1:18787":1000,"100.64.0.5:18787":1001,"[::1]:18787":1002}', $listen);

        // Stopped through their groups, and forgotten
        self::assertSame([[1000, SIGTERM, true], [1001, SIGTERM, true], [1002, SIGTERM, true], [1000, SIGKILL, true], [1001, SIGKILL, true], [1002, SIGKILL, true]], $this->os->signals);
        self::assertNull($this->meta->get(Serve::LISTEN_KEY));
        self::assertSame(['Server started'], $this->texts('server_started'));
        self::assertSame(['Listening on 127.0.0.1, 100.64.0.5, ::1'], $this->texts('server_addresses'));
        self::assertSame(['Server stopped'], $this->texts('server_stopped'));
    }

    public function testAListenerThatExitsIsStartedAgainWithBackoff(): void
    {
        // Each listener dies at once, three times; the fourth stays up 70 s, then dies once more
        $listen = null;
        $this->os->onSleep = function (int $n) use (&$listen): void {
            $listen = $this->meta->get(Serve::LISTEN_KEY);
            $last = array_key_last($this->os->running);
            if ($last !== null && ($last < 1003 || $n === 80)) {
                $this->os->exit($last);
            }
        };

        $this->serve()->run(90);

        self::assertSame([
            'php -S on 127.0.0.1 exited; starting it again in 1 s',
            'php -S on 127.0.0.1 exited; starting it again in 2 s',
            'php -S on 127.0.0.1 exited; starting it again in 4 s',
            'php -S on 127.0.0.1 exited; starting it again in 1 s', // healthy for over a minute: back to 1 s
        ], $this->texts('listener_exited'));
        self::assertCount(5, $this->os->children);
        // The group of each one that exited got SIGTERM: its workers may still hold the port
        self::assertSame([1000, SIGTERM, true], $this->os->signals[0]);
        self::assertSame('{"127.0.0.1:8787":1004}', $listen, 'recorded while running');
        self::assertNull($this->meta->get(Serve::LISTEN_KEY), 'forgotten once stopped');
    }

    public function testFollowsTailscaleComingUpAndGoingAway(): void
    {
        $this->os->programs['tailscale'] = '/usr/local/bin/tailscale';
        $lookups = 0;
        $this->os->runner = static function () use (&$lookups): array {
            return match ($lookups++) {
                0 => [1, 'Tailscale is stopped.'],
                1 => [0, "100.64.0.5\n"],
                default => [1, 'Tailscale is stopped.'],
            };
        };

        $listen = null;
        $this->os->onSleep = function () use (&$listen): void {
            $listen = $this->meta->get(Serve::LISTEN_KEY);
        };

        $this->serve([])->run(125);

        self::assertSame(3, $lookups, 'once a minute');
        self::assertSame(['127.0.0.1:8787', '100.64.0.5:8787'], $this->started());
        self::assertSame(['100.64.0.5 is no longer an address of this Mac'], $this->texts('listener_removed'));
        self::assertSame([[1001, SIGTERM, true], [1001, SIGKILL, true]], $this->os->signalsTo(1001));
        self::assertSame(['Listening on 127.0.0.1', 'Listening on 127.0.0.1, 100.64.0.5', 'Listening on 127.0.0.1'], $this->texts('server_addresses'));
        self::assertSame('{"127.0.0.1:8787":1000}', $listen);
    }

    public function testAListenerIgnoringSigtermIsKilledAfterThreeSeconds(): void
    {
        $this->os->stopOnSleep = 1;
        $this->os->stubborn[1000] = true;

        $this->serve()->run();

        self::assertSame([[1000, SIGTERM, true], [1000, SIGKILL, true]], $this->os->signals);
        self::assertEqualsWithDelta(4.0, $this->os->slept, 0.15, '1 s of supervising, then 3 s of waiting');
        self::assertFalse($this->os->childRunning(1000));
    }
}
