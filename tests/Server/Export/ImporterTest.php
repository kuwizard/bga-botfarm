<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Export;

use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Export\Exporter;
use Botfarm\Server\Import\ImportError;
use Botfarm\Server\Import\Importer;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\JobState;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;

final class ImporterTest extends ExportTestCase
{
    private function importer(): Importer
    {
        return new Importer($this->store, $this->clock);
    }

    public function testTheLogBecomesOneFinishedRunPerRunValueAndCode(): void
    {
        $this->installFixtures();

        $report = $this->importer()->import($this->project);

        self::assertSame([11, 11, 0, 0, 0, 8], [$report->lines, $report->imported, $report->repeated, $report->fromFarm, $report->skippedTotal, $report->runs]);
        $runs = array_map(static fn($r): string => $r->id, (new Runs($this->store))->all());
        sort($runs);
        self::assertSame([
            'nemesis/20261117-101416@90afa1ff3a',
            'nemesis/20261117-104206@90afa1ff3a+08f1466b',
            'nemesis/20261117-111024@90afa1ff3a+22d8e3a3',
            'nemesis/20261117-131935@d72830ed7d+dafc2a58',
            'nemesis/20261130-232354@5a33116f64',
            'nemesis/20261203-121530@ba2180fb84',
            'nemesis/manual@90afa1ff3a',
            'nemesis/memtest1@93523b939c+babeae6d',
        ], $runs);
    }

    public function testARunHasItsGamesSeedsTimesAndOrigin(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);

        $run = (new Runs($this->store))->get('nemesis/20261203-121530@ba2180fb84') ?? throw new \LogicException('no run');
        self::assertSame([RunStatus::Done, '1150-1151', 2, 'import'], [$run->status, $run->seeds, $run->total, $run->origin]);
        self::assertSame(['2026-12-03T12:16:34Z', '2026-12-03T12:16:54Z'], [
            $run->startedAt?->format('Y-m-d\TH:i:s\Z'),
            $run->finishedAt?->format('Y-m-d\TH:i:s\Z'),
        ]);
        $manual = (new Runs($this->store))->get('nemesis/manual@90afa1ff3a') ?? throw new \LogicException('no run');
        self::assertSame(['1', 2], [$manual->seeds, $manual->total], 'the same seed twice: one seed, two games');
    }

    public function testAGameIsNamedAsTheManifestSays(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);

        $jobs = (new Jobs($this->store))->idsInState('nemesis/memtest1@93523b939c+babeae6d', JobState::Done);
        self::assertCount(2, $jobs);
        $job = (new Jobs($this->store))->get($jobs[1]) ?? throw new \LogicException('no job');
        self::assertSame(['5p standard, seed 5002', [5, 'standard', 5002], 5002, null, 1], [$job->name, $job->data, $job->seed, $job->clientId, $job->attempt]);
    }

    public function testAResultKeepsTheLineAndIsAlreadyExported(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);

        $jobId = (new Jobs($this->store))->idsInState('nemesis/memtest1@93523b939c+babeae6d', JobState::Done)[0];
        $result = (new Results($this->store))->get($jobId) ?? throw new \LogicException('no result');
        self::assertSame(
            [ResultStatus::Pass, Results::IMPORTED_CLIENT, 38.0, null],
            [$result->status, $result->clientId, $result->peakMb, $result->failureId],
        );
        self::assertNotNull($result->exportedAt);
        self::assertSame('MacBook-Air-2.local', $result->entry['host'] ?? null);
        self::assertSame(0, (new Exporter($this->store, $this->clock))->pending()->lines, 'an imported result is not exported again');
    }

    public function testEveryImportedLineExportsBackByteIdentical(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);

        $lines = [];
        foreach ((new Runs($this->store))->all() as $run) {
            foreach ((new Jobs($this->store))->idsInState($run->id, JobState::Done) as $id) {
                $lines[] = Exporter::line(((new Results($this->store))->get($id) ?? throw new \LogicException('no result'))->entry ?? [], null, null);
            }
        }
        sort($lines);
        $real = self::fixtureLines();
        sort($real);

        self::assertSame($real, $lines);
    }

    public function testAFailureKeepsItsFileAndIsReadAsAStructuredFailure(): void
    {
        $this->installFixtures();
        $report = $this->importer()->import($this->project);

        self::assertSame([6, 4], [$report->failures, $report->missingTexts]);
        $jobId = (new Jobs($this->store))->idsInState('nemesis/20261130-232354@5a33116f64', JobState::Done)[0];
        $failure = (new Failures($this->store))->forJob($jobId)[0];
        self::assertSame(
            ['validate', null, 'Validate after actTakeAtomicAction', 'C2', 112, 'import', 100, '1p first, seed 100'],
            [$failure->kind, $failure->class, $failure->message, $failure->checkId, $failure->move, $failure->source, $failure->seed, $failure->name],
        );
        self::assertSame(
            (string) file_get_contents(__DIR__ . '/fixtures/failures/1p-first-seed100-5a33116f64.txt'),
            $failure->text,
        );
        self::assertSame(40, strlen($failure->signature));
        self::assertSame($failure->id, (new Results($this->store))->get($jobId)?->failureId);
    }

    public function testAFailureWhoseFileIsGoneKeepsTheLogsFirstLine(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);

        $jobId = (new Jobs($this->store))->idsInState('nemesis/20261117-104206@90afa1ff3a+08f1466b', JobState::Done)[0];
        $failure = (new Failures($this->store))->forJob($jobId)[0];
        self::assertSame(['stuck', '3 players coop, seed 1, move 5000: the game never ends'], [$failure->kind, $failure->text]);
    }

    public function testAnExceptionFailureHasItsClassAndTheFrameInsideTheGame(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);

        $jobId = (new Jobs($this->store))->idsInState('nemesis/20261117-111024@90afa1ff3a+22d8e3a3', JobState::Done)[0];
        $failure = (new Failures($this->store))->forJob($jobId)[0];
        self::assertSame(['exception', 'mysqli_sql_exception', null], [$failure->kind, $failure->class, $failure->frame], 'the harness failed before the game ran');
        self::assertStringContainsString('Stack trace:', $failure->text);
    }

    public function testFailuresGoIntoClusters(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);
        $this->importer()->import($this->project);

        self::assertSame(0, $this->store->value('SELECT COUNT(*) FROM failures WHERE cluster_id IS NULL'));
        self::assertSame(6, $this->store->value('SELECT SUM(count) FROM clusters'), 'a second import counts nothing twice');
        $cluster = (new Clusters($this->store))->withNewFailures(new \DateTimeImmutable('2026-11-30T00:00:00Z'), 9)[0];
        self::assertSame(['validate C2: validate after …', 'new', 1], [$cluster['title'], $cluster['status'], $cluster['count']]);
    }

    public function testACodeIsStoredWithItsCommitAndNoBundle(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);

        $code = (new Codes($this->store))->find($this->project->id, '93523b939c+babeae6d') ?? throw new \LogicException('no code');
        self::assertSame(['93523b939c', null], [$code->commitSha, $code->srcSha256]);
        self::assertNotNull((new Codes($this->store))->find($this->project->id, '5a33116f64'));
    }

    public function testImportingAgainChangesNothing(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);
        $before = $this->counts();

        $again = $this->importer()->import($this->project);

        self::assertSame([11, 0, 11, 0], [$again->lines, $again->imported, $again->repeated, $again->failures]);
        self::assertSame($before, $this->counts());
    }

    public function testOtherWritersGetTheirTurnDuringAnImport(): void
    {
        $this->installFixtures();
        $held = [];
        $importer = new Importer($this->store, $this->clock, holdS: 0.0, pause: function () use (&$held): void {
            $held[] = $this->store->inTransaction();
        });

        $report = $importer->import($this->project);

        self::assertSame(11, $report->imported);
        self::assertSame(array_fill(0, 11, false), $held, 'the database is free after every game');
    }

    public function testAnImportThatWasCutOffIsFinishedByTheNext(): void
    {
        $this->installFixtures();
        $pauses = 0;
        $importer = new Importer($this->store, $this->clock, holdS: 0.0, pause: static function () use (&$pauses): void {
            if (++$pauses === 10) {
                throw new \RuntimeException('cut off');
            }
        });
        try {
            $importer->import($this->project);
            self::fail('The import was not cut off');
        } catch (\RuntimeException $e) {
            self::assertSame('cut off', $e->getMessage());
        }

        $again = $this->importer()->import($this->project);

        self::assertSame([1, 10], [$again->imported, $again->repeated]);
        $run = (new Runs($this->store))->get('nemesis/20261203-121530@ba2180fb84') ?? throw new \LogicException('no run');
        self::assertSame(['1150-1151', 2], [$run->seeds, $run->total]);
    }

    public function testThePauseIsLongEnoughForAWaitingWriter(): void
    {
        $this->installFixtures();
        file_put_contents("{$this->repo}/tools/bot-runs/runs.jsonl", self::fixtureLines()[0] . "\n");
        $start = microtime(true);

        (new Importer($this->store, $this->clock, holdS: 0.0))->import($this->project);

        self::assertGreaterThan(0.1, microtime(true) - $start, 'SQLite sleeps up to 100 ms between two tries for the lock');
    }

    public function testNewLinesAreAddedToTheRunTheyBelongTo(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);
        $lines = self::fixtureLines();
        $next = self::decode($lines[10]);
        $next['seed'] = 5003;
        $next['time'] = '2026-12-05T00:30:00+00:00';
        file_put_contents("{$this->repo}/tools/bot-runs/runs.jsonl", Exporter::line($next, null, null) . "\n", FILE_APPEND);

        $again = $this->importer()->import($this->project);

        self::assertSame([1, 11, 8], [$again->imported, $again->repeated, $again->runs]);
        $run = (new Runs($this->store))->get('nemesis/memtest1@93523b939c+babeae6d') ?? throw new \LogicException('no run');
        self::assertSame(['5001-5003', 3], [$run->seeds, $run->total]);
        self::assertSame('2026-12-05T00:30:00Z', $run->finishedAt?->format('Y-m-d\TH:i:s\Z'));
    }

    public function testTheFarmsOwnExportedLinesAreSkipped(): void
    {
        $this->installFixtures();
        $line = Exporter::line(self::decode(self::fixtureLines()[7]), 'attic-laptop', 81234);
        file_put_contents("{$this->repo}/tools/bot-runs/runs.jsonl", $line . "\n", FILE_APPEND);

        $report = $this->importer()->import($this->project);

        self::assertSame([12, 11, 1], [$report->lines, $report->imported, $report->fromFarm]);
    }

    public function testALineSeenTwiceInTheLogIsStoredOnce(): void
    {
        $this->installFixtures();
        $first = self::fixtureLines()[0];
        file_put_contents("{$this->repo}/tools/bot-runs/runs.jsonl", $first . "\n", FILE_APPEND);

        $report = $this->importer()->import($this->project);

        self::assertSame([11, 1], [$report->imported, $report->repeated]);
    }

    public function testALongLogIsNotHeldInMemory(): void
    {
        $this->installFixtures();
        $file = "{$this->project->repoPath}/tools/bot-runs/runs.jsonl";
        $line = self::fixtureLines()[0] . "\n";
        file_put_contents($file, str_repeat($line, 5000));
        $size = strlen($line) * 5000;
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();

        $report = $this->importer()->import($this->project);

        self::assertSame([5000, 1], [$report->lines, $report->imported]);
        self::assertLessThan($size / 2, memory_get_peak_usage() - $before);
    }

    public function testTheLinesOfOneGameAreAllKept(): void
    {
        // A branched game logs the climb and each branch; two can fall in the same second
        $entry = self::decode(self::fixtureLines()[8]);
        $second = ['moves' => 99, 'branch' => ['round' => 8, 'index' => 2]] + $entry;
        $this->write($this->repo, ['tools/bot-runs/runs.jsonl' => Exporter::line($entry, null, null) . "\n" . Exporter::line($second, null, null) . "\n"]);

        $report = $this->importer()->import($this->project);

        self::assertSame([2, 0], [$report->imported, $report->repeated]);
        $run = (new Runs($this->store))->get('nemesis/20261203-121530@ba2180fb84') ?? throw new \LogicException('no run');
        self::assertSame(['1151', 2], [$run->seeds, $run->total]);
    }

    /** @param list<mixed> $data */
    #[\PHPUnit\Framework\Attributes\TestWith(['"players":1,"opponent":1022', 'New Era, 1p against Mutants, seed 7', [1012, 1, 7, 1022]])]
    #[\PHPUnit\Framework\Attributes\TestWith(['"players":3,"opponent":null', 'New Era, 3p, seed 7', [1012, 3, 7, null]])]
    #[\PHPUnit\Framework\Attributes\TestWith(['"players":3', 'New Era, 3p, seed 7', [1012, 3, 7, null]])]
    #[\PHPUnit\Framework\Attributes\TestWith(['"players":1,"opponent":1099', 'New Era, 1p against 1099, seed 7', [1012, 1, 7, 1099]])]
    public function testANameHasLabelsAndOptionalParts(string $fields, string $name, array $data): void
    {
        $this->installFixtures();
        $this->store->execute('DELETE FROM projects');
        $project = $this->register(['import' => [
            'name' => '{option}, {players}p[ against {opponent}], seed {seed}',
            'data' => ['option', 'players', 'seed', 'opponent'],
            'labels' => ['option' => ['1012' => 'New Era'], 'opponent' => ['1022' => 'Mutants']],
        ]]);
        file_put_contents("{$this->repo}/tools/bot-runs/runs.jsonl", '{"time":"2026-12-19T14:10:36+00:00","run":"r","code":"b95bc6b3b5","option":1012,' . $fields . ',"seed":7,"result":"pass"}' . "\n");

        $report = $this->importer()->import($project);

        self::assertSame([1, []], [$report->imported, $report->skipped]);
        $jobs = new Jobs($this->store);
        $job = $jobs->get($jobs->idsInState('nemesis/r@b95bc6b3b5', JobState::Done)[0]) ?? throw new \LogicException('no job');
        self::assertSame([$name, $data], [$job->name, $job->data]);
    }

    /**
     * Robinson's: 1 character goes without saying, as in the older lines that don't have the field.
     *
     * @param list<mixed> $data
     */
    #[\PHPUnit\Framework\Attributes\TestWith(['"players":1,"characters":2', 'scenario 7, 1p×2, seed 5', [7, 1, 5, 2]])]
    #[\PHPUnit\Framework\Attributes\TestWith(['"players":1,"characters":1', 'scenario 7, 1p, seed 5', [7, 1, 5, 1]])]
    #[\PHPUnit\Framework\Attributes\TestWith(['"players":4', 'scenario 7, 4p, seed 5', [7, 4, 5, null]])]
    public function testAnEmptyLabelLeavesTheValueUnnamed(string $fields, string $name, array $data): void
    {
        $this->installFixtures();
        $this->store->execute('DELETE FROM projects');
        $project = $this->register(['import' => [
            'name' => 'scenario {scenario}, {players}p[{characters}], seed {seed}',
            'data' => ['scenario', 'players', 'seed', 'characters'],
            'labels' => ['characters' => ['1' => '', '2' => '×2']],
        ]]);
        file_put_contents("{$this->repo}/tools/bot-runs/runs.jsonl", '{"time":"2026-12-19T14:10:36+00:00","run":"r","code":"b95bc6b3b5","scenario":7,' . $fields . ',"seed":5,"result":"pass"}' . "\n");

        $report = $this->importer()->import($project);

        self::assertSame([1, []], [$report->imported, $report->skipped]);
        $jobs = new Jobs($this->store);
        $job = $jobs->get($jobs->idsInState('nemesis/r@b95bc6b3b5', JobState::Done)[0]) ?? throw new \LogicException('no job');
        self::assertSame([$name, $data], [$job->name, $job->data]);
    }

    public function testLinesThatCantBeReadAreReportedWithTheirNumbers(): void
    {
        $good = self::fixtureLines()[1];
        $entry = self::decode($good);
        $bad = [
            'not json at all',
            '[1,2]',
            Exporter::line(['seed' => 'x'] + $entry, null, null),
            Exporter::line(['result' => 'maybe'] + $entry, null, null),
            Exporter::line(['code' => 'HEAD'] + $entry, null, null),
            Exporter::line(['time' => 'yesterday'] + $entry, null, null),
            Exporter::line(['players' => null] + $entry, null, null),
            Exporter::line(['time' => '2026-13-45T00:00:00+00:00'] + $entry, null, null),
        ];
        $this->write($this->repo, ['tools/bot-runs/runs.jsonl' => $good . "\n\n" . implode("\n", $bad) . "\n"]);

        $report = $this->importer()->import($this->project);

        self::assertSame([9, 1, 8], [$report->lines, $report->imported, $report->skippedTotal]);
        self::assertCount(8, $report->skipped);
        self::assertStringStartsWith('line 2: Cannot decode a runs.jsonl line as JSON', $report->skipped[0]);
        self::assertSame('line 3: not a JSON object', $report->skipped[1]);
        self::assertSame('line 4: "seed" is not a whole number', $report->skipped[2]);
        self::assertSame('line 5: "result" is neither "pass" nor "fail"', $report->skipped[3]);
        self::assertSame('line 6: "code" is not a commit with an optional +hash', $report->skipped[4]);
        self::assertSame('line 7: "time" is not an ISO-8601 time', $report->skipped[5]);
        self::assertSame('line 8: "players" is missing, needed to name the game', $report->skipped[6]);
        self::assertSame('line 9: "time" is not a real time', $report->skipped[7]);
    }

    public function testOnlyTheFirstFewUnreadableLinesAreNamed(): void
    {
        $this->write($this->repo, ['tools/bot-runs/runs.jsonl' => str_repeat("nope\n", Importer::EXAMPLES + 5)]);

        $report = $this->importer()->import($this->project);

        self::assertSame([Importer::EXAMPLES + 5, Importer::EXAMPLES], [$report->skippedTotal, count($report->skipped)]);
    }

    public function testAFailureFilePathOutsideTheRepoIsNotRead(): void
    {
        $this->write($this->dir, ['secret.txt' => 'secret']);
        $entry = self::decode(self::fixtureLines()[0]);
        $entry['file'] = '../secret.txt';
        $this->write($this->repo, ['tools/bot-runs/runs.jsonl' => Exporter::line($entry, null, null) . "\n"]);

        $report = $this->importer()->import($this->project);

        self::assertSame(1, $report->missingTexts);
        $failure = (new Failures($this->store))->get(1) ?? throw new \LogicException('no failure');
        self::assertStringNotContainsString('secret', $failure->text);
    }

    public function testImportedSeedsAreNotPickedAgainByNewSeeds(): void
    {
        $this->installFixtures();
        $this->importer()->import($this->project);

        self::assertSame([1, 8, 16, 100, 1150, 1151, 5001, 5002], (new Jobs($this->store))->playedSeeds($this->project->id));
    }

    public function testTheReportReadsAsData(): void
    {
        $this->installFixtures();

        $data = $this->importer()->import($this->project)->toArray();

        self::assertSame([11, 11, 0, 0, 6, 4, 8, 0, []], [
            $data['lines'], $data['imported'], $data['repeated'], $data['from_farm'], $data['failures'], $data['missing_failure_texts'],
            $data['runs'], $data['skipped'], $data['skipped_examples'],
        ]);
    }

    public function testThereIsNothingToImportWithoutALog(): void
    {
        $this->expectException(ImportError::class);
        $this->expectExceptionMessage("nemesis: nothing to import, {$this->repo}/tools/bot-runs/runs.jsonl doesn't exist");

        $this->importer()->import($this->project);
    }

    public function testAProjectWithNoExportDirHasNoLogToImport(): void
    {
        $this->store->execute('DELETE FROM projects');
        $project = $this->register(['export_dir' => null]);

        $this->expectException(ImportError::class);
        $this->expectExceptionMessage('nemesis: botfarm.json has no results.export_dir');

        $this->importer()->import($project);
    }

    public function testAProjectThatSaysNothingAboutNamesCantBeImported(): void
    {
        $this->store->execute('DELETE FROM projects');
        $project = $this->register(['import' => null]);

        $this->expectException(ImportError::class);
        $this->expectExceptionMessage('nemesis: botfarm.json has no results.import');

        $this->importer()->import($project);
    }

    public function testAnOldProjectRowWithNoResultsSectionIsHandled(): void
    {
        $project = new \Botfarm\Server\Store\Record\Project(1, 'old', null, $this->repo, ['name' => 'old'], $this->clock->now());

        $this->expectException(ImportError::class);
        $this->expectExceptionMessage('old: botfarm.json has no results.export_dir');

        $this->importer()->import($project);
    }

    /** @return array<string, int> */
    private function counts(): array
    {
        $counts = [];
        foreach (['runs', 'jobs', 'results', 'failures', 'codes'] as $table) {
            $counts[$table] = (int) $this->store->value("SELECT COUNT(*) FROM {$table}");
        }

        return $counts;
    }
}
