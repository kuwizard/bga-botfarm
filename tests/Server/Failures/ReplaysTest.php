<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Cli\Farm;
use Botfarm\Server\Failures\Clusterer;
use Botfarm\Server\Failures\GitHistory;
use Botfarm\Server\Failures\Replays;
use Botfarm\Server\Failures\Signature;
use Botfarm\Server\Failures\TriageError;
use Botfarm\Server\Failures\TriageReport;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Runs\RunError;
use Botfarm\Server\Runs\RunService;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Tests\Server\Bundles\BundlesTestCase;
use Botfarm\Tests\Server\Runs\FakeLister;
use PHPUnit\Framework\Attributes\DataProvider;

/** Replaying a cluster (G4): the run made, through the service, the CLI and the API, and what comes of it. */
final class ReplaysTest extends BundlesTestCase
{
    private const array ENV = ['bot' => ['env_allowed' => ['BOT_BRANCH', 'BOT_CANT_LOSE']]];

    private Clusters $clusters;
    private Failures $failures;
    private Jobs $jobs;
    private Runs $runs;
    private RunService $service;
    private int $projectId;
    private int $codeId;
    private int $clientId;
    private int $made = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clusters = new Clusters($this->store);
        $this->failures = new Failures($this->store);
        $this->jobs = new Jobs($this->store);
        $this->runs = new Runs($this->store);
        $this->service = RunService::on($this->store, $this->clock, $this->bundles, new FakeLister());
        $this->projectId = $this->register('robinson', $this->repo, self::ENV)->id;
        $this->codeId = $this->codes->add($this->projectId, 'aaaaaaaaaa', str_repeat('a', 40), '', $this->clock->now());
        $this->clientId = (new Clients($this->store))->add('mac', null, 'x', ['os' => 'macos'], ['paused' => false], $this->clock->now());
    }

    /**
     * A failed game, in the cluster of its message. A run of its own each time, as a seed fails again on another code.
     *
     * @param array<string, string> $env
     * @return int the failure's id
     */
    private function failed(int $seed, string $replay = '', array $env = [], string $message = 'x', string $kind = 'exception'): int
    {
        $run = 'robinson/20261201-' . sprintf('%06d', $this->made++);
        $this->runs->create($run, $this->projectId, $this->codeId, (string) $seed, 1, $this->clock->now()->modify('-1 day'), RunStatus::Done);
        $job = $this->jobs->addDone($run, "2p, seed {$seed}", [2, $seed], $seed, $this->clock->now());

        return $this->failure($job, $this->codeId, $seed, $message, "Boom\n{$replay}\n── Moves\n", $env, $kind);
    }

    /** @param array<string, string> $env */
    private function failure(int $job, int $codeId, int $seed, string $message, string $text = 'text', array $env = [], string $kind = 'exception'): int
    {
        $id = $this->failures->add(
            $this->projectId, $job, $codeId, $seed, "2p, seed {$seed}", $env, $kind, null, $message, null, null, 1,
            Signature::ofFields($kind, null, $message, null, null), $text, [], Failures::SOURCE_FARM, $this->clock->now(),
        );
        (new Clusterer($this->store, new GitHistory()))->assign($id, $this->clock->now());

        return $id;
    }

    private function clusterOf(int $failure): int
    {
        return $this->failures->get($failure)->clusterId ?? throw new \LogicException('no cluster');
    }

    /** Plays a game of a run: it passes, or fails with that message. */
    private function play(Run $run, int $index, ?string $message = null): void
    {
        $job = $this->jobs->byIds($this->jobIds($run->id))[$index];
        $failure = $message === null ? null : $this->failure($job->id, $run->codeId, $job->seed, $message);
        $this->jobs->setState([$job->id], JobState::Done, $this->clock->now());
        (new Results($this->store))->add(
            $job->id, $this->clientId, $failure === null ? ResultStatus::Pass : ResultStatus::Fail, ['seed' => $job->seed], $this->clock->now(), failureId: $failure,
        );
    }

    /** @return list<int> */
    private function jobIds(string $run): array
    {
        /** @var list<int> */
        return array_column($this->store->all('SELECT id FROM jobs WHERE run_id = ? ORDER BY id', [$run]), 'id');
    }

    private function replays(): Replays
    {
        return new Replays($this->store, $this->service);
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function farm(array $args): array
    {
        $streams = [];
        foreach ([0, 1] as $i) {
            $streams[$i] = fopen('php://memory', 'w+');
            self::assertNotFalse($streams[$i]);
        }
        [$out, $err] = $streams;
        $code = (new Farm($this->store, $this->clock, [], $out, $err, new FakeLister(), $this->bundles))->run($args);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testEachFailedGamePlaysOnceWithTheEnvironmentItHad(): void
    {
        $share = ['BOT_CANT_LOSE' => '0.5'];
        $first = $this->failed(9, "Replay: BOT_SEEDS=9 BOT_BRANCH=0 BOT_CANT_LOSE=1 composer bot -- --filter '2p,'", $share);
        $this->failed(9, "Replay: BOT_SEEDS=9 BOT_BRANCH=0 BOT_CANT_LOSE=1 composer bot -- --filter '2p,'"); // imported, or on another code
        $this->failed(10, "Replay: BOT_SEEDS=10 BOT_BRANCH=1 composer bot -- --filter '2p,'");
        $this->failed(9, "Replay: BOT_SEEDS=9 BOT_BRANCH=1 composer bot -- --filter '2p,'"); // the same seed as another game
        $this->failed(3, "Replay: BOT_SEEDS=3 composer bot -- --filter '2p,'");
        $this->failed(2, env: $share);
        $this->failed(50, message: 'another bug');

        $created = $this->replays()->create($this->clusterOf($first));

        $run = $created->run;
        self::assertSame(
            ['replay:' . $this->clusterOf($first), 10, 5, '2-3,9-10', [], null, 'Replay of cluster ' . $this->clusterOf($first), RunStatus::Queued],
            [$run->origin, $run->priority, $run->total, $run->seeds, $run->env, $run->clients, $run->note, $run->status],
        );
        self::assertNotSame('aaaaaaaaaa', $created->code, 'the repo as it is now');
        $games = $this->jobs->games($run->id);
        $envs = array_map(static fn(array $g): string => json_encode($g['env'], JSON_THROW_ON_ERROR), $games);
        self::assertEqualsCanonicalizing([
            [3, []], [2, $share], [9, ['BOT_BRANCH' => '0', 'BOT_CANT_LOSE' => '1']], [9, ['BOT_BRANCH' => '1']], [10, ['BOT_BRANCH' => '1']],
        ], array_map(static fn(array $g): array => [$g['seed'], $g['env']], $games));
        self::assertCount(4, array_unique($envs));
        $changes = count(array_filter(array_keys($envs), static fn(int $i): bool => $i > 0 && $envs[$i] !== $envs[$i - 1]));
        self::assertSame(3, $changes, 'the games of one environment are together, so they batch');
        self::assertSame(['name' => '2p, seed 9', 'data' => [2, 9]], array_intersect_key($games[(int) array_search(9, array_column($games, 'seed'), true)], ['name' => 1, 'data' => 1]));
    }

    public function testOnlyThePickedFailuresOnAnOlderCodeByOneClient(): void
    {
        [$a, , $c] = [$this->failed(1), $this->failed(2), $this->failed(3)];
        $cluster = $this->clusterOf($a);
        $old = $this->codeBundles->prepare($this->robinson());
        $this->write($this->repo, ['fix.php' => "<?php\n"]);

        $created = $this->replays()->create($cluster, [$c, $a, $c], $old->code, ['mac']);

        self::assertSame([$old->code, '1,3', ['mac']], [$created->code, $created->run->seeds, $created->run->clients]);
        self::assertSame("Replay of cluster {$cluster}, picked failures only", $created->run->note);
    }

    private function robinson(): Project
    {
        return (new Projects($this->store))->byName('robinson') ?? throw new \LogicException();
    }

    public function testWhatCantBeReplayed(): void
    {
        $cluster = $this->clusterOf($this->failed(1));
        $other = $this->failed(2, message: 'other');
        $third = $this->failed(3, message: 'third');
        $odd = $this->failed(4, message: 'odd', kind: Signature::NONDETERMINISM);
        $forbidden = $this->failed(5, 'Replay: BOT_SEEDS=5 BOT_NEW=1 composer bot', message: 'env');
        $gone = $this->failed(6, message: 'gone');
        $this->store->execute('UPDATE failures SET job_id = NULL WHERE id = ?', [$gone]);
        $empty = $this->clusters->add($this->projectId, 'empty', 'Empty');
        $merged = $this->clusterOf($third);
        $this->clusters->merge($merged, $cluster);

        $problems = [];
        foreach ([
            [99], [$merged], [$cluster, [$other]], [$cluster, [$other, $gone]], [$empty], [$this->clusterOf($odd)], [$this->clusterOf($forbidden)],
            [$this->clusterOf($gone)], [$cluster, null, 'bbbbbbbbbb'], [$cluster, null, null, ['nobody']],
        ] as $args) {
            try {
                $this->replays()->create(...$args);
                self::fail('no exception');
            } catch (TriageError | RunError $e) {
                $problems[] = $e->getMessage();
            }
        }

        self::assertSame([
            'No cluster 99',
            "Cluster {$merged} was merged into {$cluster}; use that one",
            "Not in cluster {$cluster}: failure {$other}",
            "Not in cluster {$cluster}: failures {$other}, {$gone}",
            "Cluster {$empty} has no failures to replay",
            'These games ended differently when played twice on the same code; a replay plays each once, so it would show nothing',
            "BOT_NEW is not in robinson's bot.env_allowed (BOT_BRANCH, BOT_CANT_LOSE)",
            "Failure {$gone} has no game stored, so it can't be replayed",
            'robinson has no bundle of code bbbbbbbbbb; only the codes of its last 10 runs are kept',
            'No client named "nobody" (enrolled: mac)',
        ], $problems);
        self::assertSame([], $this->runs->activeIds($this->projectId));
    }

    public function testWhatCameOfTheReplays(): void
    {
        $id = $this->clusterOf($this->failed(1));
        $this->failed(2);
        $this->failed(3);
        $report = new TriageReport($this->store, $this->clock);
        self::assertSame([], $report->replays($id));
        $this->git($this->repo, 'add', '-A');
        $this->git($this->repo, '-c', 'user.name=T', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', 'fix');

        $first = $this->replays()->create($id)->run;
        $this->play($first, 0, 'x');
        $this->play($first, 1, 'elsewhere');
        $elsewhere = (int) $this->store->value('SELECT MAX(id) FROM clusters');
        // A game that ended differently when played twice is no game of the replay
        $this->failure($this->jobIds($first->id)[0], $first->codeId, 1, 'y', kind: Signature::NONDETERMINISM);
        $this->clock->advance(60);
        $from = $this->clusterOf($this->failed(4, message: 'merged later'));
        $clean = $this->replays()->create($from)->run;
        $this->play($clean, 0);
        $this->runs->setStatus($clean->id, RunStatus::Done);
        $this->runs->markFinished($clean->id, $this->clock->now());
        $this->clusters->merge($from, $id);

        $commit = trim($this->git($this->repo, 'rev-parse', 'HEAD'));
        $code = $this->codes->get($first->codeId)->code ?? '';
        self::assertSame(substr($commit, 0, 10), $code, 'committed as it is');
        self::assertSame([
            [
                'run' => $clean->id, 'code' => $code, 'commit' => $commit, 'status' => 'done', 'created_at' => '2026-12-05T12:01:00Z', 'finished_at' => '2026-12-05T12:01:00Z',
                'total' => 1, 'played' => 1, 'failed' => 0, 'elsewhere' => [],
            ],
            [
                'run' => $first->id, 'code' => $code, 'commit' => $commit, 'status' => 'queued', 'created_at' => '2026-12-05T12:00:00Z', 'finished_at' => null,
                'total' => 3, 'played' => 2, 'failed' => 1, 'elsewhere' => [['id' => $elsewhere, 'title' => 'exception: elsewhere', 'status' => 'new', 'count' => 1]],
            ],
        ], $report->replays($id));
        self::assertSame([$clean->id, $first->id], array_column($report->cluster($id, 0)['replays'], 'run'));
        self::assertStringContainsString(
            "  Replay {$clean->id} on {$code}, done: 1 of 1 played, 0 failed like this\n"
            . "  Replay {$first->id} on {$code}, queued: 2 of 3 played, 1 failed like this; failed otherwise: 1 in cluster {$elsewhere}\n",
            $this->farm(['cluster', 'show', (string) $id])[1],
        );

        $this->write($this->repo, ['fix.php' => "<?php\n"]);
        $this->replays()->create($id);
        self::assertNull($report->replays($id)[0]['commit'], 'what was replayed is no commit');
    }

    public function testAReplayRestartedOnCurrentCodeKeepsItsGames(): void
    {
        $id = $this->clusterOf($this->failed(1, 'Replay: BOT_SEEDS=1 BOT_BRANCH=1 composer bot'));
        $this->failed(2);
        $old = $this->replays()->create($id)->run;
        $this->failed(3);

        $new = $this->service->restartOnCurrent($old->id, 'ui');

        self::assertSame([$old->id], $new->replaced);
        self::assertSame(["replay:{$id}", 10, 2], [$new->run->origin, $new->run->priority, $new->run->total]);
        self::assertSame($this->jobs->games($old->id), $this->jobs->games($new->run->id));

        $this->store->execute('DELETE FROM jobs WHERE run_id = ?', [$old->id]);
        $this->expectExceptionObject(new RunError("{$old->id} has no games"));
        $this->service->restartOnCurrent($old->id, 'ui');
    }

    public function testTheCommand(): void
    {
        $a = $this->failed(1);
        $b = $this->failed(2);
        $id = (string) $this->clusterOf($a);

        [$exit, $out, $err] = $this->farm(['cluster', 'replay', $id, '--code', 'current', '--clients', 'mac, ']);
        self::assertSame([0, ''], [$exit, $err]);
        self::assertMatchesRegularExpression('#^Run robinson/20261205-120000: 2 games, seeds 1-2, code [0-9a-f]{10}(\+[0-9a-f]{8})?\n  http://localhost:8787/runs/robinson/20261205-120000\n$#', $out);
        self::assertSame(['mac'], $this->runs->get('robinson/20261205-120000')?->clients);

        $code = $this->codes->bundled($this->projectId)[0]->code;
        [, $json] = $this->farm(['cluster', 'replay', $id, "--failures={$b}", "--code={$code}", '--json']);
        self::assertSame([
            'run' => 'robinson/20261205-120001', 'games' => 1, 'seeds' => '2', 'code' => $code, 'replaced' => [], 'off' => [],
            'url' => 'http://localhost:8787/runs/robinson/20261205-120001',
        ], Json::decodeObject($json));

        self::assertSame([1, "farm: No cluster 99\n"], [$this->farm(['cluster', 'replay', '99'])[0], $this->farm(['cluster', 'replay', '99'])[2]]);
        self::assertStringStartsWith('farm: cluster replay needs a cluster id', $this->farm(['cluster', 'replay'])[2]);
        self::assertStringStartsWith('farm: --failures needs failure ids like 1,2,3, got "x"', $this->farm(['cluster', 'replay', $id, '--failures', '1,x'])[2]);
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, array<string, mixed>}
     */
    private function post(App $app, string $path, array $body): array
    {
        $response = $app->handle(new Request('POST', "/api/ui/clusters/{$path}", [], [], $body === [] ? '{}' : Json::encode($body)));

        return [$response->status, Json::decodeObject($response->body())];
    }

    public function testTheButtonAndThePageThatShowsIt(): void
    {
        $app = App::create($this->store, new Log(null, $this->clock), $this->clock, bundles: $this->bundles, lister: new FakeLister());
        $a = $this->failed(1);
        $this->failed(2);
        $id = $this->clusterOf($a);
        $etag = static fn(): ?string => $app->handle(new Request('GET', "/api/ui/clusters/{$id}"))->header('ETag');
        $seen = [$etag()];

        [$status, $run] = $this->post($app, "{$id}/replay", ['failures' => null]);
        self::assertSame([200, 'robinson/20261205-120000', 2, '1-2', []], [$status, $run['run'], $run['games'], $run['seeds'], $run['replaced']]);
        $seen[] = $etag();
        self::assertSame($seen[1], $etag());
        $this->play($this->runs->get('robinson/20261205-120000') ?? throw new \LogicException(), 0);
        $seen[] = $etag();
        self::assertCount(3, array_unique($seen), 'a new replay and a game of it are shown');

        [$status, $run] = $this->post($app, "{$id}/replay", ['failures' => [$a], 'code' => $run['code'], 'clients' => ['mac']]);
        self::assertSame([200, 1], [$status, $run['games']]);

        self::assertSame(404, $this->post($app, '99/replay', [])[0]);
        self::assertSame(400, $this->post($app, "{$id}/replay", ['failures' => ['x']])[0]);
        self::assertSame(400, $this->post($app, "{$id}/replay", ['seeds' => '1'])[0]);
        [$status, $error] = $this->post($app, "{$id}/replay", ['failures' => [99]]);
        self::assertSame([409, 'refused', "Not in cluster {$id}: failure 99"], [$status, $error['error'], $error['message']]);
        self::assertSame(409, $this->post($app, "{$id}/replay", ['clients' => ['nobody']])[0]);
        self::assertSame(ClusterStatus::New, $this->clusters->get($id)?->status);
    }

    /** @return iterable<string, array{string, array<string, string>, array<string, string>}> text, the stored env, what to play with */
    public static function envs(): iterable
    {
        yield 'none known' => ["Boom\n", [], []];
        yield 'the run’s, when the text has no command' => ["Boom\n", ['B' => '1', 'A' => '2'], ['A' => '2', 'B' => '1']];
        yield 'the command counts more' => ["Boom\nReplay: BOT_SEEDS=7 A=0 composer bot -- --filter 'x'\n", ['A' => '0.5', 'B' => '1'], ['A' => '0', 'B' => '1']];
        yield 'a command with only the seed' => ["Replay: BOT_SEEDS=7 composer bot\n", [], []];
        yield 'only what stands before the command' => ["Replay: BOT_SEEDS=7 composer bot A=1\n", [], []];
        yield 'only at the start of a line' => ["the Replay: A=1 composer bot\n", [], []];
    }

    /**
     * @param array<string, string> $stored
     * @param array<string, string> $expected
     */
    #[DataProvider('envs')]
    public function testTheEnvironment(string $text, array $stored, array $expected): void
    {
        $failure = $this->failures->get($this->failure(1, $this->codeId, 7, 'x', $text, $stored));

        self::assertNotNull($failure);
        self::assertSame($expected, Replays::env($failure));
    }
}
