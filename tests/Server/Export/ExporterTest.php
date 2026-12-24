<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Export;

use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Server\Export\Exporter;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Results;
use PHPUnit\Framework\Attributes\DataProvider;

final class ExporterTest extends ExportTestCase
{
    /** @return iterable<string, array{string}> */
    public static function realLines(): iterable
    {
        foreach (self::fixtureLines() as $i => $line) {
            $entry = json_decode($line, true);
            yield "line {$i} ({$entry['result']}, run " . ($entry['run'] ?? 'none') . ')' => [$line];
        }
    }

    #[DataProvider('realLines')]
    public function testALineIsByteIdenticalToWhatTheKitWrote(string $real): void
    {
        self::assertSame($real, Exporter::line(self::decode($real), null, null));
    }

    #[DataProvider('realLines')]
    public function testTheClientAndTheJobComeAfterTheEntry(string $real): void
    {
        self::assertSame(substr($real, 0, -1) . ',"client":"attic-laptop","job":81234}', Exporter::line(self::decode($real), 'attic-laptop', 81234));
    }

    public function testABranchedGamesEarlierLinesComeOutBeforeItsLastAsLinesOfTheirOwn(): void
    {
        $lines = self::fixtureLines();
        [$first, $second, $last] = [self::decode($lines[7]), self::decode($lines[8]), self::decode($lines[9])];

        self::assertSame(
            [
                Exporter::line($first, 'attic-laptop', 5) . "\n",
                Exporter::line($second, 'attic-laptop', 5) . "\n",
                Exporter::line($last, 'attic-laptop', 5) . "\n",
            ],
            Exporter::lines([...$last, 'branches' => [$first, $second, 'junk']], 'attic-laptop', 5),
        );
        self::assertSame([Exporter::line($last, null, null) . "\n"], Exporter::lines([...$last, 'branches' => 'junk'], null, null));
        self::assertStringNotContainsString('branches', Exporter::line([...$last, 'branches' => [$first]], null, null));
    }

    public function testABranchedResultIsExportedAsAllItsLines(): void
    {
        $lines = self::fixtureLines();
        [$first, $last] = [self::decode($lines[7]), self::decode($lines[8])];
        $job = $this->played('nemesis/20261203-121530', [...$last, 'branches' => [$first]], $this->enrolled('attic-laptop'));

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertSame(2, $report->lines);
        self::assertSame(
            Exporter::line($first, 'attic-laptop', $job) . "\n" . Exporter::line($last, 'attic-laptop', $job) . "\n",
            $this->exportedLines(),
        );
    }

    public function testResultsAreAppendedWithTheirClientAndJobAndMarkedExported(): void
    {
        $lines = self::fixtureLines();
        $laptop = $this->enrolled('attic-laptop');
        $pass = $this->played('nemesis/20261203-121530', self::decode($lines[7]), $laptop);
        $branch = $this->played('nemesis/20261203-121530', self::decode($lines[8]), $laptop);
        $this->write($this->repo, ['tools/bot-runs/runs.jsonl' => "{\"already\":\"there\"}\n"]);

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertSame([2, 0, [], []], [$report->lines, $report->failureFiles, $report->waiting, $report->errors]);
        self::assertSame(
            "{\"already\":\"there\"}\n" . Exporter::line(self::decode($lines[7]), 'attic-laptop', $pass) . "\n" . Exporter::line(self::decode($lines[8]), 'attic-laptop', $branch) . "\n",
            $this->exportedLines(),
        );
        self::assertSame($this->clock->now()->getTimestamp(), (new Results($this->store))->get($pass)?->exportedAt?->getTimestamp());
    }

    public function testASecondCallExportsNothingMore(): void
    {
        $this->played('nemesis/20261203-121530', self::decode(self::fixtureLines()[7]), $this->enrolled('attic-laptop'));
        $exporter = new Exporter($this->store, $this->clock);
        $exporter->pending();
        $before = $this->exportedLines();

        self::assertSame(0, $exporter->pending()->lines);
        self::assertSame($before, $this->exportedLines());
    }

    public function testAFailureTextGoesToTheFileTheEntryNames(): void
    {
        $entry = self::decode(self::fixtureLines()[4]);
        $this->played('nemesis/20261117-111024', $entry, $this->enrolled('attic-laptop'), "the whole text\nof the failure\n");

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertSame([1, 1], [$report->lines, $report->failureFiles]);
        self::assertSame("the whole text\nof the failure\n", file_get_contents("{$this->repo}/tools/bot-runs/failures/5p-coop-seed8-90afa1ff3a+22d8e3a3.txt"));
    }

    public function testAFailureFilePathOutsideTheRepoIsNotWritten(): void
    {
        $entry = self::decode(self::fixtureLines()[4]);
        $entry['file'] = '../outside.txt';
        $this->played('nemesis/20261117-111024', $entry, $this->enrolled('attic-laptop'), 'text');

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertSame([1, 0], [$report->lines, $report->failureFiles]);
        self::assertFileDoesNotExist("{$this->dir}/outside.txt");
        self::assertStringContainsString('"file":"../outside.txt"', $this->exportedLines());
    }

    public function testAFailureWithNoFileInItsEntryWritesNoFile(): void
    {
        $entry = self::decode(self::fixtureLines()[4]);
        $entry['file'] = null;
        $this->played('nemesis/20261117-111024', $entry, $this->enrolled('attic-laptop'), 'text');

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertSame([1, 0], [$report->lines, $report->failureFiles]);
    }

    /** @return iterable<string, array{mixed, ?string}> */
    public static function paths(): iterable
    {
        yield 'as the kit writes it' => ['tools/bot-runs/failures/5p-coop-seed8-90afa1ff3a+22d8e3a3.txt', 'tools/bot-runs/failures/5p-coop-seed8-90afa1ff3a+22d8e3a3.txt'];
        yield 'of a Robinson game with 4 characters' => ['tools/bot-runs/failures/s1-1p×4-seed3-d54b1ade82+14f82a36.txt', 'tools/bot-runs/failures/s1-1p×4-seed3-d54b1ade82+14f82a36.txt'];
        yield 'not UTF-8' => ["tools/\xD7.txt", null];
        yield 'null' => [null, null];
        yield 'a number' => [5, null];
        yield 'absolute' => ['/etc/passwd', null];
        yield 'up' => ['tools/../../x', null];
        yield 'a space' => ['tools/a b.txt', null];
        yield 'empty' => ['', null];
        yield 'a trailing slash' => ['tools/', null];
    }

    #[DataProvider('paths')]
    public function testSafePath(mixed $path, ?string $expected): void
    {
        self::assertSame($expected, Exporter::safePath($path));
    }

    public function testAResultWithNoEntryIsMarkedExportedWithoutALine(): void
    {
        $jobId = $this->played('nemesis/20261203-121530', ['seed' => 1], $this->enrolled('attic-laptop'));
        $this->store->execute('UPDATE results SET entry = NULL WHERE job_id = ?', [$jobId]);

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertSame(0, $report->lines);
        self::assertSame('', $this->exportedLines());
        self::assertNotNull((new Results($this->store))->get($jobId)?->exportedAt);
    }

    public function testAClientThatIsGoneIsNamedByItsId(): void
    {
        $this->played('nemesis/20261203-121530', self::decode(self::fixtureLines()[7]), 99);

        (new Exporter($this->store, $this->clock))->pending();

        self::assertStringContainsString('"client":"client-99"', $this->exportedLines());
    }

    public function testABacklogLargerThanOneChunkIsExportedInOneCall(): void
    {
        $client = $this->enrolled('attic-laptop');
        $entry = self::decode(self::fixtureLines()[7]);
        $count = Exporter::CHUNK + 1;
        for ($seed = 1; $seed <= $count; $seed++) {
            $this->played('nemesis/20261203-121530', ['seed' => $seed] + $entry, $client);
        }

        self::assertSame($count, (new Exporter($this->store, $this->clock))->pending()->lines);
        self::assertCount($count, explode("\n", trim($this->exportedLines())));
    }

    public function testAProjectWithNoExportDirIsLeftAlone(): void
    {
        $this->store->execute('DELETE FROM projects');
        $this->project = $this->register(['export_dir' => null]);
        $jobId = $this->played('nemesis/20261203-121530', self::decode(self::fixtureLines()[7]), $this->enrolled('attic-laptop'));

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertSame(0, $report->lines);
        self::assertNull((new Results($this->store))->get($jobId)?->exportedAt);
        self::assertSame([], (new Events($this->store))->recent(10));
    }

    public function testAMissingRepoMakesItsResultsWaitAndSaysSoOnce(): void
    {
        $this->store->execute('DELETE FROM projects');
        $this->project = $this->register([], "{$this->dir}/not-mounted");
        $jobId = $this->played('nemesis/20261203-121530', self::decode(self::fixtureLines()[7]), $this->enrolled('attic-laptop'));
        $exporter = new Exporter($this->store, $this->clock);

        $first = $exporter->pending();
        $exporter->pending();

        self::assertSame(['nemesis'], $first->waiting);
        self::assertNull((new Results($this->store))->get($jobId)?->exportedAt);
        $events = (new Events($this->store))->recent(10);
        self::assertCount(1, $events);
        self::assertSame([EventLevel::Warn, 'export_waiting'], [$events[0]->level, $events[0]->kind]);
        self::assertStringContainsString('not-mounted is missing', $events[0]->text);

        // The repo comes back: the results go out, and an event says so once
        mkdir("{$this->dir}/not-mounted");
        self::assertSame(1, $exporter->pending()->lines);
        self::assertSame(0, $exporter->pending()->lines);
        self::assertSame(['export_ok', 'export_waiting'], array_map(static fn($e): string => $e->kind, (new Events($this->store))->recent(10)));
    }

    public function testATroubleWritingIsReportedOnceAndRetried(): void
    {
        // `tools` is a file, so tools/bot-runs can't be made
        $this->write($this->repo, ['tools' => 'not a directory']);
        $jobId = $this->played('nemesis/20261203-121530', self::decode(self::fixtureLines()[7]), $this->enrolled('attic-laptop'));
        $exporter = new Exporter($this->store, $this->clock);

        $first = $exporter->pending();
        $exporter->pending();

        self::assertSame(['nemesis'], array_keys($first->errors));
        self::assertStringContainsString('Cannot create', $first->errors['nemesis']);
        self::assertNull((new Results($this->store))->get($jobId)?->exportedAt);
        $events = (new Events($this->store))->recent(10);
        self::assertCount(1, $events);
        self::assertSame([EventLevel::Error, 'export_failed'], [$events[0]->level, $events[0]->kind]);

        // Fixed: the same result goes out
        unlink("{$this->repo}/tools");
        self::assertSame(1, $exporter->pending()->lines);
    }

    public function testALogThatCantBeAppendedToIsReportedAndRetried(): void
    {
        $this->write($this->repo, ['tools/bot-runs/runs.jsonl/keep' => 'runs.jsonl is a directory here']);
        $jobId = $this->played('nemesis/20261203-121530', self::decode(self::fixtureLines()[7]), $this->enrolled('attic-laptop'));

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertStringContainsString('Cannot append to', $report->errors['nemesis'] ?? '');
        self::assertNull((new Results($this->store))->get($jobId)?->exportedAt);
    }

    public function testAFailureFileThatCantBeWrittenIsReportedAndRetried(): void
    {
        $this->write($this->repo, ['tools/bot-runs/failures/5p-coop-seed8-90afa1ff3a+22d8e3a3.txt/keep' => 'a directory']);
        $this->played('nemesis/20261117-111024', self::decode(self::fixtureLines()[4]), $this->enrolled('attic-laptop'), 'text');

        $report = (new Exporter($this->store, $this->clock))->pending();

        self::assertStringContainsString('Cannot write', $report->errors['nemesis'] ?? '');
        self::assertSame('', $this->exportedLines(), 'no line without its failure text');
    }

    public function testTheReportReadsAsData(): void
    {
        self::assertSame(
            ['lines' => 2, 'failure_files' => 1, 'waiting' => ['a'], 'errors' => ['b' => 'why']],
            (new \Botfarm\Server\Export\ExportReport(2, 1, ['a'], ['b' => 'why']))->toArray(),
        );
    }
}
