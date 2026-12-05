<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Scheduler;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Common\Protocol\ResultsResponse;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\JobState;
use Botfarm\Tests\Common\Protocol\Fixtures;

/** `/lease` and `/results` through the App, in-process (B4). */
final class QueueApiTest extends SchedulerTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = App::create($this->store, new Log(null, $this->clock), $this->clock, App::ASSETS, static fn(): string => 'req');
        $info = array_diff_key(Fixtures::enroll(), array_flip(['enroll_token', 'name', 'location', 'agent_version']));
        (new Clients($this->store))->add('attic-laptop', null, Auth::hashToken('secret'), $info, Enrollment::DEFAULT_SETTINGS, $this->clock->now());
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, array<string, mixed>}
     */
    private function post(string $path, array $body, ?string $token = 'secret'): array
    {
        $headers = $token === null ? [] : ['Authorization' => "Bearer {$token}"];
        $response = $this->app->handle(new Request('POST', $path, [], $headers, Json::encode($body)));

        return [$response->status, Json::decodeObject($response->body())];
    }

    public function testLeaseThenResults(): void
    {
        $run = $this->makeRun('nemesis', 3);

        [$status, $body] = $this->post('/api/agent/lease', ['want' => 2, 'projects_ready' => []]);
        self::assertSame(200, $status, Json::encode($body));
        $lease = LeaseResponse::fromArray($body);
        self::assertSame([1, 2], array_map(static fn($j): int => $j->job, $lease->jobs));
        self::assertSame($run, $lease->jobs[0]->run);

        [$status, $body] = $this->post('/api/agent/results', ['results' => [$this->wire(1), $this->wire(2, 'fail'), $this->wire(3)]]);
        self::assertSame(200, $status, Json::encode($body));
        $reply = ResultsResponse::fromArray($body);
        self::assertSame([[1, 2], []], [$reply->accepted, $reply->duplicate]);
        self::assertSame([[3, 'attempt 1 was never leased (the job is at attempt 0)']], array_map(static fn($r): array => [$r->job, $r->reason], $reply->rejected));
        self::assertSame(JobState::Done, $this->job(2)->state);
    }

    public function testBothNeedTheBearer(): void
    {
        self::assertSame(401, $this->post('/api/agent/lease', Fixtures::lease(), null)[0]);
        self::assertSame(401, $this->post('/api/agent/results', ['results' => []], 'wrong')[0]);
    }

    public function testBadBodiesAre400(): void
    {
        [$status, $body] = $this->post('/api/agent/lease', ['want' => -1, 'projects_ready' => []]);
        self::assertSame([400, 'bad_request'], [$status, $body['error']]);

        [$status, $body] = $this->post('/api/agent/results', ['results' => [['job' => 1, 'attempt' => 1, 'status' => 'pass', 'finished_at' => '2026-12-05T12:00:00Z']]]);
        self::assertSame([400, 'bad_request'], [$status, $body['error']]);
        self::assertStringStartsWith('results.results[0].entry', (string) $body['message']);
    }
}
