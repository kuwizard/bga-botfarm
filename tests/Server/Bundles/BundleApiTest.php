<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Bundles;

use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Http\App;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Projects\Manifest;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Store\Clients;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Tests\Server\Projects\ManifestFixtures;

/** The bundle downloads of §4.3, in-process, on tarballs really packed from a fixture repo (C2). */
final class BundleApiTest extends BundlesTestCase
{
    private App $app;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app = App::create($this->store, new Log(null, $this->clock), $this->clock, App::ASSETS, static fn(): string => 'req', $this->bundles);
        $info = array_diff_key(Fixtures::enroll(), array_flip(['enroll_token', 'name', 'location', 'agent_version']));
        (new Clients($this->store))->add('attic-laptop', null, Auth::hashToken('secret'), $info, Enrollment::DEFAULT_SETTINGS, $this->clock->now());
    }

    /** @param array<string, string> $headers */
    private function get(string $path, ?string $token = 'secret', array $headers = []): Response
    {
        $headers += $token === null ? [] : ['Authorization' => "Bearer {$token}"];

        return $this->app->handle(new Request('GET', $path, [], $headers, ''));
    }

    public function testSrcAndVendorDownloadWithTheirSha256AsEtag(): void
    {
        $code = $this->codeBundles->prepare($this->project);

        $src = $this->get(Scheduler::srcUrl('nemesis', $code->code));
        self::assertSame(200, $src->status);
        self::assertSame("\"{$code->srcSha256}\"", $src->header('ETag'));
        self::assertSame($code->srcSha256, hash('sha256', $src->body()));
        self::assertSame((string) $code->srcBytes, $src->header('Content-Length'));

        $vendorKey = (string) $code->vendorKey;
        $vendor = $this->get(Scheduler::vendorUrl($vendorKey));
        self::assertSame(200, $vendor->status);
        self::assertSame($this->codes->vendor($vendorKey)?->sha256, hash('sha256', $vendor->body()));
    }

    public function testAnAgentThatHasTheFileGetsA304(): void
    {
        $code = $this->codeBundles->prepare($this->project);
        $url = Scheduler::srcUrl('nemesis', $code->code);

        $response = $this->get($url, 'secret', ['If-None-Match' => "\"{$code->srcSha256}\""]);

        self::assertSame(304, $response->status);
        self::assertSame('', $response->body());
        self::assertSame(200, $this->get($url, 'secret', ['If-None-Match' => '"something else"'])->status);
    }

    public function testNeedsTheAgentsBearerToken(): void
    {
        $code = $this->codeBundles->prepare($this->project);

        self::assertSame(401, $this->get(Scheduler::srcUrl('nemesis', $code->code), null)->status);
        self::assertSame(401, $this->get(Scheduler::srcUrl('nemesis', $code->code), 'wrong')->status);
        self::assertSame(401, $this->get(Scheduler::vendorUrl((string) $code->vendorKey), null)->status);
    }

    public function testNotFound(): void
    {
        $code = $this->codeBundles->prepare($this->project);
        $key = (string) $code->vendorKey;

        self::assertSame(404, $this->get(Scheduler::srcUrl('nope', $code->code))->status, 'unknown project');
        self::assertSame(404, $this->get(Scheduler::srcUrl('nemesis', 'aaaaaaaaaa'))->status, 'unknown code');
        self::assertSame(404, $this->get(Scheduler::srcUrl('nemesis', '../../etc/passwd'))->status, 'not a code id');
        self::assertSame(404, $this->get(Scheduler::vendorUrl(str_repeat('0', 40)))->status, 'unknown key');
        self::assertSame(404, $this->get('/api/agent/bundle/vendor/' . rawurlencode('../x') . '.tar.gz')->status, 'not a key');

        $this->codes->clearBundle($code->id);
        self::assertSame(404, $this->get(Scheduler::srcUrl('nemesis', $code->code))->status, 'a pruned code');

        unlink($this->bundles->vendorPath($key));
        self::assertSame(404, $this->get(Scheduler::vendorUrl($key))->status, 'a file that went missing');
    }

    public function testTheLeaseReplysUrlsAreTheOnesThatDownload(): void
    {
        $code = $this->codeBundles->prepare($this->project);
        $runId = 'nemesis/20261205-120000';
        $this->store->execute(
            "INSERT INTO runs (id, project_id, code_id, status, seeds, env, total, created_at) VALUES (?, ?, ?, 'queued', '1', '{}', 1, ?)",
            [$runId, $this->project->id, $code->id, '2026-12-05T12:00:00Z'],
        );
        $this->store->execute(
            "INSERT INTO jobs (run_id, name, data, seed, state) VALUES (?, 'g', '[]', 1, 'pending')",
            [$runId],
        );
        $this->store->execute(
            'UPDATE projects SET manifest = ? WHERE id = ?',
            [json_encode(Manifest::parse(ManifestFixtures::nemesis()), JSON_THROW_ON_ERROR), $this->project->id],
        );

        $reply = $this->app->handle(new Request('POST', '/api/agent/lease', [], ['Authorization' => 'Bearer secret'], '{"want": 1, "projects_ready": []}'));

        self::assertSame(200, $reply->status, $reply->body());
        $bundle = LeaseResponse::fromArray(Json::decodeObject($reply->body()))->bundles["nemesis/{$code->code}"];
        $src = $this->get($bundle->src->url);
        $vendor = $this->get($bundle->vendor->url);
        self::assertSame([$bundle->src->sha256, $bundle->src->bytes], [hash('sha256', $src->body()), strlen($src->body())]);
        self::assertSame([$bundle->vendor->sha256, $bundle->vendor->bytes], [hash('sha256', $vendor->body()), strlen($vendor->body())]);
    }

    public function testWithoutABundleStoreThereAreNoDownloadRoutes(): void
    {
        $app = App::create($this->store, new Log(null, $this->clock), $this->clock, App::ASSETS, static fn(): string => 'req');
        $response = $app->handle(new Request('GET', '/api/agent/bundle/vendor/' . str_repeat('0', 40) . '.tar.gz', [], ['Authorization' => 'Bearer secret'], ''));

        self::assertSame(404, $response->status);
    }
}
