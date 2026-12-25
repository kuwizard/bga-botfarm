<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Ui;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\PowerMode;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Common\Time;
use Botfarm\Server\Clients\ClientError;
use Botfarm\Server\Clients\ClientService;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Store\ClientPower;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Bundles\BundlesTestCase;
use Botfarm\Tests\Server\Runs\FakeLister;
use PHPUnit\Framework\Attributes\DataProvider;

/** `/api/ui/…` through the App, in-process: every action and its effect (F1). */
final class UiApiTest extends BundlesTestCase
{
    private const string RUN = 'nemesis/20261205-120000';

    private App $app;
    private FakeLister $lister;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lister = new FakeLister();
        $this->app = App::create(
            $this->store, new Log(null, $this->clock), $this->clock, App::ASSETS, static fn(): string => 'req',
            bundles: $this->bundles, lister: $this->lister,
        );
        $this->register('robinson', $this->repo, [
            'requires' => ['php' => '>=8.4', 'extensions' => ['mysqli'], 'mysql' => '8.4'],
            'bot' => ['env_allowed' => ['BOT_BRANCH'], 'batch_size' => 10, 'job_timeout_s' => 1800, 'worker_budget_mb' => 300], 'results' => ['export_dir' => 'tools/bot-runs'],
        ]);
    }

    /**
     * @param ?array<string, mixed> $body null = no body at all
     * @return array{int, array<string, mixed>}
     */
    private function post(string $path, ?array $body = null): array
    {
        $json = $body === null ? '' : ($body === [] ? '{}' : Json::encode($body));
        $response = $this->app->handle(new Request('POST', "/api/ui/{$path}", [], [], $json));

        return [$response->status, Json::decodeObject($response->body())];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, string> $headers
     */
    private function state(array $query = [], array $headers = []): Response
    {
        return $this->app->handle(new Request('GET', '/api/ui/state', $query, $headers));
    }

    private function enroll(string $name, bool $online = true): int
    {
        $id = (new Clients($this->store))->add($name, null, hash('sha256', $name), ['threads' => 4], Enrollment::DEFAULT_SETTINGS, $this->clock->now());
        if ($online) {
            $client = (new Clients($this->store))->get($id);
            self::assertNotNull($client);
            (new Heartbeats($this->store, $this->clock))->receive($client, HeartbeatRequest::fromArray(['held' => [], 'events' => []] + Fixtures::heartbeat()));
        }

        return $id;
    }

    /** @return list<array{string, ?array<string, mixed>}> kind and args, oldest first */
    private function commands(int $clientId): array
    {
        return array_reverse(array_map(static fn($c): array => [$c->kind, $c->args], (new Commands($this->store))->recent($clientId, 20)));
    }

    public function testTheStateHasAnEtagToPollWith(): void
    {
        $first = $this->state();
        $etag = (string) $first->header('ETag');
        self::assertSame(200, $first->status);
        self::assertMatchesRegularExpression('/^"[0-9a-f]{16}"$/D', $etag);
        self::assertCount(2, (array) Json::decodeObject($first->body())['projects']);

        foreach ([$this->state(['since' => trim($etag, '"')]), $this->state(['since' => $etag]), $this->state([], ['If-None-Match' => $etag])] as $same) {
            self::assertSame([304, '', $etag], [$same->status, $same->body(), $same->header('ETag')]);
        }

        $this->enroll('mac');
        $changed = $this->state(['since' => $etag]);
        self::assertSame(200, $changed->status);
        self::assertNotSame($etag, $changed->header('ETag'));
    }

    public function testTheStateTakesTheViewersTimeZone(): void
    {
        self::assertSame(200, $this->state(['tz' => 'Europe/Moscow'])->status);
        $bad = $this->state(['tz' => '../etc']);
        self::assertSame([400, 'tz: not a time zone: "../etc"'], [$bad->status, Json::decodeObject($bad->body())['message']]);
    }

    public function testAnotherAddressOrSiteIsRefused(): void
    {
        self::assertSame(403, $this->app->handle(new Request('GET', '/api/ui/state', remoteAddr: '192.168.1.5'))->status);
        $crossSite = new Request('POST', '/api/ui/sync', [], ['Origin' => 'https://evil.example', 'Host' => 'localhost:8787']);
        self::assertSame(403, $this->app->handle($crossSite)->status);
    }

    public function testCreateARunWithEveryField(): void
    {
        $this->enroll('mac');
        [$status, $body] = $this->post('runs', [
            'project' => 'robinson', 'seeds' => 'new:2', 'env' => ['BOT_BRANCH' => '1'], 'only' => '3p', 'clients' => ['mac'], 'priority' => 5,
            'weight' => 2, 'offline_hours' => 1.5, 'replace' => true, 'note' => 'from the page',
        ]);

        self::assertSame(200, $status, Json::encode($body));
        self::assertSame(['robinson/20261205-120000', 2, '1-2', []], [$body['run'], $body['games'], $body['seeds'], $body['replaced']]);
        $run = (new Runs($this->store))->get('robinson/20261205-120000');
        self::assertNotNull($run);
        self::assertSame([['BOT_BRANCH' => '1'], '3p', ['mac'], 5, 2.0, 1.5, 'from the page', 'ui'], [
            $run->env, $run->onlyFilter, $run->clients, $run->priority, $run->weight, $run->offlineHours, $run->note, $run->origin,
        ]);
    }

    public function testCreateARunWithDefaults(): void
    {
        [$status, $body] = $this->post('runs', ['project' => 'nemesis', 'env' => null]);

        self::assertSame([200, self::RUN, '1'], [$status, $body['run'], $body['seeds']]);
    }

    /** @return iterable<string, array{array<string, mixed>, int, string}> */
    public static function badRuns(): iterable
    {
        yield 'no project' => [[], 400, 'run.project: missing'];
        yield 'unknown field' => [['project' => 'nemesis', 'force' => true], 400, 'run: unknown key force'];
        yield 'bad env' => [['project' => 'nemesis', 'env' => ['X' => 1]], 400, 'run.env.X: expected a string, got 1'];
        yield 'bad clients' => [['project' => 'nemesis', 'clients' => 'mac'], 400, 'run.clients: expected an array, got "mac"'];
        yield 'unknown project' => [['project' => 'nope'], 409, 'No project named "nope" (registered: nemesis, robinson)'];
        yield 'bad seeds' => [['project' => 'nemesis', 'seeds' => 'x'], 409, '--seeds must be new:N or a spec like 7, 3,9, 1-20 or 1-3,7, got "x"'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('badRuns')]
    public function testABadRunSaysWhy(array $body, int $status, string $message): void
    {
        [$got, $reply] = $this->post('runs', $body);

        self::assertSame([$status, $status === 409 ? 'refused' : 'bad_request', $message], [$got, $reply['error'], $reply['message']]);
    }

    public function testPauseResumeStop(): void
    {
        $this->post('runs', ['project' => 'nemesis']);

        foreach (['pause' => 'paused', 'resume' => 'queued', 'stop' => 'stopped'] as $action => $expected) {
            [$status, $body] = $this->post('runs/' . self::RUN . "/{$action}");
            self::assertSame([200, ['run' => self::RUN, 'status' => $expected, 'priority' => 0, 'clients' => null]], [$status, $body]);
        }
        [$status, $body] = $this->post('runs/' . self::RUN . '/pause');
        self::assertSame([409, 'refused', 'Cannot pause ' . self::RUN . ': it is stopped'], [$status, $body['error'], $body['message']]);
        [$status, $body] = $this->post('runs/nemesis/20200101-000000/stop');
        self::assertSame([404, 'No run nemesis/20200101-000000'], [$status, $body['message']]);
    }

    public function testPriorityAndClients(): void
    {
        $this->enroll('mac');
        $this->post('runs', ['project' => 'nemesis']);
        $path = 'runs/' . self::RUN;

        self::assertSame(7, $this->post("{$path}/priority", ['priority' => 7])[1]['priority']);
        self::assertSame(['mac'], $this->post("{$path}/clients", ['clients' => ['mac']])[1]['clients']);
        self::assertNull($this->post("{$path}/clients", ['clients' => null])[1]['clients']);
        self::assertSame(7, (new Runs($this->store))->get(self::RUN)?->priority);

        self::assertSame([400, 'run.priority: missing'], [$this->post("{$path}/priority", [])[0], $this->post("{$path}/priority", [])[1]['message']]);
        self::assertSame(400, $this->post("{$path}/clients", [])[0], 'null must be said, not left out');
        self::assertSame(409, $this->post("{$path}/clients", ['clients' => ['nobody']])[0]);
    }

    public function testIncludeAndExclude(): void
    {
        $this->enroll('mac');
        $this->enroll('attic');
        $this->post('runs', ['project' => 'nemesis']);
        $path = 'runs/' . self::RUN;

        self::assertSame(['attic'], $this->post("{$path}/exclude", ['client' => 'mac'])[1]['clients']);
        [$status, $body] = $this->post("{$path}/exclude", ['client' => 'attic']);
        self::assertSame([409, 'Cannot exclude attic from ' . self::RUN . ': no other client could play it'], [$status, $body['message']]);
        self::assertSame(['attic', 'mac'], $this->post("{$path}/include", ['client' => 'mac'])[1]['clients']);
        self::assertSame(400, $this->post("{$path}/include", [])[0]);
    }

    public function testRestartOnCurrent(): void
    {
        $this->post('runs', ['project' => 'nemesis', 'seeds' => '4-5', 'note' => 'again']);

        [$status, $body] = $this->post('runs/' . self::RUN . '/restart-on-current');

        self::assertSame([200, 'nemesis/20261205-120001', '4-5', [self::RUN]], [$status, $body['run'], $body['seeds'], $body['replaced']]);
        self::assertSame('again', (new Runs($this->store))->get('nemesis/20261205-120001')?->note);
        self::assertSame(RunStatus::Stopped, (new Runs($this->store))->get(self::RUN)?->status);
    }

    public function testSettingsChangeOnlyWhatIsNamed(): void
    {
        $id = $this->enroll('mac');

        [$status, $body] = $this->post("clients/{$id}/settings", ['max_workers' => 6, 'projects' => ['nemesis'], 'auto_update' => false]);

        $expected = [
            'max_workers' => 6, 'projects' => ['nemesis'], 'paused' => false, 'mem_floor_pct' => 12, 'offline_buffer_min' => 10,
            'batch_size_override' => null, 'auto_update' => false, 'power_off' => null, 'off_after_min' => null, 'starts' => null, 'starts_zone' => 'UTC',
        ];
        self::assertSame(200, $status);
        self::assertEquals($expected, $body['settings']);
        self::assertEquals(
            ['batch_size_override' => 3, 'auto_update' => true, 'max_workers' => null] + $expected,
            $this->post("clients/{$id}/settings", ['batch_size_override' => 3, 'auto_update' => true, 'max_workers' => null])[1]['settings'],
        );
        // The agent gets them with its next heartbeat
        $client = (new Clients($this->store))->get($id);
        self::assertNotNull($client);
        $reply = (new Heartbeats($this->store, $this->clock))->receive($client, HeartbeatRequest::fromArray(['held' => []] + Fixtures::heartbeat()));
        self::assertSame([['nemesis'], 3], [$reply->settings->projects, $reply->settings->batchSizeOverride]);
    }

    /** @return iterable<string, array{string, array<string, mixed>, string}> */
    public static function badClientRequests(): iterable
    {
        yield 'unknown setting' => ['settings', ['workers' => 1], 'settings: unknown key workers'];
        yield 'derived setting' => ['settings', ['worker_budget_mb' => 1], 'settings: unknown key worker_budget_mb'];
        yield 'negative workers' => ['settings', ['max_workers' => -1], 'settings.max_workers: expected at least 0, got -1'];
        yield 'null paused' => ['settings', ['paused' => null], 'settings.paused: must not be null'];
        yield 'floor over 100' => ['settings', ['mem_floor_pct' => 101], 'settings.mem_floor_pct: expected at most 100, got 101'];
        yield 'unknown project' => ['settings', ['projects' => ['*', 'nope']], 'settings.projects: no project named "nope"'];
        yield 'a way to go off that there isn\'t' => ['settings', ['power_off' => 'hibernate'], 'settings.power_off: expected one of off|sleep, got "hibernate"'];
        yield 'off after no time' => ['settings', ['off_after_min' => 0], 'settings.off_after_min: expected at least 1, got 0'];
        yield 'bad start times' => ['settings', ['starts' => '8 pm'], 'settings.starts: expected times like "08:00, 22:00", or "every 6 h" (1 to 168), got "8 pm"'];
        yield 'bad zone' => ['settings', ['starts' => '08:00', 'starts_zone' => 'Mars'], 'settings.starts_zone: not a time zone: "Mars"'];
        yield 'off until nothing' => ['power-off', [], 'power_off.until: missing'];
        yield 'off until a bad time' => ['power-off', ['until' => '22:00'], 'power_off.until: expected a UTC time like 2026-12-05T12:00:00Z, got "22:00"'];
        yield 'power_off as a plain command' => ['command', ['kind' => 'power_off'], 'command.kind: power_off is not sent by hand'];
        yield 'no kind' => ['command', [], 'command.kind: missing'];
        yield 'not by hand' => ['command', ['kind' => 'cancel_jobs'], 'command.kind: cancel_jobs is not sent by hand'];
        yield 'a project for drain' => ['command', ['kind' => 'drain', 'project' => 'nemesis'], 'command.project: only with purge_workspace, not drain'];
        yield 'purge of an unknown project' => ['command', ['kind' => 'purge_workspace', 'project' => 'nope'], 'command.project: no project named "nope"'];
        yield 'update mode' => ['update', ['mode' => 'later'], 'update.mode: expected one of drain|now, got "later"'];
        yield 'retire with a field' => ['retire', ['why' => 'old'], 'retire: unknown key why'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('badClientRequests')]
    public function testABadClientRequestIsA400AndChangesNothing(string $action, array $body, string $message): void
    {
        $id = $this->enroll('mac');
        $before = (new Clients($this->store))->get($id);

        [$status, $reply] = $this->post("clients/{$id}/{$action}", $body);

        self::assertSame([400, 'bad_request', $message], [$status, $reply['error'], $reply['message']]);
        self::assertEquals($before, (new Clients($this->store))->get($id));
        self::assertSame([], $this->commands($id));
    }

    public function testCommandsWaitForTheClientsHeartbeat(): void
    {
        $id = $this->enroll('mac', online: false);
        $kinds = ['drain', 'undrain', 'restart_agent', 'flush_spool', 'purge_workspace', 'restart_mysql', 'collect_diagnostics'];
        foreach ($kinds as $kind) {
            [$status, $body] = $this->post("clients/{$id}/command", ['kind' => $kind]);
            self::assertSame(200, $status);
            self::assertIsInt($body['command']);
        }
        $this->post("clients/{$id}/command", ['kind' => 'purge_workspace', 'project' => 'nemesis']);

        self::assertSame([...array_map(static fn(string $k): array => [$k, []], $kinds), ['purge_workspace', ['project' => 'nemesis']]], $this->commands($id));
    }

    public function testPowerOffIsSentOnlyToAClientThatCan(): void
    {
        $id = $this->enroll('mac');
        $clients = new Clients($this->store);
        $in = fn(int $seconds): array => ['until' => Time::format($this->clock->now()->modify("+{$seconds} seconds"))];
        $refused = function (string $why, int $seconds = 3600) use ($id, $in): void {
            [$status, $body] = $this->post("clients/{$id}/power-off", $in($seconds));
            self::assertSame([409, $why], [$status, $body['message']]);
        };
        $refused('mac is set to stay on: choose in its settings how it goes off');
        $this->post("clients/{$id}/settings", ['power_off' => 'sleep']);
        $refused("mac can't start itself again: run the installer on it once more");
        $clients->setInfo($id, ['power' => 'its clock is wrong'], '0.1.0');
        $refused("mac can't start itself again: its clock is wrong");
        $clients->setInfo($id, ['power' => 'ready'], '0.1.0');
        $refused('It can be off for 3 minutes to 7 days', 179);
        $refused('It can be off for 3 minutes to 7 days', 7 * 86400 + 1);
        self::assertSame([], $this->commands($id));

        $until = $in(3600);
        [$status, $body] = $this->post("clients/{$id}/power-off", $until);
        self::assertSame(200, $status);
        self::assertIsInt($body['command']);
        self::assertSame([['power_off', $until + ['mode' => 'sleep']]], $this->commands($id));

        $client = $clients->get($id);
        self::assertNotNull($client);
        (new Heartbeats($this->store, $this->clock))->receive($client, HeartbeatRequest::fromArray(
            ['held' => [], 'events' => [], 'state' => 'stopping', 'goodbye' => ['reason' => 'power_off'] + $until] + Fixtures::heartbeat(),
        ));
        $refused('mac is off');
        $shown = (array) ((array) Json::decodeObject($this->state()->body())['clients'])[0];
        self::assertSame(['off', $until['until']], [$shown['state'], $shown['off_until']]);

        // A new run says who is off, if it could play it
        $clients->setInfo($id, Fixtures::info(), '0.1.0');
        $this->enroll('other');
        [$status, $body] = $this->post('runs', ['project' => 'robinson', 'seeds' => '1']);
        self::assertSame([200, ['mac' => $until['until']]], [$status, $body['off'] ?? $body]);
        self::assertSame([], $this->post('runs', ['project' => 'robinson', 'seeds' => '2', 'clients' => ['other']])[1]['off']);
    }

    /** @phpstan-impure */
    private function autoOff(int $id): mixed
    {
        return Json::decodeObject($this->app->handle(new Request('GET', "/api/ui/clients/{$id}", [], []))->body())['auto_off'];
    }

    public function testTheClientPageSaysWhenItSwitchesItselfOff(): void
    {
        $id = $this->enroll('mac');
        self::assertNull($this->autoOff($id));
        $this->post("clients/{$id}/settings", ['off_after_min' => 15, 'starts' => '22:00']);
        $plan = (array) $this->autoOff($id);
        self::assertSame([null, 'its settings don’t say how it goes off'], [$plan['off_at'], $plan['stays_on']]);
        self::assertSame('2026-12-05T22:00:00Z', $plan['next_start']);
        $this->post("clients/{$id}/settings", ['power_off' => 'off', 'paused' => false]);
        (new Clients($this->store))->setInfo($id, ['power' => 'ready'], '0.1.0');
        (new ClientPower($this->store))->setCameBack($id, PowerMode::Off, true);
        $client = (new Clients($this->store))->get($id);
        self::assertNotNull($client);
        (new Heartbeats($this->store, $this->clock))->receive($client, HeartbeatRequest::fromArray(['held' => [], 'running' => [], 'events' => [], 'state' => 'idle', 'logins' => 0] + Fixtures::heartbeat()));
        $plan = (array) $this->autoOff($id);
        self::assertSame([Time::format($this->clock->now()->modify('+30 minutes')), null], [$plan['off_at'], $plan['stays_on']]);
    }

    public function testUpdateSendsTheTargetOrTheVersionAskedFor(): void
    {
        $id = $this->enroll('mac');
        [$status, $body] = $this->post("clients/{$id}/update");
        self::assertSame([409, 'No target agent version is set; publish one with `farm agent publish`'], [$status, $body['message']]);

        $releases = new Releases($this->store);
        $releases->add('aaaaaaaaaa', str_repeat('a', 64), 10, $this->clock->now());
        $releases->add('bbbbbbbbbb', str_repeat('b', 64), 10, $this->clock->now());
        (new Meta($this->store))->set(Heartbeats::TARGET_KEY, 'aaaaaaaaaa');
        $this->post("clients/{$id}/update");
        $this->post("clients/{$id}/update", ['version' => 'bbbbbbbbbb', 'mode' => 'now']);

        self::assertSame([
            ['update_agent', ['version' => 'aaaaaaaaaa', 'sha256' => str_repeat('a', 64), 'mode' => 'drain']],
            ['update_agent', ['version' => 'bbbbbbbbbb', 'sha256' => str_repeat('b', 64), 'mode' => 'now']],
        ], $this->commands($id));
        self::assertSame('No published agent cccccccccc', $this->post("clients/{$id}/update", ['version' => 'cccccccccc'])[1]['message']);
    }

    public function testRetireGivesTheGamesBackAndLocksTheClientOut(): void
    {
        $id = $this->enroll('mac');
        $this->post('runs', ['project' => 'nemesis', 'seeds' => '1-2']);
        $this->clock->advance(1);
        $this->post('runs', ['project' => 'nemesis', 'seeds' => '3']);
        $jobs = new Jobs($this->store);
        $runs = new Runs($this->store);
        foreach ([self::RUN => 3, 'nemesis/20261205-120001' => 1] as $run => $n) {
            $jobs->lease($jobs->pendingIds($run, $n), $id, $this->clock->now()->modify('+5 minutes'), $this->clock->now());
        }
        // The second run is being stopped, and waits only for this client
        $this->post('runs/nemesis/20261205-120001/stop');
        self::assertSame(RunStatus::Stopping, $runs->get('nemesis/20261205-120001')?->status);

        [$status, $body] = $this->post("clients/{$id}/retire");

        self::assertSame([200, ['released' => 4]], [$status, $body]);
        self::assertCount(4, $jobs->idsInState(self::RUN, JobState::Pending));
        self::assertSame(RunStatus::Stopped, $runs->get('nemesis/20261205-120001')->status);
        self::assertSame('client_retired', (new Events($this->store))->last($id)?->kind);
        $heartbeat = new Request('POST', '/api/agent/heartbeat', [], ['Authorization' => 'Bearer mac'], '{}');
        self::assertSame(401, $this->app->handle($heartbeat)->status);

        foreach (['settings', 'retire'] as $action) {
            [$status, $body] = $this->post("clients/{$id}/{$action}");
            self::assertSame([409, 'Client mac is retired'], [$status, $body['message']]);
        }
    }

    public function testTheClientPageHasAnEtagAndAFilter(): void
    {
        $id = $this->enroll('mac');
        $get = fn(string $path, array $query = []): Response => $this->app->handle(new Request('GET', "/api/ui/clients/{$path}", $query));

        foreach (["{$id}", "{$id}/metrics"] as $path) {
            $first = $get($path);
            self::assertSame(200, $first->status);
            $etag = trim((string) $first->header('ETag'), '"');
            self::assertSame([304, ''], [$get($path, ['since' => $etag])->status, $get($path, ['since' => $etag])->body()]);
        }
        (new Events($this->store))->add($id, null, EventLevel::Warn, 'mem_low', 'Backing off', $this->clock->now());
        (new Events($this->store))->add($id, null, EventLevel::Info, 'other', 'Fine', $this->clock->now());
        $kinds = static fn(Response $r): array => array_column((array) Json::decodeObject($r->body())['events'], 'kind');
        self::assertSame(['other', 'mem_low'], $kinds($get("{$id}")));
        self::assertSame(['mem_low'], $kinds($get("{$id}", ['level' => 'warn'])));

        $bad = $get("{$id}", ['level' => 'fatal']);
        self::assertSame([400, 'level: expected one of info|warn|error, got "fatal"'], [$bad->status, Json::decodeObject($bad->body())['message']]);
        self::assertSame(404, $get('99')->status);
        $this->post("clients/{$id}/retire");
        foreach (["{$id}", "{$id}/metrics"] as $path) {
            self::assertSame([404, 'Client mac is retired'], [$get($path)->status, Json::decodeObject($get($path)->body())['message']]);
        }
    }

    public function testUnknownClientsAre404(): void
    {
        foreach (['99', '0', 'mac', '1e3'] as $id) {
            [$status, $body] = $this->post("clients/{$id}/retire");
            self::assertSame([404, "No client {$id}"], [$status, $body['message']]);
        }
        $this->expectException(ClientError::class);
        $this->expectExceptionMessage('No client 99');
        (new ClientService($this->store, $this->clock))->retire(99);
    }

    public function testSyncAsksTheOnlineClientsAndExportsNow(): void
    {
        $quiet = $this->enroll('abroad');
        $this->clock->advance(30);
        $online = $this->enroll('mac');
        $this->post('runs', ['project' => 'robinson']);
        $jobs = new Jobs($this->store);
        $job = $jobs->pendingIds('robinson/20261205-120030', 1)[0];
        (new Results($this->store))->add($job, $online, ResultStatus::Pass, ['seed' => 1, 'result' => 'pass'], $this->clock->now());

        [$status, $body] = $this->post('sync');

        $expected = [
            'at' => '2026-12-05T12:00:30Z', 'clients' => ['mac'],
            'export' => ['errors' => [], 'lines' => 1, 'failure_files' => 0, 'waiting' => []],
        ];
        self::assertSame(200, $status);
        self::assertEquals($expected, $body);
        self::assertSame([['flush_spool', []]], $this->commands($online));
        self::assertSame([], $this->commands($quiet));
        self::assertStringContainsString('"client":"mac"', (string) file_get_contents("{$this->repo}/tools/bot-runs/runs.jsonl"));
        self::assertEquals($expected, Json::decodeObject($this->state()->body())['last_sync']);
        self::assertStringContainsString('"export":{"errors":{},', $this->state()->body(), 'no errors is {}, as in the answer to the sync');
    }

    public function testGoingOfflineAndComingBack(): void
    {
        $expected = ['since' => '2026-12-05T12:00:00Z', 'left' => false, 'waiting' => [], 'pending' => 0];

        self::assertSame([200, ['away' => $expected]], $this->post('away', ['on' => true]));
        self::assertSame($expected, Json::decodeObject($this->state()->body())['away']);
        self::assertSame([200, ['away' => null]], $this->post('away', ['on' => false]));
        self::assertSame(400, $this->post('away', ['on' => 'yes'])[0]);
    }

    public function testTheAgentTarget(): void
    {
        (new Releases($this->store))->add('aaaaaaaaaa', str_repeat('a', 64), 10, $this->clock->now());

        self::assertSame([200, ['agent_target' => 'aaaaaaaaaa']], $this->post('agent/target', ['version' => 'aaaaaaaaaa']));
        self::assertSame('aaaaaaaaaa', Json::decodeObject($this->state()->body())['agent_target']);
        self::assertSame([200, ['agent_target' => null]], $this->post('agent/target', ['version' => null]));
        self::assertNull(Json::decodeObject($this->state()->body())['agent_target']);
        self::assertSame(
            ['Clients stay on the agent they run', 'Clients should run agent v1 (aaaaaaaaaa)'],
            array_map(static fn($e): string => $e->text, (new Events($this->store))->recent(2)),
        );

        [$status, $body] = $this->post('agent/target', ['version' => 'bbbbbbbbbb']);
        self::assertSame([409, 'No published agent bbbbbbbbbb'], [$status, $body['message']]);
        self::assertSame(400, $this->post('agent/target', [])[0]);
    }

    public function testARunsPageDataHasItsOwnEtag(): void
    {
        $run = 'trickerion/20261205-120000';
        $this->register('trickerion', $this->repo, ['bot' => ['batch_size' => 10, 'job_timeout_s' => 1800, 'worker_budget_mb' => 300]]);
        $this->post('runs', ['project' => 'trickerion', 'seeds' => '1-2']);
        $get = fn(string $id, string $since = ''): Response => $this->app->handle(new Request('GET', "/api/ui/runs/{$id}", ['since' => $since]));

        $first = $get($run);
        $etag = (string) $first->header('ETag');
        self::assertSame(200, $first->status, $first->body());
        self::assertSame([$run], Json::decodeObject($first->body())['active']);
        self::assertSame([304, ''], [$get($run, $etag)->status, $get($run, $etag)->body()]);

        $this->register('other', $this->repo);
        self::assertSame(304, $get($run, $etag)->status, 'not this run\'s business');
        $this->post("runs/{$run}/pause");
        self::assertSame(200, $get($run, $etag)->status);

        $unknown = $get('nemesis/nope');
        self::assertSame([404, 'No run nemesis/nope'], [$unknown->status, Json::decodeObject($unknown->body())['message']]);
    }
}
