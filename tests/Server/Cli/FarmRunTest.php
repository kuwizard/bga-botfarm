<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Cli;

use Botfarm\Common\Json;
use Botfarm\Server\Cli\Farm;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Runs\CreatedRun;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Runs;
use Botfarm\Tests\Server\Bundles\BundlesTestCase;
use Botfarm\Tests\Server\Runs\FakeLister;
use PHPUnit\Framework\Attributes\DataProvider;

/** `farm run|stop|pause|resume`, on a fixture repo and a fake `bot.list`. */
final class FarmRunTest extends BundlesTestCase
{
    private FakeLister $lister;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lister = new FakeLister();
        $this->register('robinson', $this->repo, ['bot' => ['env_allowed' => ['BOT_BRANCH']]]);
    }

    /** @return resource */
    private static function memory()
    {
        $stream = fopen('php://memory', 'w+');

        return $stream !== false ? $stream : throw new \RuntimeException('php://memory');
    }

    /**
     * @param list<string> $args
     * @param array<string, mixed> $env
     * @return array{int, string, string}
     */
    private function farm(array $args, array $env = ['BOTFARM_SERVER_URL' => 'http://mac.tail1234.ts.net:8787/']): array
    {
        $out = self::memory();
        $err = self::memory();
        $code = (new Farm($this->store, $this->clock, $env, $out, $err, $this->lister, $this->bundles))->run($args);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testRunPrintsTheRunTheGamesAndTheDashboardUrl(): void
    {
        [$code, $out, $err] = $this->farm(['run', 'nemesis', '--seeds', '1-3']);

        self::assertSame([0, ''], [$code, $err]);
        self::assertMatchesRegularExpression(
            '#^Run nemesis/20261205-120000: 6 games, seeds 1-3, code [0-9a-f]{10}(\+[0-9a-f]{8})?\n  http://mac.tail1234.ts.net:8787/runs/nemesis/20261205-120000\n$#',
            $out,
        );
    }

    public function testRunWithEveryOption(): void
    {
        $this->enroll('attic-laptop');
        $this->enroll('mac');

        [$code, $out] = $this->farm([
            'run', 'robinson', '--seeds=new:2', '--env', 'BOT_BRANCH=0.5', '--only', '3p', '--clients', 'attic-laptop, mac',
            '--priority', '-1', '--weight=2.5', '--offline-hours', '12', '--note', 'night run', '--json',
        ], []);

        self::assertSame(0, $code);
        $json = Json::decodeObject($out);
        self::assertSame(['robinson/20261205-120000', 2, '1-2', [], 'http://localhost:8787/runs/robinson/20261205-120000'], [
            $json['run'], $json['games'], $json['seeds'], $json['replaced'], $json['url'],
        ]);
        self::assertSame([['project' => 'robinson', 'seeds' => '1-2', 'env' => ['BOT_BRANCH' => '0.5']]], $this->lister->calls);
        $run = $this->store->one('SELECT * FROM runs WHERE id = ?', ['robinson/20261205-120000']);
        self::assertSame(
            [-1, 2.5, 12.0, 'night run', '3p', 'cli', '["attic-laptop","mac"]', '{"BOT_BRANCH":"0.5"}'],
            array_map(static fn(string $k): mixed => $run[$k] ?? null, ['priority', 'weight', 'offline_hours', 'note', 'only_filter', 'origin', 'clients', 'env']),
        );
    }

    private function enroll(string $name): void
    {
        (new Clients($this->store))->add($name, null, hash('sha256', $name), ['os' => 'linux'], ['paused' => false], $this->clock->now());
    }

    public function testReplaceSaysWhatItStopped(): void
    {
        $this->farm(['run', 'nemesis']);

        [, $out] = $this->farm(['run', 'nemesis', '--replace']);
        self::assertStringStartsWith("Stopped nemesis/20261205-120000\nRun nemesis/20261205-120001: ", $out);

        [, $json] = $this->farm(['run', 'nemesis', '--replace', '--json']);
        self::assertSame(['nemesis/20261205-120001'], Json::decodeObject($json)['replaced']);
    }

    public function testARunSaysWhichClientsAreOff(): void
    {
        $this->farm(['run', 'nemesis']);
        $run = (new Runs($this->store))->get('nemesis/20261205-120000');
        self::assertNotNull($run);
        $created = new CreatedRun($run, 'abc', [], ['dell' => '2026-12-05T22:00:00Z']);

        $out = self::memory();
        Farm::printCreated($out, $created, 'http://mac', false);
        Farm::printCreated($out, $created, 'http://mac', true);
        rewind($out);
        $text = (string) stream_get_contents($out);
        self::assertStringContainsString("\n  dell is off until 2026-12-05T22:00:00Z, and joins then\n", $text);
        self::assertStringContainsString('"off":{"dell":"2026-12-05T22:00:00Z"}', $text);
    }

    public function testStopPauseResume(): void
    {
        $this->farm(['run', 'nemesis']);

        self::assertSame([0, "nemesis/20261205-120000 is paused\n", ''], $this->farm(['pause', 'nemesis/20261205-120000']));
        self::assertSame([0, "nemesis/20261205-120000 is queued\n", ''], $this->farm(['resume', 'nemesis/20261205-120000']));
        [, $out] = $this->farm(['stop', 'nemesis/20261205-120000', '--json']);
        self::assertSame(['run' => 'nemesis/20261205-120000', 'status' => 'stopped'], Json::decodeObject($out));
    }

    public function testIncludeExclude(): void
    {
        foreach (['mac', 'attic'] as $name) {
            (new Clients($this->store))->add($name, null, hash('sha256', $name), ['threads' => 4], Enrollment::DEFAULT_SETTINGS, $this->clock->now());
        }
        $this->farm(['run', 'nemesis']);
        $run = 'nemesis/20261205-120000';

        self::assertSame([0, "{$run} is played by attic\n", ''], $this->farm(['exclude', $run, 'mac']));
        [, $out] = $this->farm(['include', $run, 'mac', '--json']);
        self::assertSame(['run' => $run, 'status' => 'queued', 'clients' => ['attic', 'mac']], Json::decodeObject($out));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function failures(): iterable
    {
        yield 'unknown project' => [['run', 'nope'], 'farm: No project named "nope" (registered: nemesis, robinson)'];
        yield 'env not allowed' => [['run', 'nemesis', '--env', 'X=1'], "farm: X is not in nemesis's bot.env_allowed (it allows none)"];
        yield 'bad seeds' => [['run', 'nemesis', '--seeds', 'x'], 'farm: --seeds must be new:N or a spec like 7, 3,9, 1-20 or 1-3,7, got "x"'];
        yield 'no such run' => [['stop', 'nemesis/1'], 'farm: No run nemesis/1'];
        yield 'not stoppable' => [['resume', 'nope/1'], 'farm: No run nope/1'];
    }

    /** @param list<string> $args */
    #[DataProvider('failures')]
    public function testAProblemExitsWithOneAndJustTheMessage(array $args, string $message): void
    {
        [$code, $out, $err] = $this->farm($args);

        self::assertSame([1, '', "{$message}\n"], [$code, $out, $err]);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function badCommandLines(): iterable
    {
        yield 'run without a project' => [['run'], 'run needs a project'];
        yield 'run with an option first' => [['run', '--seeds', '1'], 'run needs a project'];
        yield 'bad env' => [['run', 'nemesis', '--env', 'lower=1'], '--env must be like KEY=VALUE, got "lower=1"'];
        yield 'env without a value' => [['run', 'nemesis', '--env'], '--env needs a value'];
        yield 'unknown option' => [['run', 'nemesis', '--force'], 'Unknown option: --force'];
        yield 'bad priority' => [['run', 'nemesis', '--priority', '1.5'], '--priority must be a whole number, got "1.5"'];
        yield 'bad weight' => [['run', 'nemesis', '--weight', 'heavy'], '--weight must be a number, got "heavy"'];
        yield 'stop without a run' => [['stop'], 'stop needs a run id'];
        yield 'include without a client' => [['include', 'nemesis/1'], 'include needs a run id and a client'];
        yield 'exclude with an option for a client' => [['exclude', 'nemesis/1', '--json'], 'exclude needs a run id and a client'];
        yield 'pause with an option first' => [['pause', '--json'], 'pause needs a run id'];
        yield 'resume with a stray argument' => [['resume', 'nemesis/1', 'extra'], 'Unexpected argument: extra'];
    }

    /** @param list<string> $args */
    #[DataProvider('badCommandLines')]
    public function testABadCommandLineExitsWithTwoAndTheUsage(array $args, string $message): void
    {
        [$code, $out, $err] = $this->farm($args);

        self::assertSame([2, ''], [$code, $out]);
        self::assertStringStartsWith("farm: {$message}\n\nUsage: farm <command>", $err);
        self::assertStringContainsString('run <project> [options]', $err);
    }

    public function testWithoutInjectionsItListsWithAProcessAndBundlesUnderTheServerHome(): void
    {
        $script = 'echo json_encode(["name" => "g " . getenv("BOT_SEEDS"), "data" => [], "seed" => (int) getenv("BOT_SEEDS")]), "\n";';
        $this->register('real', $this->repo, ['bot' => ['list' => [PHP_BINARY, '-r', $script]]]);
        $out = self::memory();
        $err = self::memory();

        $code = (new Farm($this->store, $this->clock, ['BOTFARM_SERVER_HOME' => "{$this->dir}/home"], $out, $err))->run(['run', 'real', '--seeds', '7']);

        rewind($out);
        rewind($err);
        self::assertSame([0, ''], [$code, stream_get_contents($err)]);
        self::assertStringStartsWith('Run real/20261205-120000: 1 games, seeds 7, code ', (string) stream_get_contents($out));
        self::assertCount(1, $this->glob("{$this->dir}/home/bundles/real/*/src.tar.gz"));
    }
}
