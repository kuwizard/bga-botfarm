<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common\Protocol;

use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\Command;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\Dto;
use Botfarm\Common\Protocol\EnrollRequest;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\HeartbeatResponse;
use Botfarm\Common\Protocol\KitResult;
use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Common\Protocol\ResultsRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** A bad body fails loudly, and the message says which field and why. */
final class ValidationTest extends TestCase
{
    /** @return iterable<string, array{class-string<Dto>, mixed, string}> */
    public static function badBodies(): iterable
    {
        $heartbeat = Fixtures::heartbeat();
        $metrics = Fixtures::metrics();
        $results = Fixtures::results();
        $result = fn(array $change, int $i = 0) => ['results' => [array_replace($results['results'][$i], $change)]];
        $resultWithout = fn(string $key, int $i) => ['results' => [array_diff_key($results['results'][$i], [$key => 0])]];

        yield 'stopping without a goodbye' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['state' => 'stopping']),
            'heartbeat.goodbye: missing; a heartbeat with state stopping is the goodbye and says why',
        ];
        yield 'stopping with a null goodbye' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['state' => 'stopping', 'goodbye' => null]),
            'heartbeat.goodbye: missing; a heartbeat with state stopping is the goodbye and says why',
        ];
        yield 'a goodbye while working' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['goodbye' => ['reason' => 'shutdown']]),
            'heartbeat.goodbye: only with state stopping, got state working',
        ];
        yield 'a goodbye with an unknown reason' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['state' => 'stopping', 'goodbye' => ['reason' => 'tired']]),
            'heartbeat.goodbye.reason: expected one of shutdown|restart|power_off, got "tired"',
        ];
        yield 'off without a time' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['state' => 'stopping', 'goodbye' => ['reason' => 'power_off']]),
            'heartbeat.goodbye.until: missing; a power_off goodbye says when the computer is back',
        ];
        yield 'a time without off' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['state' => 'stopping', 'goodbye' => ['reason' => 'restart', 'until' => '2026-12-05T22:00:00Z']]),
            'heartbeat.goodbye.until: only with reason power_off, got reason restart',
        ];
        yield 'a goodbye with an unknown key' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['state' => 'stopping', 'goodbye' => ['reason' => 'restart', 'in' => 5]]),
            'heartbeat.goodbye: unknown key in',
        ];
        yield 'not an object' => [HeartbeatRequest::class, 'hello', 'heartbeat: expected an object, got "hello"'];
        yield 'a list, not an object' => [HeartbeatRequest::class, [1, 2], 'heartbeat: expected an object, got an array'];
        yield 'unknown key' => [HeartbeatRequest::class, $heartbeat + ['extra' => 1], 'heartbeat: unknown key extra'];
        yield 'unknown nested key' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['metrics' => $metrics + ['gpu' => 1, 'fan' => 2]]),
            'heartbeat.metrics: unknown keys gpu, fan',
        ];
        yield 'wrong type' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['metrics' => array_replace($metrics, ['cpu_pct' => '12%'])]),
            'heartbeat.metrics.cpu_pct: expected a number, got "12%"',
        ];
        yield 'float for an integer' => [HeartbeatRequest::class, array_replace($heartbeat, ['held' => [1, 2.0]]), 'heartbeat.held[1]: expected an integer, got 2'];
        yield 'below the minimum' => [HeartbeatRequest::class, array_replace($heartbeat, ['spooled' => -1]), 'heartbeat.spooled: expected at least 0, got -1'];
        yield 'agent clock in local time' => [HeartbeatRequest::class, $heartbeat + ['time' => '2026-12-05 12:00:01'], 'heartbeat.time: expected a UTC time like 2026-12-05T12:01:10Z, got "2026-12-05 12:00:01"'];
        yield 'missing' => [HeartbeatRequest::class, array_diff_key($heartbeat, ['spooled' => 0]), 'heartbeat.spooled: missing'];
        yield 'bad enum' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['state' => 'sleeping']),
            'heartbeat.state: expected one of idle|working|draining|updating|preparing|memory_paused|stopping, got "sleeping"',
        ];
        yield 'bad time' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['events' => [['time' => '2026-12-05 12:00:01', 'level' => 'warn', 'kind' => 'k', 'text' => 't']]]),
            'heartbeat.events[0].time: expected a UTC time like 2026-12-05T12:01:10Z, got "2026-12-05 12:00:01"',
        ];
        yield 'bad code' => [
            LeaseRequest::class,
            ['want' => 1, 'projects_ready' => [['project' => 'nemesis', 'code' => 'HEAD']]],
            'lease.projects_ready[0].code: expected a code id like a1b2c3d4e5+0f9e8d7c, got "HEAD"',
        ];
        yield 'not a boolean' => [EnrollRequest::class, array_replace(Fixtures::enroll(), ['wsl' => 'yes']), 'enroll.wsl: expected true or false, got "yes"'];
        yield 'a list for a nested object' => [HeartbeatRequest::class, array_replace($heartbeat, ['metrics' => [1]]), 'heartbeat.metrics: expected an object, got an array'];
        yield 'an object for a list' => [HeartbeatRequest::class, array_replace($heartbeat, ['held' => ['a' => 1]]), 'heartbeat.held: expected an array, got an object'];
        yield 'a long string is cut in the message' => [
            HeartbeatRequest::class,
            array_replace($heartbeat, ['spooled' => str_repeat('x', 50)]),
            'heartbeat.spooled: expected an integer, got "' . str_repeat('x', 40) . '…"',
        ];
        yield 'nullable but missing' => [
            EnrollRequest::class,
            array_diff_key(Fixtures::enroll(), ['location' => 0]),
            'enroll.location: missing (null is allowed)',
        ];
        yield 'null for a required field' => [
            EnrollRequest::class,
            array_replace(Fixtures::enroll(), ['name' => null]),
            'enroll.name: must not be null',
        ];
        yield 'bad client name' => [
            EnrollRequest::class,
            array_replace(Fixtures::enroll(), ['name' => 'Attic Laptop']),
            'enroll.name: "Attic Laptop" doesn\'t match',
        ];
        yield 'too many results' => [
            ResultsRequest::class,
            ['results' => array_fill(0, 201, $results['results'][3])],
            'results.results: at most 200 per call, got 201',
        ];
        yield 'pass without entry' => [ResultsRequest::class, $resultWithout('entry', 0), 'results.results[0].entry: missing for a pass'];
        yield 'fail without failure' => [ResultsRequest::class, $resultWithout('failure', 1), 'results.results[0].failure: missing for a fail'];
        yield 'error without error' => [ResultsRequest::class, $resultWithout('error', 2), 'results.results[0].error: missing for an error'];
        yield 'cancelled with an entry' => [
            ResultsRequest::class,
            $result(['entry' => Fixtures::entry('pass')], 3),
            'results.results[0].entry: not allowed for a cancelled',
        ];
        yield 'pass with a failure' => [
            ResultsRequest::class,
            $result(['failure' => Fixtures::failure()]),
            'results.results[0].failure: not allowed for a pass',
        ];
        yield 'entry result differs from status' => [
            ResultsRequest::class,
            $result(['entry' => Fixtures::entry('fail')]),
            'results.results[0].entry.result: expected "pass" as the status says, got "fail"',
        ];
        yield 'entry without seed' => [
            ResultsRequest::class,
            $result(['entry' => ['result' => 'pass']]),
            'results.results[0].entry.seed: expected an integer, got null',
        ];
        yield 'bad error kind' => [
            ResultsRequest::class,
            $result(['error' => ['kind' => 'oom', 'text' => ''], 'status' => 'error'], 2),
            'results.results[0].error.kind: expected one of crash|timeout|memory|setup, got "oom"',
        ];
        yield 'unknown key in a failure' => [
            ResultsRequest::class,
            $result(['failure' => Fixtures::failure() + ['extra' => 1]], 1),
            'results.results[0].failure: unknown key extra',
        ];
        yield 'kit pass with a failure' => [
            KitResult::class,
            array_replace(Fixtures::kitResult(), ['status' => 'pass', 'entry' => Fixtures::entry('pass')]),
            'kit_result.failure: must be null for a pass',
        ];
        yield 'kit fail without a failure' => [
            KitResult::class,
            array_replace(Fixtures::kitResult(), ['failure' => null]),
            'kit_result.failure: missing for a fail',
        ];
        yield 'ack outcome for an id not acked' => [
            AckRequest::class,
            ['command_ids' => [7], 'outcome' => [8 => 'done']],
            'ack.outcome.8: not among command_ids',
        ];
        yield 'ack outcome neither done nor failed' => [
            AckRequest::class,
            ['command_ids' => [7], 'outcome' => [7 => 'ok']],
            'ack.outcome.7: "ok" doesn\'t match',
        ];
        yield 'bad bundle key' => [
            LeaseResponse::class,
            array_replace(Fixtures::leaseReply(), ['bundles' => ['nemesis' => []]]),
            'lease_reply.bundles: bad key "nemesis"',
        ];
        yield 'env value not a string' => [
            LeaseResponse::class,
            ['jobs' => [array_replace(Fixtures::leaseReply()['jobs'][0], ['env' => ['BOT_BRANCH' => 1]])], 'bundles' => []],
            'lease_reply.jobs[0].env.BOT_BRANCH: expected a string, got 1',
        ];
        yield 'bad run id' => [
            LeaseResponse::class,
            ['jobs' => [array_replace(Fixtures::leaseReply()['jobs'][0], ['run' => '20261205-120110'])], 'bundles' => []],
            'lease_reply.jobs[0].run: "20261205-120110" doesn\'t match',
        ];
        yield 'bad sha256' => [
            HeartbeatResponse::class,
            array_replace(Fixtures::heartbeatReply(), ['agent_target' => ['version' => '0.2.0', 'sha256' => 'abc']]),
            'heartbeat_reply.agent_target.sha256: "abc" doesn\'t match',
        ];
    }

    /** @param class-string<Dto> $class */
    #[DataProvider('badBodies')]
    public function testRefused(string $class, mixed $body, string $message): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage($message);
        $class::fromArray($body);
    }

    public function testRepliesIgnoreUnknownKeys(): void
    {
        $reply = Fixtures::heartbeatReply();
        $reply['new_field'] = 1;
        $reply['settings']['new_setting'] = true;
        $reply['commands'][0]['priority'] = 'high';

        self::assertEquals(
            HeartbeatResponse::fromArray(Fixtures::heartbeatReply()),
            HeartbeatResponse::fromArray($reply),
        );
    }

    /** An older server's lease, or a `held.json` an older agent left */
    public function testALeasedJobMayLackPriorityAndWeight(): void
    {
        $job = Fixtures::leaseReply()['jobs'][0];
        unset($job['priority'], $job['weight']);

        $read = \Botfarm\Common\Protocol\LeasedJob::fromArray($job);

        self::assertSame([0, 1.0], [$read->priority, $read->weight]);
    }

    public function testAnUnknownCommandKindDoesNotBreakTheReply(): void
    {
        $reply = Fixtures::heartbeatReply();
        $reply['commands'][] = ['id' => 9, 'kind' => 'defragment'];
        $commands = HeartbeatResponse::fromArray($reply)->commands;

        self::assertSame(CommandKind::CancelJobs, $commands[0]->knownKind());
        self::assertNull($commands[2]->knownKind());
        self::assertSame([], $commands[2]->args);
    }

    public function testCommandArgsMayBeLeftOut(): void
    {
        self::assertEquals(new Command(8, 'drain'), Command::fromArray(['id' => 8, 'kind' => 'drain']));
    }

    public function testEntryIsOpaqueBeyondSeedAndResult(): void
    {
        $entry = ['seed' => 7, 'result' => 'pass', 'anything' => ['the' => 'game wants']];
        $kit = KitResult::fromArray(array_replace(Fixtures::kitResult(), ['status' => 'pass', 'entry' => $entry, 'failure' => null]));
        self::assertSame($entry, $kit->entry);
    }
}
