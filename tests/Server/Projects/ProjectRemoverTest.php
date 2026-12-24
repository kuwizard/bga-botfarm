<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Projects;

use Botfarm\Common\Protocol\ErrorKind;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Cli\Farm;
use Botfarm\Server\Export\Exporter;
use Botfarm\Server\Projects\ProjectError;
use Botfarm\Server\Projects\ProjectRemover;
use Botfarm\Server\Service\Ticker;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\ClusterNotes;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Commands;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\LinkKind;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\NoteAuthor;
use Botfarm\Server\Store\Record\ClusterLink;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\RunStatus;
use Botfarm\Tests\Server\Store\StoreTestCase;

final class ProjectRemoverTest extends StoreTestCase
{
    /** Every table with a project's rows in it. */
    private const array TABLES = ['projects', 'codes', 'runs', 'jobs', 'results', 'duplicates', 'job_errors', 'failures', 'clusters', 'signatures', 'cluster_notes'];

    private string $dir;
    private BundleStore $bundles;
    private int $player;
    private int $bystander;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/botfarm-remove-' . bin2hex(random_bytes(4));
        $this->bundles = new BundleStore($this->dir);
        (new Meta($this->store))->set(Ticker::STARTED_KEY, '2026-12-05T11:00:00Z');
        $this->player = $this->client('attic');
        $this->bystander = $this->client('cellar');
        $this->online($this->player);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function online(int $client): void
    {
        (new Clients($this->store))->recordHeartbeat($client, $this->clock->now(), [], '1');
    }

    /**
     * A finished run with a row in every table; returns its cluster's id. The vendor tarball is the project's own.
     */
    private function history(string $name, string $vendor): int
    {
        $now = $this->clock->now();
        $runId = $this->newRun($name);
        $project = $this->number('SELECT id FROM projects WHERE name = ?', $name);
        $code = $this->number('SELECT id FROM codes WHERE project_id = ?', $project);
        $codes = new Codes($this->store);
        $codes->addVendor($vendor, str_repeat('c', 64), 1, $now);
        $codes->setBundle($code, str_repeat('d', 64), 1, $vendor);
        foreach ([$this->bundles->srcPath($name, '0123456789'), $this->bundles->vendorPath($vendor)] as $file) {
            $this->bundles->prepare($file);
            file_put_contents($file, 'tar');
        }
        (new Jobs($this->store))->insertMany($runId, [['name' => 'a', 'data' => [1], 'seed' => 1], ['name' => 'b', 'data' => [2], 'seed' => 2]]);
        $job = $this->number('SELECT MIN(id) FROM jobs WHERE run_id = ?', $runId);

        $clusters = new Clusters($this->store);
        $cluster = $clusters->add($project, 'sig', 'title');
        $merged = $clusters->add($project, 'old', 'old title');
        $clusters->setSignature($project, 'sig', $cluster);
        $clusters->setSignature($project, 'old', $merged);
        $clusters->merge($merged, $cluster);
        (new ClusterNotes($this->store))->add($cluster, NoteAuthor::Claude, 'a note', $now);
        $failures = new Failures($this->store);
        $failure = $failures->add($project, $job, $code, 1, 'a', [], null, null, null, null, null, null, 'sig', 'text', [], 'farm', $now);
        $failures->setCluster($failure, $cluster);
        $results = new Results($this->store);
        $results->add($job, $this->player, ResultStatus::Fail, null, $now, failureId: $failure);
        $results->addDuplicate($job, $this->player, ResultStatus::Pass, null, true, $now);
        $results->addError($job, $this->player, 1, ErrorKind::Crash, 'boom', $now);
        (new Runs($this->store))->setStatus($runId, RunStatus::Done);
        (new Meta($this->store))->set(Exporter::STATE_KEY . $name, 'missing');

        return $cluster;
    }

    private function number(string $sql, int|string $param): int
    {
        $value = $this->store->value($sql, [$param]);

        return is_int($value) ? $value : throw new \LogicException("No number from {$sql}");
    }

    /** @return array<string, list<array<string, mixed>>> */
    private function rows(): array
    {
        $rows = [];
        foreach (self::TABLES as $table) {
            $rows[$table] = $this->store->all("SELECT * FROM {$table}");
        }

        return $rows;
    }

    private function remover(): ProjectRemover
    {
        return new ProjectRemover($this->store, $this->clock, $this->bundles);
    }

    public function testRemovesTheProjectsRowsAndFilesAndNothingOfTheOthers(): void
    {
        $this->history('robinson', str_repeat('1', 40));
        $before = $this->rows();
        foreach ($before as $table => $rows) {
            self::assertNotSame([], $rows, "the fixture has a row in {$table}");
        }
        $this->history('trial', str_repeat('2', 40));

        $removal = $this->remover()->remove('trial');

        self::assertSame([1, 2, 1, 1, 1, 1, ['attic']], [
            $removal->runs, $removal->games, $removal->failures, $removal->clusters, $removal->notes, $removal->unexported, $removal->clients,
        ]);
        self::assertSame($before, $this->rows());
        self::assertSame([], $this->store->all('PRAGMA foreign_key_check'));
        self::assertDirectoryDoesNotExist("{$this->dir}/trial");
        self::assertFileDoesNotExist($this->bundles->vendorPath(str_repeat('2', 40)));
        self::assertFileExists($this->bundles->srcPath('robinson', '0123456789'));
        self::assertFileExists($this->bundles->vendorPath(str_repeat('1', 40)));
        self::assertSame([Exporter::STATE_KEY . 'robinson'], array_keys((new Meta($this->store))->withPrefix(Exporter::STATE_KEY)));
        self::assertSame(
            'Project trial was removed, with 1 runs and 1 clusters',
            $this->store->value("SELECT text FROM events WHERE kind = 'project_removed'"),
        );
    }

    public function testTheClientsThatPlayedItDeleteItsCode(): void
    {
        $this->history('trial', str_repeat('2', 40));

        $this->remover()->remove('trial');

        $commands = new Commands($this->store);
        $sent = $commands->recent($this->player, 5);
        self::assertCount(1, $sent);
        self::assertSame(['purge_workspace', ['project' => 'trial']], [$sent[0]->kind, $sent[0]->args]);
        self::assertSame([], $commands->recent($this->bystander, 5));
    }

    public function testItGoesFromTheClientsSettingsAndFromOtherClustersLinks(): void
    {
        $kept = $this->history('robinson', str_repeat('1', 40));
        $gone = $this->history('trial', str_repeat('2', 40));
        $clusters = new Clusters($this->store);
        $bug = new ClusterLink(LinkKind::Bug, (string) $gone);
        $clusters->setLinks($kept, [new ClusterLink(LinkKind::Cluster, (string) $gone), $bug]);
        $clients = new Clients($this->store);
        $clients->setSettings($this->bystander, ['paused' => true, 'projects' => ['trial', 'robinson']]);

        $this->remover()->remove('trial');

        self::assertEquals([$bug], $clusters->get($kept)?->links);
        self::assertEquals(['paused' => true, 'projects' => ['robinson']], $clients->get($this->bystander)?->settings);
    }

    public function testAnUnfinishedRunStopsIt(): void
    {
        $this->history('trial', str_repeat('2', 40));
        foreach ([RunStatus::Queued, RunStatus::Running, RunStatus::Paused, RunStatus::Stopping] as $status) {
            (new Runs($this->store))->setStatus('trial/20261205-120000', $status);
            $this->assertRefused('Run trial/20261205-120000 is not finished; stop it first with `farm stop trial/20261205-120000`');
        }
    }

    public function testAClientThatPlayedItMustBeOnlineOrRetired(): void
    {
        $this->history('trial', str_repeat('2', 40));
        $this->clock->advance(20); // lagging already counts as away

        $this->assertRefused('Not online: attic. It played trial and may still hold results of it. Turn it on (the server must run too), or retire it');

        $this->store->execute('UPDATE clients SET retired_at = ? WHERE id = ?', ['2026-12-05T12:00:10Z', $this->player]);
        self::assertSame([], $this->remover()->remove('trial')->clients);
    }

    private function assertRefused(string $message): void
    {
        $before = $this->rows();
        try {
            $this->remover()->remove('trial');
            self::fail('It was removed');
        } catch (ProjectError $e) {
            self::assertSame($message, $e->getMessage());
        }
        self::assertSame($before, $this->rows());
        self::assertFileExists($this->bundles->srcPath('trial', '0123456789'));
        self::assertSame([], (new Commands($this->store))->recent($this->player, 5));
    }

    public function testDeletingAFailureUsesTheIndex(): void
    {
        $plan = $this->store->all('EXPLAIN QUERY PLAN SELECT 1 FROM results WHERE failure_id = 1');

        self::assertStringContainsString('results_failure', implode(' ', array_map(static fn(array $r): string => is_string($r['detail']) ? $r['detail'] : '', $plan)));
    }

    /** @return array{int, string, string} exit code, stdout, stderr */
    private function farm(string ...$args): array
    {
        [$out, $err] = [fopen('php://memory', 'w+'), fopen('php://memory', 'w+')];
        if ($out === false || $err === false) {
            throw new \RuntimeException('php://memory');
        }
        $code = (new Farm($this->store, $this->clock, ['BOTFARM_HOME' => $this->dir], $out, $err, bundleStore: $this->bundles))->run(array_values($args));

        return [$code, (string) stream_get_contents($out, offset: 0), (string) stream_get_contents($err, offset: 0)];
    }

    public function testTheCommandOnlyTellsWithoutYes(): void
    {
        $this->history('trial', str_repeat('2', 40));
        $before = $this->rows();

        self::assertSame([0, <<<'TXT'
            This would remove trial: 1 runs with 2 games, 1 failures in 1 clusters, 1 notes
              1 results are not in the repo's runs.jsonl yet (`farm export`)
              Its code would be deleted on attic
              Not touched: /Users/p/BGA/trial
            It can't be undone. To do it: farm project remove trial --yes

            TXT, ''], $this->farm('project', 'remove', 'trial'));
        self::assertSame($before, $this->rows());
    }

    public function testTheCommandWithYes(): void
    {
        $this->history('trial', str_repeat('2', 40));

        self::assertSame([0, <<<'TXT'
            Removed trial: 1 runs with 2 games, 1 failures in 1 clusters, 1 notes
              1 results were not in the repo's runs.jsonl
              Its code is being deleted on attic
              Not touched: /Users/p/BGA/trial

            TXT, ''], $this->farm('project', 'remove', 'trial', '--yes'));
        [$code, , $err] = $this->farm('project', 'remove', 'trial', '--yes');
        self::assertSame([1, "farm: No project named \"trial\" (none registered; `farm project add <path>`)\n"], [$code, $err]);
    }

    public function testTheCommandAsJson(): void
    {
        $this->project('trial');

        self::assertSame(
            [0, '{"project":"trial","removed":true,"runs":0,"games":0,"failures":0,"clusters":0,"notes":0,"unexported":0,"clients":[]}' . "\n", ''],
            $this->farm('project', 'remove', 'trial', '--yes', '--json'),
        );
    }
}
