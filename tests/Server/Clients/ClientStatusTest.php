<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Clients;

use Botfarm\Common\Time;
use Botfarm\Server\Clients\ClientState;
use Botfarm\Server\Clients\ClientStatus;
use Botfarm\Server\Store\Record\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** §4.3's statuses, every boundary, against fixed times. */
final class ClientStatusTest extends TestCase
{
    private const string NOW = '2026-12-05T12:00:00Z';
    /** Up for 2 h: no grace */
    private const string LONG_UP = '2026-12-05T10:00:00Z';

    /**
     * @param ?array<string, mixed> $heartbeat
     * @param array<string, mixed> $settings
     */
    private static function client(?int $secondsAgo, ?array $heartbeat = null, array $settings = []): Client
    {
        $now = Time::parse(self::NOW);

        return new Client(
            1, 'attic-laptop', null, str_repeat('a', 64), [], $settings, '0.1.0',
            $secondsAgo === null ? null : $now->modify("-{$secondsAgo} seconds"),
            $heartbeat,
            Time::parse('2026-12-05T11:00:00Z'),
            null,
        );
    }

    private static function at(string $time, int $plus): \DateTimeImmutable
    {
        return Time::parse($time)->modify("+{$plus} seconds");
    }

    /** @return iterable<string, array{int, ClientState, ?string}> */
    public static function ages(): iterable
    {
        yield 'just now' => [0, ClientState::Online, null];
        yield '14 s' => [14, ClientState::Online, null];
        yield '15 s' => [15, ClientState::Lagging, null];
        yield '60 s' => [60, ClientState::Lagging, null];
        yield '61 s' => [61, ClientState::Lost, '2026-12-05T11:59:59Z'];
        yield 'lost for exactly 30 min' => [60 + 1800, ClientState::Lost, '2026-12-05T11:30:00Z'];
        yield 'lost for over 30 min' => [60 + 1801, ClientState::Offline, '2026-12-05T11:29:59Z'];
    }

    #[DataProvider('ages')]
    public function testByAgeOnAServerUpForLong(int $age, ClientState $state, ?string $lostSince): void
    {
        $status = ClientStatus::of(self::client($age), Time::parse(self::NOW), Time::parse(self::LONG_UP));

        self::assertSame($state, $status->state);
        self::assertSame($lostSince, $status->lostSince === null ? null : Time::format($status->lostSince));
        self::assertFalse($status->restarting);
    }

    public function testNeverHeardFromCountsFromEnrollment(): void
    {
        // Enrolled at 11:00, an hour ago
        $client = self::client(null);
        self::assertSame(ClientState::Offline, ClientStatus::of($client, Time::parse(self::NOW), Time::parse(self::LONG_UP))->state);
        self::assertSame(ClientState::Online, ClientStatus::of($client, self::at('2026-12-05T11:00:00Z', 10), Time::parse(self::LONG_UP))->state);
    }

    public function testNobodyIsLostInTheServersFirstTwoMinutes(): void
    {
        // Last seen 10 h ago: the Mac slept all night
        $client = self::client(36000);
        $started = '2026-12-05T11:58:00Z';

        $justUp = ClientStatus::of($client, Time::parse(self::NOW), Time::parse($started));
        self::assertSame([ClientState::Lagging, null], [$justUp->state, $justUp->lostSince]);

        // Lost from the end of the grace, then offline 30 min later, not at once
        $lost = ClientStatus::of($client, self::at(self::NOW, 1), Time::parse($started));
        self::assertSame([ClientState::Lost, '2026-12-05T12:00:00Z'], [$lost->state, Time::format($lost->lostSince ?? throw new \LogicException())]);
        self::assertSame(ClientState::Lost, ClientStatus::of($client, self::at(self::NOW, 1800), Time::parse($started))->state);
        self::assertSame(ClientState::Offline, ClientStatus::of($client, self::at(self::NOW, 1801), Time::parse($started))->state);

        // A client that calls in during the grace is simply online
        self::assertSame(ClientState::Online, ClientStatus::of(self::client(3), Time::parse(self::NOW), Time::parse($started))->state);
    }

    public function testAShutdownGoodbyeIsOfflineAtOnce(): void
    {
        $client = self::client(0, ['state' => 'stopping', 'goodbye' => ['reason' => 'shutdown']]);

        $status = ClientStatus::of($client, Time::parse(self::NOW), Time::parse(self::LONG_UP));
        self::assertSame([ClientState::Offline, false, null], [$status->state, $status->restarting, $status->lostSince]);
        // Even during the server's grace
        self::assertSame(ClientState::Offline, ClientStatus::of($client, Time::parse(self::NOW), Time::parse(self::NOW))->state);
    }

    public function testAPowerOffGoodbyeIsOffUntilTenMinutesAfterItsTimeThenLost(): void
    {
        $client = self::client(0, ['state' => 'stopping', 'goodbye' => ['reason' => 'power_off', 'until' => '2026-12-05T22:00:00Z']]);
        $up = Time::parse(self::LONG_UP);
        $hours = 10 * 3600;

        foreach ([0, 61, 7200, $hours, $hours + 600] as $after) {
            $status = ClientStatus::of($client, self::at(self::NOW, $after), $up);
            self::assertSame([ClientState::Off, null, false], [$status->state, $status->lostSince, $status->mayLease()], "{$after} s after the goodbye");
        }
        $lost = ClientStatus::of($client, self::at(self::NOW, $hours + 601), $up);
        self::assertSame([ClientState::Lost, '2026-12-05T22:10:00Z', '2026-12-05T22:00:00Z'], [$lost->state,
            Time::format($lost->lostSince ?? throw new \LogicException()), Time::format($lost->offUntil ?? throw new \LogicException())]);
        self::assertSame(ClientState::Offline, ClientStatus::of($client, self::at(self::NOW, $hours + 600 + 1801), $up)->state);
        // A Mac that has just woken gives it time to call in
        self::assertSame(ClientState::Lagging, ClientStatus::of($client, self::at(self::NOW, $hours + 601), self::at(self::NOW, $hours + 590))->state);
    }

    public function testARestartGoodbyeIsRestartingForTwoMinutesThenLost(): void
    {
        $client = self::client(0, ['state' => 'stopping', 'goodbye' => ['reason' => 'restart'], 'restarting_until' => '2026-12-05T12:02:00Z']);
        $up = Time::parse(self::LONG_UP);

        foreach ([0, 30, 61, 120] as $after) {
            $status = ClientStatus::of($client, self::at(self::NOW, $after), $up);
            self::assertSame([ClientState::Online, true], [$status->state, $status->restarting], "{$after} s after the goodbye");
        }
        $lost = ClientStatus::of($client, self::at(self::NOW, 121), $up);
        self::assertSame([ClientState::Lost, false, '2026-12-05T12:02:00Z'], [$lost->state, $lost->restarting, Time::format($lost->lostSince ?? throw new \LogicException())]);
        self::assertSame(ClientState::Lost, ClientStatus::of($client, self::at(self::NOW, 120 + 1800), $up)->state);
        self::assertSame(ClientState::Offline, ClientStatus::of($client, self::at(self::NOW, 120 + 1801), $up)->state);

        // The server's own grace still holds after the restart window
        self::assertSame(ClientState::Lagging, ClientStatus::of($client, self::at(self::NOW, 121), self::at(self::NOW, 60))->state);
    }

    public function testARestartGoodbyeWithoutAValidWindowFollowsTheNormalRules(): void
    {
        $client = self::client(61, ['state' => 'stopping', 'goodbye' => ['reason' => 'restart'], 'restarting_until' => 'soon']);

        $status = ClientStatus::of($client, Time::parse(self::NOW), Time::parse(self::LONG_UP));
        self::assertSame([ClientState::Lost, false], [$status->state, $status->restarting]);
    }

    public function testFlagsShownAlongside(): void
    {
        $up = Time::parse(self::LONG_UP);
        $now = Time::parse(self::NOW);

        $plain = ClientStatus::of(self::client(0, ['state' => 'working']), $now, $up);
        self::assertSame([false, false, false], [$plain->paused, $plain->draining, $plain->updating]);

        $paused = ClientStatus::of(self::client(0, ['state' => 'idle'], ['paused' => true]), $now, $up);
        self::assertSame([true, false, false], [$paused->paused, $paused->draining, $paused->updating]);

        $draining = ClientStatus::of(self::client(0, ['state' => 'draining']), $now, $up);
        self::assertSame([false, true, false], [$draining->paused, $draining->draining, $draining->updating]);

        // Flags stay on a client that went quiet
        $updating = ClientStatus::of(self::client(100, ['state' => 'updating']), $now, $up);
        self::assertSame([ClientState::Lost, false, false, true], [$updating->state, $updating->paused, $updating->draining, $updating->updating]);

        // A heartbeat body the server can't read is no flag, not an error
        $odd = ClientStatus::of(self::client(0, ['state' => 7, 'goodbye' => 'bye'], ['paused' => 'yes']), $now, $up);
        self::assertSame([ClientState::Online, false, false, false], [$odd->state, $odd->paused, $odd->draining, $odd->updating]);
    }
}
