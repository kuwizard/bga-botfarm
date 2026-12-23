<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Ui;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Store\ClusterNotes;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\NoteAuthor;
use Botfarm\Server\Store\Results;
use Botfarm\Server\Store\Runs;
use Botfarm\Tests\Server\Failures\ClusterTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/** The failure pages' API (G3), through the App: what they poll, and every action and its effect. */
final class FailurePagesTest extends ClusterTestCase
{
    private const string NOW = '2026-12-05T12:00:00Z';

    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = App::create($this->store, new Log(null, $this->clock), $this->clock, history: $this->history);
    }

    /**
     * @param array<string, string> $query
     * @return array{int, array<string, mixed>, string} status, JSON, ETag
     */
    private function get(string $path, array $query = []): array
    {
        $response = $this->app->handle(new Request('GET', "/api/ui/{$path}", $query));
        $body = $response->body();

        return [$response->status, $body === '' ? [] : Json::decodeObject($body), trim($response->header('ETag') ?? '', '"')];
    }

    /** @return array<string, mixed> */
    private function read(string $path): array
    {
        [$status, $json] = $this->get($path);
        self::assertSame(200, $status);

        return $json;
    }

    /**
     * @param array<string, mixed> $body
     * @return array{int, array<string, mixed>}
     */
    private function post(string $path, array $body): array
    {
        $response = $this->app->handle(new Request('POST', "/api/ui/clusters/{$path}", [], [], Json::encode($body)));

        return [$response->status, Json::decodeObject($response->body())];
    }

    /** A failure a client played in a run of its own code; returns its id. */
    private function played(string $message = 'x'): int
    {
        $code = $this->code($this->projectId, 'aaaaaaaaaa');
        $run = 'nemesis/20261205-120000';
        (new Runs($this->store))->create($run, $this->projectId, $code, '7', 1, $this->clock->now());
        $job = (new Jobs($this->store))->addDone($run, '2p, seed 7', [], 7, $this->clock->now());
        $id = $this->failures->add(
            $this->projectId, $job, $code, 7, '2p, seed 7', ['BOT_BRANCH' => '1'], 'exception', 'LogicException', $message, null, null, 3,
            \Botfarm\Server\Failures\Signature::ofFields('exception', 'LogicException', $message, null, null), 'the text', [], Failures::SOURCE_FARM, $this->clock->now(),
        );
        (new Results($this->store))->add($job, $this->client(), ResultStatus::Fail, ['seed' => 7], $this->clock->now(), 1234, failureId: $id);
        $this->clusterer->assign($id, $this->clock->now());

        return $id;
    }

    public function testTheListHasEveryProjectsClustersTheUrgentOnesFirst(): void
    {
        $settled = $this->assigned('x');
        $this->played();
        $this->clusters->setStatus($settled, ClusterStatus::Wontfix);
        $robinson = $this->project('robinson');
        $new = $this->failure('other', projectId: $robinson, noCode: true);
        $new = $this->clusterer->assign($new, $this->clock->now());
        (new ClusterNotes($this->store))->add($settled, NoteAuthor::Claude, 'why', $this->clock->now());

        $list = $this->read('failures');

        self::assertSame(['server', 'projects', 'clusters'], array_keys($list));
        self::assertSame(['time' => self::NOW], $list['server']);
        self::assertSame([
            ['name' => 'nemesis', 'title' => 'Nemesis', 'current_code' => 'aaaaaaaaaa'],
            ['name' => 'robinson', 'title' => 'Robinson', 'current_code' => null],
        ], $list['projects']);
        self::assertIsArray($list['clusters']);
        self::assertSame([[$new, 'robinson', 1, 0], [$settled, 'nemesis', 2, 1]], array_map(static function (mixed $c): array {
            self::assertIsArray($c);

            return [$c['id'], $c['project'], $c['count'], $c['on_current']];
        }, $list['clusters']));
        self::assertIsArray($list['clusters'][1]);
        self::assertSame(
            ['id' => 1, 'cluster' => $settled, 'author' => 'claude', 'at' => self::NOW, 'body' => 'why'],
            $list['clusters'][1]['last_note'],
        );
    }

    public function testACluster(): void
    {
        $old = $this->failure('x');
        $id = $this->clusterer->assign($old, $this->clock->now());
        $played = $this->played();
        $other = $this->assigned('other');
        $merged = $this->assigned('merged');
        $this->clusters->merge($merged, $other);

        $page = $this->read("clusters/{$id}");

        self::assertSame(['server', 'cluster', 'current_code', 'on_current', 'members', 'others'], array_keys($page));
        self::assertIsArray($page['cluster']);
        self::assertSame([$id, 'nemesis', 2], [$page['cluster']['id'], $page['cluster']['project'], $page['cluster']['count']]);
        self::assertArrayNotHasKey('samples', $page['cluster']);
        self::assertSame(['aaaaaaaaaa', 1], [$page['current_code'], $page['on_current']]);
        self::assertSame([
            ['id' => $played, 'seed' => 7, 'name' => '2p, seed 7', 'code' => 'aaaaaaaaaa', 'client' => 'attic-laptop', 'at' => self::NOW],
            ['id' => $old, 'seed' => 7, 'name' => '2p, seed 7', 'code' => '0123456789', 'client' => null, 'at' => self::NOW],
        ], $page['members']);
        self::assertSame([['id' => $other, 'status' => 'new', 'title' => 'LogicException: other']], $page['others'], 'without the merged one');

        [, $short] = $this->get("clusters/{$id}", ['members' => '1']);
        self::assertIsArray($short['members']);
        self::assertCount(1, $short['members']);
    }

    /** @return iterable<string, array{string}> */
    public static function badMembers(): iterable
    {
        foreach (['0', '-1', 'x', '10001', '100000', ''] as $value) {
            yield "\"{$value}\"" => [$value];
        }
    }

    #[DataProvider('badMembers')]
    public function testABadNumberOfMembers(string $value): void
    {
        [$status, $error] = $this->get("clusters/{$this->assigned('x')}", ['members' => $value]);

        self::assertSame([400, "members: expected 1 to 10000, got \"{$value}\""], [$status, $error['message']]);
    }

    public function testAFailure(): void
    {
        $id = $this->played();
        $cluster = $this->clusterOf($id);

        $page = $this->read("failures/{$id}");

        self::assertSame(['server', 'failure', 'cluster', 'replay'], array_keys($page));
        self::assertIsArray($page['failure']);
        self::assertSame(
            ['the text', 'nemesis/20261205-120000', 'attic-laptop', 1234],
            [$page['failure']['text'], $page['failure']['run'], $page['failure']['client'], $page['failure']['duration_ms']],
        );
        self::assertSame(['id' => $cluster, 'status' => 'new', 'title' => 'LogicException: x'], $page['cluster']);
        self::assertNull($page['replay'], 'the manifest has none');

        $this->store->execute("UPDATE projects SET manifest = json_set(manifest, '$.replay', 'S={seed} {env} bot ''{name}''')");
        self::assertSame("S=7 BOT_BRANCH=1 bot '2p, seed 7'", $this->read("failures/{$id}")['replay']);
        self::assertNull($this->read("failures/{$this->failure('no cluster yet')}")['cluster']);
    }

    public function testWhatIsNotThere(): void
    {
        foreach (['clusters/9' => 'No cluster 9', 'clusters/x' => 'No cluster x', 'failures/9' => 'No failure 9', 'failures/01' => 'No failure 01'] as $path => $message) {
            [$status, $error] = $this->get($path);
            self::assertSame([404, $message], [$status, $error['message']]);
        }
        self::assertSame(404, $this->post('9/note', ['body' => 'x'])[0]);
    }

    public function testAnUnchangedPageIsNotSentAgain(): void
    {
        $id = $this->assigned('x');
        $other = $this->assigned('other');
        $failure = $this->failure('x');
        $this->clusterer->assign($failure, $this->clock->now());
        $paths = ['failures', "clusters/{$id}", "failures/{$failure}"];
        $etags = [];
        foreach ($paths as $path) {
            $etags[$path] = $this->get($path)[2];
            self::assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $etags[$path]);
        }
        /** Which pages changed since they were last looked at. */
        $changed = function () use ($paths, &$etags): array {
            $which = [];
            foreach ($paths as $path) {
                [$status, , $etag] = $this->get($path, ['since' => $etags[$path]]);
                self::assertContains($status, [200, 304]);
                if ($status === 200) {
                    $which[] = $path;
                    $etags[$path] = $etag;
                }
            }

            return $which;
        };
        self::assertSame([], $changed());
        $this->client();
        $this->store->execute('UPDATE clients SET last_seen = ?', [self::NOW]);
        self::assertSame([], $changed(), 'a heartbeat is nothing to these pages');

        $this->post("{$id}/note", ['body' => 'x']);
        self::assertSame(['failures', "clusters/{$id}"], $changed());
        $this->post("{$id}/status", ['status' => 'investigating']);
        self::assertSame($paths, $changed());
        $this->assigned('x');
        self::assertSame(['failures', "clusters/{$id}"], $changed());
        $this->post("{$id}/merge", ['into' => $other]);
        self::assertSame($paths, $changed());
        (new Runs($this->store))->create('nemesis/20261205-130000', $this->projectId, $this->code($this->projectId, 'bbbbbbbbbb'), '7', 1, $this->clock->now());
        self::assertSame(['failures', "clusters/{$id}"], $changed(), 'another code is the current one');
        $this->clock->advance(3600);
        self::assertSame(['failures', "clusters/{$id}"], $changed(), '"in the last 7 days" moved');
        self::assertNotSame($etags["clusters/{$id}"], $this->get("clusters/{$id}", ['members' => '5'])[2]);
    }

    public function testStatus(): void
    {
        $id = $this->assigned('x');

        self::assertSame([200, ['cluster' => $id, 'status' => 'investigating', 'count' => 1]], $this->post("{$id}/status", ['status' => 'investigating']));
        self::assertSame(200, $this->post("{$id}/status", ['status' => 'fixed', 'fixed_in' => 'abc'])[0]);
        self::assertSame([ClusterStatus::Fixed, str_pad('abc', 40, '0')], [$this->clusters->get($id)?->status, $this->clusters->get($id)?->fixedInCommit]);

        [$status, $error] = $this->post("{$id}/status", ['status' => 'fixed', 'fixed_in' => 'gone']);
        self::assertSame([409, 'refused', 'No commit "gone" in /Users/p/BGA/nemesis'], [$status, $error['error'], $error['message']]);
        self::assertSame(400, $this->post("{$id}/status", ['status' => 'done'])[0]);
        self::assertSame(400, $this->post("{$id}/status", ['status' => 'new', 'note' => 'x'])[0]);
    }

    public function testNotesArePavels(): void
    {
        $id = $this->assigned('x');

        self::assertSame(200, $this->post("{$id}/note", ['body' => "# Why\n\nbecause"])[0]);
        $notes = (new ClusterNotes($this->store))->of([$id]);
        self::assertCount(1, $notes);
        self::assertSame([NoteAuthor::Pavel, "# Why\n\nbecause"], [$notes[0]->author, $notes[0]->body]);
        self::assertSame([409, 'The note is empty'], [$this->post("{$id}/note", ['body' => ' '])[0], $this->post("{$id}/note", ['body' => ' '])[1]['message']]);
    }

    public function testANoteCanBeDeleted(): void
    {
        $id = $this->assigned('x');
        $from = $this->assigned('y');
        $notes = new ClusterNotes($this->store);
        $kept = $notes->add($id, NoteAuthor::Claude, 'kept', $this->clock->now());
        $elsewhere = $notes->add($this->assigned('z'), NoteAuthor::Pavel, 'elsewhere', $this->clock->now());
        $merged = $notes->add($from, NoteAuthor::Pavel, 'merged', $this->clock->now());
        $this->clusters->merge($from, $id);
        $etag = $this->get("clusters/{$id}")[2];

        self::assertSame(409, $this->post("{$from}/delete-note", ['note' => $merged])[0], 'through the cluster it was merged into');
        self::assertSame(200, $this->post("{$id}/delete-note", ['note' => $merged])[0]);
        self::assertSame([$kept], array_column($notes->of([$id, $from]), 'id'));
        self::assertNotSame($etag, $this->get("clusters/{$id}")[2]);

        // The next note gets the deleted one's id
        self::assertSame($merged, $notes->add($id, NoteAuthor::Pavel, 'another', $this->clock->now()));
        self::assertNotSame($etag, $this->get("clusters/{$id}")[2]);

        [$status, $error] = $this->post("{$id}/delete-note", ['note' => $elsewhere]);
        self::assertSame([409, "Cluster {$id} has no note {$elsewhere}"], [$status, $error['message']]);
        self::assertSame(400, $this->post("{$id}/delete-note", ['note' => 'x'])[0]);
    }

    public function testLinks(): void
    {
        $id = $this->assigned('x');

        self::assertSame(200, $this->post("{$id}/link", ['kind' => 'bug', 'ref' => '1234'])[0]);
        self::assertCount(1, $this->clusters->get($id)->links ?? []);
        self::assertSame(200, $this->post("{$id}/unlink", ['kind' => 'bug', 'ref' => '1234'])[0]);
        self::assertSame([], $this->clusters->get($id)?->links);
        self::assertSame(409, $this->post("{$id}/unlink", ['kind' => 'bug', 'ref' => '1234'])[0]);
        self::assertSame(400, $this->post("{$id}/link", ['kind' => 'page', 'ref' => '1'])[0]);
    }

    public function testMergeAndSplit(): void
    {
        $from = $this->assigned('x');
        $into = $this->assigned('y');
        $moved = $this->failure('x');
        $this->clusterer->assign($moved, $this->clock->now());

        self::assertSame([200, ['cluster' => $into, 'status' => 'new', 'count' => 3]], $this->post("{$from}/merge", ['into' => $into]));
        self::assertSame(409, $this->post("{$from}/note", ['body' => 'x'])[0], 'merged away');

        [$status, $new] = $this->post("{$into}/split", ['failures' => [$moved]]);
        self::assertSame([200, 1], [$status, $new['count']]);
        self::assertSame($new['cluster'], $this->clusterOf($moved));
        self::assertSame(400, $this->post("{$into}/split", ['failures' => ['x']])[0]);
        self::assertSame(400, $this->post("{$into}/merge", ['into' => 0])[0]);
    }
}
