<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common\Protocol;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\Dto;
use Botfarm\Common\Protocol\EnrollRequest;
use Botfarm\Common\Protocol\EnrollResponse;
use Botfarm\Common\Protocol\ErrorResponse;
use Botfarm\Common\Protocol\Failure;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\HeartbeatResponse;
use Botfarm\Common\Protocol\JobLine;
use Botfarm\Common\Protocol\KitResult;
use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Common\Protocol\Metrics;
use Botfarm\Common\Protocol\ResultsRequest;
use Botfarm\Common\Protocol\ResultsResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every body survives wire form → DTO → wire form unchanged, also through JSON text. */
final class RoundTripTest extends TestCase
{
    /** @return iterable<string, array{class-string<Dto>, array<string, mixed>}> */
    public static function bodies(): iterable
    {
        yield 'enroll' => [EnrollRequest::class, Fixtures::enroll()];
        yield 'enroll, no location or MySQL' => [EnrollRequest::class, array_replace(Fixtures::enroll(), ['location' => null, 'mysql_version' => null])];
        yield 'enroll, with the user' => [EnrollRequest::class, Fixtures::enroll() + ['user' => 'pavel']];
        yield 'enroll reply' => [EnrollResponse::class, ['client_id' => 3, 'token' => 'secret']];
        yield 'heartbeat' => [HeartbeatRequest::class, Fixtures::heartbeat()];
        yield 'first heartbeat of a start' => [HeartbeatRequest::class, Fixtures::heartbeat() + ['info' => Fixtures::info()]];
        yield 'first heartbeat, with the user' => [HeartbeatRequest::class, Fixtures::heartbeat() + ['info' => Fixtures::info() + ['user' => 'pavel']]];
        yield 'heartbeat with the agent\'s clock' => [HeartbeatRequest::class, Fixtures::heartbeat() + ['time' => '2026-12-05T12:00:02Z']];
        yield 'heartbeat with the people logged in' => [HeartbeatRequest::class, Fixtures::heartbeat() + ['logins' => 0]];
        yield 'goodbye on shutdown' => [HeartbeatRequest::class, array_replace(Fixtures::heartbeat(), ['state' => 'stopping', 'goodbye' => ['reason' => 'shutdown']])];
        yield 'goodbye to restart' => [HeartbeatRequest::class, array_replace(Fixtures::heartbeat(), ['state' => 'stopping', 'goodbye' => ['reason' => 'restart']])];
        yield 'goodbye until a time' => [HeartbeatRequest::class, array_replace(Fixtures::heartbeat(), ['state' => 'stopping', 'goodbye' => ['reason' => 'power_off', 'until' => '2026-12-05T22:00:00Z']])];
        yield 'first heartbeat, with what its clock can do' => [HeartbeatRequest::class, Fixtures::heartbeat() + ['info' => Fixtures::info() + ['power' => 'ready']]];
        yield 'metrics without host, first sample' => [Metrics::class, array_diff_key(array_replace(Fixtures::metrics(), ['cpu_pct' => null, 'mysql_rss_mb' => null]), ['host' => 0])];
        yield 'heartbeat reply' => [HeartbeatResponse::class, Fixtures::heartbeatReply()];
        yield 'heartbeat reply, nothing to do' => [HeartbeatResponse::class, [
            'server_time' => '2026-12-05T12:00:02Z',
            'settings' => ['max_workers' => 4, 'projects' => ['nemesis'], 'paused' => true, 'mem_floor_pct' => 12, 'offline_buffer_min' => 60],
            'commands' => [],
            'agent_target' => null,
        ]];
        yield 'lease' => [LeaseRequest::class, Fixtures::lease()];
        yield 'lease reply' => [LeaseResponse::class, Fixtures::leaseReply()];
        yield 'lease reply, empty' => [LeaseResponse::class, ['jobs' => [], 'bundles' => []]];
        yield 'results' => [ResultsRequest::class, Fixtures::results()];
        yield 'results reply' => [ResultsResponse::class, ['accepted' => [1, 2], 'duplicate' => [3], 'rejected' => [['job' => 4, 'reason' => 'unknown job']]]];
        yield 'ack' => [AckRequest::class, ['command_ids' => [7, 8], 'outcome' => [7 => 'done', 8 => 'failed: no such job']]];
        yield 'error reply' => [ErrorResponse::class, ['error' => 'unauthorized', 'message' => 'Bad token']];
        yield 'job line' => [JobLine::class, ['job' => 81234, 'name' => '5p coop, seed 7', 'data' => [5, 'coop', 7]]];
        yield 'kit result, fail' => [KitResult::class, Fixtures::kitResult()];
        yield 'kit result, pass' => [KitResult::class, array_replace(Fixtures::kitResult(), ['status' => 'pass', 'entry' => Fixtures::entry('pass'), 'failure' => null])];
        yield 'failure, stuck with nothing known' => [Failure::class, [
            'kind' => 'stuck', 'class' => null, 'message' => 'No move', 'frame' => null, 'check' => null,
            'move' => null, 'moves_tail' => [], 'args' => null, 'trace' => [], 'text' => 'No move',
        ]];
    }

    /**
     * @param class-string<Dto> $class
     * @param array<string, mixed> $wire
     */
    #[DataProvider('bodies')]
    public function testRoundTrip(string $class, array $wire): void
    {
        self::assertSame($wire, $class::fromArray($wire)->toArray());
    }

    /**
     * @param class-string<Dto> $class
     * @param array<string, mixed> $wire
     */
    #[DataProvider('bodies')]
    public function testRoundTripThroughJson(string $class, array $wire): void
    {
        $dto = $class::fromArray($wire);
        self::assertEquals($dto, $class::fromArray(Json::decode(Json::encode($dto->toArray()))));
    }
}
