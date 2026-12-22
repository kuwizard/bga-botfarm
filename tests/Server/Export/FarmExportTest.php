<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Export;

use Botfarm\Common\Json;
use Botfarm\Server\Cli\Farm;

/** `farm export` and `farm import <project>`. */
final class FarmExportTest extends ExportTestCase
{
    /** @return resource */
    private static function memory()
    {
        $stream = fopen('php://memory', 'w+');

        return $stream !== false ? $stream : throw new \RuntimeException('php://memory');
    }

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function farm(array $args): array
    {
        $out = self::memory();
        $err = self::memory();
        $code = (new Farm($this->store, $this->clock, [], $out, $err))->run($args);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    public function testImportSaysWhatItDid(): void
    {
        $this->installFixtures();

        [$code, $out, $err] = $this->farm(['import', 'nemesis']);

        self::assertSame([0, ''], [$code, $err]);
        self::assertSame(
            "nemesis: read 11 lines into 8 runs\n"
            . "  11 games imported (6 failures, 4 without their file)\n"
            . "  0 already there, 0 exported by the farm itself, 0 unreadable\n",
            $out,
        );
    }

    public function testImportNamesTheLinesItCouldNotRead(): void
    {
        $this->write($this->repo, ['tools/bot-runs/runs.jsonl' => "garbage\n"]);

        [, $out] = $this->farm(['import', 'nemesis']);

        self::assertStringContainsString("1 unreadable\n    line 1: Cannot decode a runs.jsonl line as JSON", $out);
    }

    public function testImportAsJson(): void
    {
        $this->installFixtures();

        [$code, $out] = $this->farm(['import', 'nemesis', '--json']);

        self::assertSame(0, $code);
        $data = Json::decodeObject($out, 'import output');
        self::assertSame([11, 11, 8], [$data['lines'], $data['imported'], $data['runs']]);
    }

    public function testImportProblemsExitWithOneAndTheMessage(): void
    {
        [$code, $out, $err] = $this->farm(['import', 'nemesis']);

        self::assertSame([1, ''], [$code, $out]);
        self::assertStringContainsString("nemesis: nothing to import, {$this->repo}/tools/bot-runs/runs.jsonl doesn't exist", $err);
    }

    public function testImportNeedsAProjectThatExists(): void
    {
        [$code, , $err] = $this->farm(['import', 'nobody']);

        self::assertSame(1, $code);
        self::assertStringContainsString('nobody', $err);
    }

    public function testImportNeedsAProjectName(): void
    {
        foreach ([['import'], ['import', '--json']] as $args) {
            [$code, , $err] = $this->farm($args);
            self::assertSame(2, $code);
            self::assertStringContainsString('import needs a project', $err);
        }
    }

    public function testExportWritesWhatIsWaiting(): void
    {
        $this->played('nemesis/20261203-121530', self::decode(self::fixtureLines()[7]), $this->enrolled('attic-laptop'));

        [$code, $out, $err] = $this->farm(['export']);

        self::assertSame([0, "Exported 1 results, 0 failure files\n", ''], [$code, $out, $err]);
        self::assertStringContainsString('"client":"attic-laptop"', $this->exportedLines());
    }

    public function testExportAsJson(): void
    {
        [$code, $out] = $this->farm(['export', '--json']);

        self::assertSame(0, $code);
        self::assertSame(['lines' => 0, 'failure_files' => 0, 'waiting' => [], 'errors' => []], Json::decodeObject($out, 'export output'));
    }

    public function testExportSaysWhoWaitsAndExitsOneOnAFailure(): void
    {
        $this->store->execute('DELETE FROM projects');
        $this->project = $this->register([], "{$this->dir}/not-mounted");
        [$code, $out] = $this->farm(['export']);
        self::assertSame(0, $code);
        self::assertStringContainsString("  nemesis: its repo is missing; the results wait\n", $out);

        $this->store->execute('DELETE FROM events');
        $this->store->execute('DELETE FROM projects');
        $this->project = $this->register();
        $this->write($this->repo, ['tools' => 'a file']);
        $this->played('nemesis/20261203-121530', self::decode(self::fixtureLines()[7]), $this->enrolled('attic-laptop'));

        [$code, $out] = $this->farm(['export']);

        self::assertSame(1, $code);
        self::assertStringContainsString('  nemesis: failed: Cannot create', $out);
    }

    public function testRecluster(): void
    {
        $this->installFixtures();
        $this->farm(['import', 'nemesis']);
        $this->store->execute("UPDATE failures SET signature = 'old' WHERE id IN (1, 2)");
        $this->store->execute("INSERT INTO signatures (project_id, signature, cluster_id) VALUES (1, 'old', 1)");
        $this->store->execute('UPDATE failures SET cluster_id = 1 WHERE id = 2');
        $this->store->execute("DELETE FROM signatures WHERE signature <> 'old'");

        [$code, $out, $err] = $this->farm(['failures', 'recluster', 'nemesis']);

        self::assertSame([0, ''], [$code, $err]);
        self::assertStringStartsWith("nemesis: 6 failures, 2 with a new signature, 0 that had no cluster\n  New clusters: ", $out);

        [, $out] = $this->farm(['failures', 'recluster', 'nemesis', '--json']);
        self::assertSame(['failures' => 6, 'changed' => 0, 'assigned' => 0, 'created' => [], 'merged' => []], Json::decodeObject($out, 'recluster output'));
    }

    public function testReclusterNamesTheClustersItMerged(): void
    {
        $this->installFixtures();
        $this->farm(['import', 'nemesis']);
        $this->store->execute("INSERT INTO clusters (id, project_id, title) VALUES (99, 1, 'old')");
        $this->store->execute("INSERT INTO signatures (project_id, signature, cluster_id) VALUES (1, 'old', 99)");
        $this->store->execute("UPDATE failures SET signature = 'old', cluster_id = 99 WHERE id = 1");

        [, $out] = $this->farm(['failures', 'recluster', 'nemesis']);

        self::assertStringEndsWith("  Cluster 99 is empty now, merged into 1\n", $out);
    }

    public function testFailuresUsage(): void
    {
        foreach ([
            [['failures'], 'failures needs recluster'],
            [['failures', 'bogus'], 'Unknown failures command: bogus'],
            [['failures', 'recluster', '--json'], 'failures recluster needs a project'],
        ] as [$args, $message]) {
            [$code, , $err] = $this->farm($args);
            self::assertSame(2, $code);
            self::assertStringStartsWith("farm: {$message}", $err);
        }
    }
}
