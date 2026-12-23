<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Cli;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Cli\Farm;
use Botfarm\Server\Failures\TriageReport;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Tests\Server\Failures\ClusterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** `farm failures|cluster|failure` (G2). The JSON shapes are the contract of PLAN.md §4.9, so they are asserted whole. */
final class FarmTriageTest extends ClusterTestCase
{
    /**
     * @param list<string> $args
     * @return array{int, string, string} exit code, stdout, stderr
     */
    private function farm(array $args, string $stdin = ''): array
    {
        $streams = [];
        foreach ([$stdin, '', ''] as $content) {
            $stream = fopen('php://memory', 'w+');
            self::assertNotFalse($stream);
            fwrite($stream, $content);
            rewind($stream);
            $streams[] = $stream;
        }
        [$in, $out, $err] = $streams;
        $code = (new Farm($this->store, $this->clock, [], $out, $err, in: $in))->run($args);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /**
     * @param list<string> $args
     * @return array<string, mixed>
     */
    private function json(array $args, string $stdin = ''): array
    {
        [$code, $out, $err] = $this->farm([...$args, '--json'], $stdin);
        self::assertSame([0, ''], [$code, $err]);

        return Json::decodeObject($out);
    }

    /** A failure that a client played, with a long text; returns its id. */
    private function played(string $text = 'text'): int
    {
        $run = 'nemesis/20261205-120000';
        (new Runs($this->store))->create($run, $this->projectId, $this->codeId, '7', 1, $this->clock->now());
        $jobId = (new Jobs($this->store))->addDone($run, '2p, seed 7', [], 7, $this->clock->now());
        $id = $this->failures->add(
            $this->projectId, $jobId, $this->codeId, 7, '2p, seed 7', ['BOT_BRANCH' => '1'], 'validate', null, 'Validate after actPass', 'modules/php/A.php:3',
            'B2', 3, 'sig', $text, ['moves_tail' => ['actPass']], Failures::SOURCE_FARM, $this->clock->now(),
        );
        (new Results($this->store))->add($jobId, $this->client(), ResultStatus::Fail, ['seed' => 7], $this->clock->now(), 1234, failureId: $id);
        $this->clusterer->assign($id, $this->clock->now());

        return $id;
    }

    public function testTheListAsJson(): void
    {
        $old = $this->assigned('old');
        $this->clock->advance(8 * 86400);
        $this->assigned('old');
        $new = $this->assigned('new one');
        $this->clusters->merge($gone = $this->assigned('gone'), $old);
        $this->farm(['cluster', 'status', (string) $old, 'investigating']);
        $this->farm(['cluster', 'note', (string) $old, 'first']);
        $this->farm(['cluster', 'note', (string) $old, '--author', 'claude', "second\nline"]);
        $this->farm(['cluster', 'link', (string) $old, 'bug:12']);

        $list = $this->json(['failures', 'nemesis']);

        $at = '2026-12-13T12:00:00Z';
        self::assertSame(['project' => 'nemesis', 'clusters' => [
            [
                'id' => $new, 'status' => 'new', 'title' => 'LogicException: new one', 'count' => 1, 'last_7_days' => 1, 'first_seen' => $at, 'last_seen' => $at,
                'fixed_in_commit' => null, 'fixed_at' => null, 'links' => [],
                'codes' => [['code' => '0123456789', 'count' => 1, 'first_seen' => $at, 'last_seen' => $at]], 'notes' => 0, 'last_note' => null,
            ],
            [
                'id' => $old, 'status' => 'investigating', 'title' => 'LogicException: old', 'count' => 3, 'last_7_days' => 2,
                'first_seen' => '2026-12-05T12:00:00Z', 'last_seen' => $at, 'fixed_in_commit' => null, 'fixed_at' => null,
                'links' => [['kind' => 'bug', 'ref' => '12']],
                'codes' => [['code' => '0123456789', 'count' => 3, 'first_seen' => '2026-12-05T12:00:00Z', 'last_seen' => $at]],
                'notes' => 2, 'last_note' => ['id' => 2, 'cluster' => $old, 'author' => 'claude', 'at' => $at, 'body' => "second\nline"],
            ],
        ]], $list);
        self::assertNotContains($gone, array_column($this->clusters->ofProject($this->projectId), 'id'));

        [, $out] = $this->farm(['failures', 'nemesis']);
        self::assertSame(<<<TXT
               ID  STATUS          COUNT  7 DAYS  LAST SEEN             TITLE
                {$new}  new                 1       1  {$at}  LogicException: new one
                {$old}  investigating       3       2  {$at}  LogicException: old
                   claude: second

            TXT, $out);
    }

    public function testTheListIsFilteredAndSorted(): void
    {
        [$a, $b, $c, $d] = [$this->assigned('a'), $this->assigned('b'), $this->assigned('c'), $this->assigned('d')];
        $this->clock->advance(2 * 86400);
        $this->assigned('c');
        $this->store->execute("UPDATE clusters SET status = 'regressed' WHERE id = ?", [$c]);
        $this->store->execute("UPDATE clusters SET status = 'flaky' WHERE id IN (?, ?)", [$a, $b]);
        $this->assigned('b');
        $ids = fn(string ...$options): array => array_column((array) $this->json(['failures', 'nemesis', ...array_values($options)])['clusters'], 'id');

        self::assertSame([$c, $d, $b, $a], $ids());
        self::assertSame([$c, $b, $a], $ids('--status', 'regressed, flaky'));
        self::assertSame([$c, $b], $ids('--since', '1d'));
        self::assertSame([$c], $ids('--since=1d', '--status=regressed'));
        $this->store->execute('UPDATE clusters SET last_seen = NULL WHERE id = ?', [$c]);
        self::assertSame([$b], $ids('--since', '1d'), 'an empty cluster was never seen');

        self::assertSame("nemesis: no clusters like that\n", $this->farm(['failures', 'nemesis', '--status', 'wontfix'])[1]);
        $this->project('robinson');
        self::assertSame("robinson: no clusters\n", $this->farm(['failures', 'robinson'])[1]);
    }

    public function testAClusterAsJson(): void
    {
        $text = "Validate after actPass\n" . str_repeat('é', TriageReport::SAMPLE_BYTES);
        $failure = $this->played($text);
        $id = (int) $this->clusterOf($failure);
        $this->clusters->merge($other = $this->assigned('other'), $id);
        $this->store->execute("INSERT INTO cluster_notes (cluster_id, author, body, at) VALUES (?, 'pavel', 'moved', '2026-12-05T12:00:00Z')", [$other]);
        $this->store->execute("UPDATE clusters SET fixed_in_commit = 'abc', fixed_at = '2026-12-05T12:00:00Z' WHERE id = ?", [$id]);
        $this->farm(['cluster', 'link', (string) $id, 'bug:12']);

        $cluster = $this->json(['cluster', 'show', (string) $id, '--samples', '2']);

        $at = '2026-12-05T12:00:00Z';
        $signatures = $this->clusters->signaturesOf($id);
        self::assertCount(2, $signatures);
        self::assertSame([
            'id' => $id, 'project' => 'nemesis', 'status' => 'new', 'title' => 'validate B2: validate after … @ modules/php/A.php', 'count' => 2, 'last_7_days' => 2,
            'first_seen' => $at, 'last_seen' => $at, 'fixed_in_commit' => 'abc', 'fixed_at' => $at, 'merged_into' => null, 'merged_from' => [$other],
            'signatures' => $signatures, 'links' => [['kind' => 'bug', 'ref' => '12']],
            'codes' => [['code' => '0123456789', 'count' => 2, 'first_seen' => $at, 'last_seen' => $at]],
            'replays' => [],
            'notes' => [['id' => 1, 'cluster' => $other, 'author' => 'pavel', 'at' => $at, 'body' => 'moved']],
            'samples' => [
                [
                    'id' => $failure + 1, 'seed' => 7, 'name' => '2p, seed 7', 'code' => '0123456789', 'at' => $at, 'message' => 'other', 'frame' => null,
                    'check' => null, 'move' => 3, 'text' => 'text', 'truncated' => false,
                ],
                [
                    'id' => $failure, 'seed' => 7, 'name' => '2p, seed 7', 'code' => '0123456789', 'at' => $at, 'message' => 'Validate after actPass',
                    'frame' => 'modules/php/A.php:3', 'check' => 'B2', 'move' => 3,
                    'text' => mb_strcut($text, 0, TriageReport::SAMPLE_BYTES, 'UTF-8'), 'truncated' => true,
                ],
            ],
        ], $cluster);

        [, $out] = $this->farm(['cluster', 'show', (string) $id]);
        self::assertStringStartsWith(<<<TXT
            Cluster {$id} · nemesis · new
              validate B2: validate after … @ modules/php/A.php
              With clusters merged into it: {$other}
              Fixed in abc, {$at}
              Links: bug:12
              2 failures, 2 in the last 7 days; first {$at}, last {$at}
                   2 on 0123456789, last {$at}

            Note by pavel, {$at} (on cluster {$other})
            moved

            Failure 2: 2p, seed 7, code 0123456789, {$at}
            text

            TXT, $out);
        self::assertStringEndsWith("\n… the rest: farm failure show {$failure}\n", $out);
        self::assertStringContainsString("Merged into cluster {$id}, which has its failures now\n  0 failures, 0 in the last 7 days\n", $this->farm(['cluster', 'show', (string) $other])[1]);
    }

    public function testAFailureAsJson(): void
    {
        $id = $this->played("bad byte \xff\n");

        self::assertSame([
            'id' => $id, 'project' => 'nemesis', 'cluster' => $this->clusterOf($id), 'seed' => 7, 'name' => '2p, seed 7', 'code' => '0123456789',
            'run' => 'nemesis/20261205-120000', 'client' => 'attic-laptop', 'at' => '2026-12-05T12:00:00Z', 'source' => 'farm', 'duration_ms' => 1234,
            'env' => ['BOT_BRANCH' => '1'], 'kind' => 'validate', 'class' => null, 'message' => 'Validate after actPass', 'frame' => 'modules/php/A.php:3',
            'check' => 'B2', 'move' => 3, 'signature' => 'sig', 'detail' => ['moves_tail' => ['actPass']], 'text' => "bad byte ?\n",
        ], $this->json(['failure', 'show', (string) $id]));
        self::assertSame(
            "Failure {$id} · nemesis · 2p, seed 7 · cluster 1\n  code 0123456789, run nemesis/20261205-120000, client attic-laptop, 2026-12-05T12:00:00Z\n\nbad byte ?\n",
            $this->farm(['failure', 'show', (string) $id])[1],
        );

        // A second result that differed (§4.4): the job's client and time are the first one's
        $this->store->execute('UPDATE results SET failure_id = NULL');
        $again = $this->json(['failure', 'show', (string) $id]);
        self::assertSame(['nemesis/20261205-120000', null, null], [$again['run'], $again['client'], $again['duration_ms']]);

        $bare = $this->failure('imported', noCode: true);
        self::assertStringContainsString('"env":{},', $this->farm(['failure', 'show', (string) $bare, '--json'])[1]);
        self::assertStringContainsString("cluster none\n  code unknown, run unknown, client unknown", $this->farm(['failure', 'show', (string) $bare])[1]);
    }

    public function testChangesPrintTheClusterWithoutSamples(): void
    {
        [$a, $b] = [$this->assigned('a'), $this->assigned('b')];
        $keys = ['id', 'project', 'status', 'title', 'count', 'last_7_days', 'first_seen', 'last_seen', 'fixed_in_commit', 'fixed_at', 'merged_into',
            'merged_from', 'signatures', 'links', 'codes', 'replays', 'notes', 'samples'];
        $noted = $this->json(['cluster', 'note', (string) $a, '--author=claude', '-'], "- from\n- stdin\n");
        $status = $this->json(['cluster', 'status', (string) $a, 'fix-pending']);
        $linked = $this->json(['cluster', 'link', (string) $a, "cluster:{$b}"]);
        $unlinked = $this->json(['cluster', 'link', (string) $a, "cluster:{$b}", '--remove']);
        $merged = $this->json(['cluster', 'merge', (string) $b, (string) $a]);
        $split = $this->json(['cluster', 'split', (string) $a, '--failures', '2']);

        foreach ([$noted, $status, $linked, $unlinked, $merged, $split] as $cluster) {
            self::assertSame($keys, array_keys($cluster));
            self::assertSame([], $cluster['samples']);
        }
        self::assertSame([['id' => 1, 'cluster' => $a, 'author' => 'claude', 'at' => '2026-12-05T12:00:00Z', 'body' => "- from\n- stdin"]], $noted['notes']);
        self::assertSame('fix-pending', $status['status']);
        self::assertSame([[['kind' => 'cluster', 'ref' => (string) $b]], []], [$linked['links'], $unlinked['links']]);
        self::assertSame([$a, 2, [$b]], [$merged['id'], $merged['count'], $merged['merged_from']]);
        self::assertSame([3, 'new', 1], [$split['id'], $split['status'], $split['count']]);
    }

    public function testChangesAsText(): void
    {
        [$a, $b] = [$this->assigned('a'), $this->assigned('b')];
        foreach ([
            [['cluster', 'note', "{$a}", '- a list'], "Cluster {$a} has a new note"],
            [['cluster', 'status', "{$a}", 'flaky'], "Cluster {$a} is flaky"],
            [['cluster', 'link', "{$a}", 'bug:5'], "Cluster {$a} is linked to bug 5"],
            [['cluster', 'link', "{$a}", 'bug:5', '--remove'], "Cluster {$a} has no link to bug 5 now"],
            [['cluster', 'merge', "{$b}", "{$a}"], "Cluster {$a} has cluster {$b}'s failures too: 2 now, and it is flaky"],
            [['cluster', 'split', "{$a}", '--failures=2'], "Cluster 3 is new, with 1 of cluster {$a}'s failures; new ones like them go there"],
        ] as [$args, $says]) {
            self::assertSame([0, "{$says}\n", ''], $this->farm($args));
        }
    }

    public function testFixedAsksTheGamesRepo(): void
    {
        $id = $this->assigned('a');
        $repo = dirname(__DIR__, 3);
        $this->store->execute('UPDATE projects SET repo_path = ?', [$repo]);
        $head = Command::run(['git', 'rev-parse', 'HEAD'], $repo);

        self::assertSame([0, "Cluster {$id} is fixed in {$head}\n", ''], $this->farm(['cluster', 'status', (string) $id, 'fixed', '--fixed-in', substr($head, 0, 10)]));
        self::assertSame([1, '', "farm: No commit \"nope\" in {$repo}\n"], $this->farm(['cluster', 'status', (string) $id, 'fixed', '--fixed-in', 'nope']));
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function refusals(): iterable
    {
        yield 'no such cluster' => [['cluster', 'show', '99'], 'No cluster 99'];
        yield 'no such failure' => [['failure', 'show', '99'], 'No failure 99'];
        yield 'no such project' => [['failures', 'nope'], 'nope'];
        yield 'fixed without a commit' => [['cluster', 'status', '1', 'fixed'], 'fixed needs the commit of the fix'];
    }

    /** @param list<string> $args */
    #[DataProvider('refusals')]
    public function testRefusals(array $args, string $why): void
    {
        $this->assigned('a');
        [$code, $out, $err] = $this->farm($args);

        self::assertSame([1, ''], [$code, $out]);
        self::assertStringContainsString($why, $err);
        self::assertStringNotContainsString('Usage:', $err);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function mistakes(): iterable
    {
        yield 'failures alone' => [['failures'], 'failures needs a project, or recluster'];
        yield 'bad status filter' => [['failures', 'nemesis', '--status', 'open'], 'Unknown status "open": it is one of new, investigating, fix-pending, fixed, regressed, wontfix, flaky'];
        yield 'bad since' => [['failures', 'nemesis', '--since', 'monday'], '--since must be like 30m, 24h or 7d, got "monday"'];
        yield 'cluster alone' => [['cluster'], 'cluster needs show, note, status, link, merge, split or replay'];
        yield 'unknown cluster command' => [['cluster', 'burn'], 'Unknown cluster command: burn'];
        yield 'bad id' => [['cluster', 'show', 'x'], 'cluster show needs a cluster id, got "x"'];
        yield 'no id' => [['cluster', 'show'], "cluster show needs a cluster id\n"];
        yield 'too many samples' => [['cluster', 'show', '1', '--samples', '51'], '--samples must be 0 to 50'];
        yield 'negative samples' => [['cluster', 'show', '1', '--samples=-1'], '--samples must be 0 to 50'];
        yield 'no note' => [['cluster', 'note', '1'], 'cluster note needs the note as one argument'];
        yield 'an unquoted note' => [['cluster', 'note', '1', 'two', 'words'], 'cluster note needs the note as one argument'];
        yield 'an unknown option as the note' => [['cluster', 'note', '1', '--autor=claude'], 'Unknown option: --autor=claude'];
        yield 'another author' => [['cluster', 'note', '1', 'x', '--author', 'bob'], '--author must be pavel or claude'];
        yield 'no status' => [['cluster', 'status', '1', '--json'], 'cluster status needs a status: new,'];
        yield 'bad status' => [['cluster', 'status', '1', 'done'], 'Unknown status "done"'];
        yield 'bad link' => [['cluster', 'link', '1', 'tweet:1'], 'cluster link needs commit:<commit>, bug:<number> or cluster:<id>'];
        yield 'no link' => [['cluster', 'link', '1'], 'cluster link needs commit:<commit>'];
        yield 'an empty link' => [['cluster', 'link', '1', 'bug:'], 'cluster link needs commit:<commit>'];
        yield 'merge into nothing' => [['cluster', 'merge', '1'], 'cluster merge needs a second cluster id'];
        yield 'split without failures' => [['cluster', 'split', '1'], 'cluster split needs --failures 1,2,3'];
        yield 'split of a word' => [['cluster', 'split', '1', '--failures', '1,x'], '--failures needs failure ids like 1,2,3, got "x"'];
        yield 'failure alone' => [['failure'], 'failure needs show'];
        yield 'unknown failure command' => [['failure', 'burn'], 'Unknown failure command: burn'];
    }

    /** @param list<string> $args */
    #[DataProvider('mistakes')]
    public function testMistakesShowTheUsage(array $args, string $why): void
    {
        [$code, $out, $err] = $this->farm($args);

        self::assertSame([2, ''], [$code, $out]);
        self::assertStringStartsWith("farm: {$why}", $err);
        self::assertStringContainsString('Usage: farm <command>', $err);
    }
}
