<?php

declare(strict_types=1);

namespace Botfarm\Tests\Integration;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\JobResult;
use Botfarm\Common\Protocol\ResultStatus;
use Botfarm\Common\SystemClock;
use Botfarm\Common\Time;
use Botfarm\Tests\Common\Protocol\Fixtures;
use Botfarm\Server\Http\App;
use Botfarm\Server\Bundles\BundleStore;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Jobs;
use Botfarm\Server\Store\Projects;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\Store;
use PHPUnit\Framework\TestCase;

/** End-to-end HTTP leasing and durable result replay against a real php -S and SQLite server. */
final class FarmTest extends TestCase
{
    private string $dir;
    private string $runId;
    private Store $store;
    private int $port;
    private float $testStartedAt;
    /** @var list<resource> */
    private array $agents = [];
    /** @var resource|null */
    private $server = null;

    protected function setUp(): void
    {
        $this->testStartedAt = microtime(true);
        $this->dir = sys_get_temp_dir() . '/botfarm-farm-' . bin2hex(random_bytes(5));
        mkdir($this->dir, 0700, true);
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($probe, 'The integration test needs permission to bind a local port');
        $name = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $this->port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $clock = new SystemClock();
        $store = $this->store = App::openStore(['BOTFARM_SERVER_HOME' => $this->dir], $clock);
        $projects = new Projects($store);
        $project = $projects->add('nemesis', 'Nemesis', "{$this->dir}/nemesis", [
            'name' => 'nemesis', 'requires' => ['php' => '>=8.4', 'extensions' => [], 'mysql' => null],
            'bot' => ['list' => ['php', '-r', ''], 'worker' => ['php', 'worker.php'], 'schema_prefix' => 'bga_test', 'batch_size' => 10, 'job_timeout_s' => 60, 'worker_budget_mb' => 300, 'env' => []],
        ], $clock->now());
        $codes = new Codes($store);
        $code = $codes->add($project, '0123456789', str_repeat('a', 40), str_repeat('b', 40), $clock->now());
        $src = $this->tarball([
            'botfarm.json' => Json::encode(['name' => 'nemesis', 'requires' => ['php' => '>=8.4', 'extensions' => []], 'bot' => [
                'worker' => ['php', 'worker.php'], 'schema_prefix' => 'bga_test', 'env' => ['FARM_TEST_PACE' => "{$this->dir}/pace-b"],
            ]]),
            'worker.php' => <<<'PHP'
<?php
$jobs = array_map(static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), file(getenv('BOTFARM_JOBS'), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$out = fopen(getenv('BOTFARM_RESULTS'), 'ab');
foreach ($jobs as $job) {
    $seed = $job['data'][0];
    fwrite($out, json_encode(['job' => $job['job'], 'status' => 'pass', 'entry' => ['seed' => $seed, 'result' => 'pass', 'round' => 1, 'end' => 'win'], 'failure' => null, 'peak_mb' => 1.0, 'duration_ms' => 1], JSON_THROW_ON_ERROR) . "\n");
    // agent-b plays slowly; the test's pace file makes it wait, then hurry
    while (getenv('BOTFARM_CLIENT') === 'agent-b' && ($pace = @file_get_contents(getenv('FARM_TEST_PACE'))) !== 'fast') {
        usleep(150_000);
        if ($pace !== 'wait') {
            break;
        }
    }
    usleep(5_000);
}

fclose($out);
PHP,
        ]);
        $vendor = $this->tarball(['autoload.php' => '<?php']);
        $vendorKey = str_repeat('c', 40);
        $codes->addVendor($vendorKey, hash('sha256', $vendor), strlen($vendor), $clock->now());
        $codes->setBundle($code, hash('sha256', $src), strlen($src), $vendorKey);
        $bundleStore = new BundleStore(App::bundlesDir(['BOTFARM_SERVER_HOME' => $this->dir]));
        $bundleStore->prepare($bundleStore->srcPath('nemesis', '0123456789'));
        $bundleStore->prepare($bundleStore->vendorPath($vendorKey));
        file_put_contents($bundleStore->srcPath('nemesis', '0123456789'), $src);
        file_put_contents($bundleStore->vendorPath($vendorKey), $vendor);
        $this->runId = 'nemesis/' . $clock->now()->format('Ymd-His');
        (new Runs($store))->create($this->runId, $project, $code, '1-200', 200, $clock->now());
        (new Jobs($store))->insertMany($this->runId, array_map(static fn(int $n): array => [
            'name' => "game {$n}", 'data' => [$n], 'seed' => $n,
        ], range(1, 200)));
        foreach (['agent-a', 'agent-b'] as $name) {
            (new Clients($store))->add($name, null, hash('sha256', "token-{$name}"), [
                'threads' => 1, 'php_version' => PHP_VERSION, 'php_extensions' => ['mysqli', 'mbstring'], 'mysql_version' => '8.4.4',
            ], ['max_workers' => 1, 'projects' => ['*'], 'paused' => false, 'mem_floor_pct' => 12, 'offline_buffer_min' => 60], $clock->now());
        }
        $this->startServer();
    }

    protected function tearDown(): void
    {
        foreach ($this->agents as $agent) {
            if (is_resource($agent) && proc_get_status($agent)['running']) {
                proc_terminate($agent, SIGKILL);
            }
            if (is_resource($agent)) {
                proc_close($agent);
            }
        }
        $this->stopServer();
        if (is_dir($this->dir)) {
            $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($items as $item) {
                /** @var \SplFileInfo $item */
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }
            rmdir($this->dir);
        }
    }

    private function startServer(): void
    {
        $root = dirname(__DIR__, 2);
        $env = ['BOTFARM_SERVER_HOME' => $this->dir, 'BOTFARM_SERVER_BIND' => '127.0.0.1', 'BOTFARM_SERVER_PORT' => (string) $this->port, 'PATH' => (string) getenv('PATH')];
        $server = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$this->port}", "{$root}/server/public/router.php"], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "{$this->dir}/http.log", 'a'], 2 => ['file', "{$this->dir}/http.log", 'a']], $pipes, $root, $env);
        if (!is_resource($server)) {
            self::fail('Could not start php -S');
        }
        $this->server = $server;
        $deadline = microtime(true) + 5;
        do {
            $socket = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $errno, $error, 0.1);
            if (is_resource($socket)) {
                fclose($socket);
                return;
            }
            usleep(20_000);
        } while (microtime(true) < $deadline);
        self::fail('The integration server did not start');
    }

    /**
     * Make a small real bundle for the agent's workspace and worker process.
     * @param array<string, string> $files
     */
    private function tarball(array $files): string
    {
        $tree = "{$this->dir}/bundle-" . bin2hex(random_bytes(4));
        mkdir($tree, 0700);
        foreach ($files as $name => $contents) {
            file_put_contents("{$tree}/{$name}", $contents);
        }
        exec('tar -czf ' . escapeshellarg("{$tree}.tar.gz") . ' -C ' . escapeshellarg($tree) . ' .');

        return (string) file_get_contents("{$tree}.tar.gz");
    }

    private function stopServer(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server, SIGTERM);
            proc_close($this->server);
            $this->server = null;
        }
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function post(string $client, string $path, array $body): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST', 'ignore_errors' => true,
            'header' => "Content-Type: application/json\r\nAuthorization: Bearer token-{$client}\r\nX-Botfarm-Agent: integration\r\n",
            'content' => Json::encode($body), 'timeout' => 3,
        ]]);
        $response = @file_get_contents("http://127.0.0.1:{$this->port}{$path}", false, $context);
        if ($response === false) {
            throw new \RuntimeException("No response from {$path}");
        }
        $decoded = Json::decodeObject($response, "{$path} reply");
        if (isset($decoded['error'])) {
            throw new \RuntimeException("{$path}: {$decoded['error']}: {$decoded['message']}");
        }

        return $decoded;
    }

    /**
     * @param list<array{job: mixed, attempt: mixed, seed: mixed}> $jobs
     * @return list<array<string, mixed>>
     */
    private function results(array $jobs): array
    {
        return array_map(static fn(array $job): array => [
            'job' => $job['job'], 'attempt' => $job['attempt'], 'status' => 'pass',
            'entry' => ['seed' => $job['seed'], 'result' => 'pass', 'round' => 1, 'end' => 'win'],
            'finished_at' => Time::format(new \DateTimeImmutable()), 'duration_ms' => 1,
        ], $jobs);
    }

    /** @return list<array{job: int, attempt: int, seed: int}> */
    private function leasedJobs(mixed $data): array
    {
        if (!is_array($data) || !array_is_list($data)) {
            throw new \RuntimeException('Lease reply jobs is not a list');
        }
        $jobs = [];
        foreach ($data as $job) {
            if (!is_array($job) || !is_int($job['job'] ?? null) || !is_int($job['attempt'] ?? null) || !is_int($job['seed'] ?? null)) {
                throw new \RuntimeException('Lease reply contains an invalid job');
            }
            $jobs[] = ['job' => $job['job'], 'attempt' => $job['attempt'], 'seed' => $job['seed']];
        }

        return $jobs;
    }

    public function testLeasesAndResultsRemainIdempotentAcrossServerRestart(): void
    {
        // Enough workers that each may hold half of the run (§4.5 step 5)
        $this->store->execute("UPDATE clients SET settings = json_set(settings, '$.max_workers', 100)");
        $a = $this->leasedJobs($this->post('agent-a', '/api/agent/lease', ['want' => 100, 'projects_ready' => []])['jobs'] ?? null);
        $b = $this->leasedJobs($this->post('agent-b', '/api/agent/lease', ['want' => 100, 'projects_ready' => []])['jobs'] ?? null);
        self::assertCount(100, $a);
        self::assertCount(100, $b);
        self::assertSame([], array_intersect(array_column($a, 'job'), array_column($b, 'job')));

        $this->stopServer();
        usleep(10_000_000); // No client can post while the server is unavailable.
        $this->startServer();
        // A shutdown goodbye releases the jobs agent-a did not finish.
        $aDone = $this->results(array_slice($a, 0, 50));
        self::assertCount(50, $this->post('agent-a', '/api/agent/results', ['results' => $aDone])['accepted']);
        $lostIds = array_column(array_slice($a, 50), 'job');
        $goodbye = array_replace(Fixtures::heartbeat(), [
            'state' => 'stopping', 'goodbye' => ['reason' => 'shutdown'], 'events' => [],
        ]);
        $this->post('agent-a', '/api/agent/heartbeat', $goodbye);
        foreach ($this->store->all('SELECT id, state FROM jobs WHERE id IN (' . Store::placeholders(count($lostIds)) . ')', $lostIds) as $row) {
            self::assertSame('pending', $row['state'], "job {$row['id']} was released by goodbye");
        }

        $recovered = $this->leasedJobs($this->post('agent-b', '/api/agent/lease', ['want' => 100, 'projects_ready' => []])['jobs'] ?? null);
        self::assertCount(50, $recovered);
        $r1 = $this->results([$a[0]]);
        $r2 = $this->results($b);
        self::assertCount(150, $this->post('agent-b', '/api/agent/results', ['results' => [...$r2, ...$this->results($recovered)]])['accepted']);
        self::assertCount(1, $this->post('agent-a', '/api/agent/results', ['results' => [$r1[0]]])['duplicate']);

        $counts = (new Jobs($this->store))->countsByState($this->runId);
        self::assertSame(200, $counts['done']);
        self::assertSame(0, $counts['pending']);
        self::assertSame(0, $counts['leased']);
        self::assertLessThan(60.0, microtime(true) - $this->testStartedAt, 'integration scenario must finish under 60 seconds');
    }

    public function testTwoRealAgentsRecoverSpoolAcrossServerOutageAndRecordDuplicates(): void
    {
        $this->store->execute('UPDATE runs SET offline_hours = ? WHERE id = ?', [8.0, $this->runId]);
        $aRoot = "{$this->dir}/agent-a";
        $bRoot = "{$this->dir}/agent-b";
        $aSpool = "{$aRoot}/spool/results.jsonl";
        $agentA = $this->startAgentProcess('agent-a', $aRoot);
        $this->waitFor(fn(): bool => $this->resultCount('agent-a') > 0, $agentA, 15, 'agent-a to finish its first job');

        $bSpool = "{$bRoot}/spool/results.jsonl";
        mkdir(dirname($bSpool), 0700, true);
        file_put_contents($bSpool, Json::encode((new JobResult(1, 1, ResultStatus::Pass, Time::format(new \DateTimeImmutable()), ['seed' => 1, 'result' => 'pass', 'round' => 1, 'end' => 'win']))->toArray()) . "\n");
        $agentB = $this->startAgentProcess('agent-b', $bRoot);
        $this->waitFor(fn(): bool => $this->resultCount('agent-b') > 0 && $this->duplicateCount() > 0, $agentB, 15, 'agent-b to run while agent-a is active');

        $this->stopServer();
        $outageEnds = microtime(true) + 10;
        $agentASpoolPersistedDuringOutage = false;
        $agentBSpoolPersistedDuringOutage = false;
        while (microtime(true) < $outageEnds) {
            $agentASpoolPersistedDuringOutage = $agentASpoolPersistedDuringOutage || $this->spoolBytes($aSpool) > 0;
            $agentBSpoolPersistedDuringOutage = $agentBSpoolPersistedDuringOutage || $this->spoolBytes($bSpool) > 0;
            usleep(50_000);
        }
        // agent-b must still hold games when agent-a is killed, however long agent-a takes to drain
        file_put_contents("{$this->dir}/pace-b", 'wait');
        $this->startServer();
        self::assertTrue($agentASpoolPersistedDuringOutage, 'agent-a kept results in its durable spool during the outage');
        self::assertTrue($agentBSpoolPersistedDuringOutage, 'agent-b kept results in its durable spool during the outage');

        $this->waitFor(fn(): bool => $this->resultCount('agent-a') >= 50, $agentA, 20, 'agent-a to resume posting after the server restart');
        $this->pauseClient('agent-a');
        $this->waitFor(
            fn(): bool => $this->leasedCount('agent-a') === 0 && $this->spoolBytes($aSpool) === 0,
            $agentA,
            15,
            'agent-a leases and spool to drain',
            fn(): string => 'leased=' . $this->leasedCount('agent-a') . ', spool_bytes=' . $this->spoolBytes($aSpool)
                . ', done=' . ((new Jobs($this->store))->countsByState($this->runId)['done'] ?? 0)
                . ', agent_log=' . (string) @file_get_contents("{$aRoot}/agent.log"),
        );
        self::assertGreaterThan(0, $this->leasedCount('agent-b'), 'agent-b still has work when agent-a is killed');
        $this->killAgentProcess($agentA);
        self::assertLessThan(200, (new Jobs($this->store))->countsByState($this->runId)['done'] ?? 200, 'agent-a leaves jobs for agent-b');
        file_put_contents("{$this->dir}/pace-b", 'fast');

        $this->waitFor(function () use ($bSpool): bool {
            $counts = (new Jobs($this->store))->countsByState($this->runId);

            return ($counts['done'] ?? 0) === 200
                && $this->duplicateCount() > 0
                && $this->leasedCount('agent-b') === 0
                && $this->spoolBytes($bSpool) === 0;
        }, $agentB, 25, 'agent-b to complete the run and post its duplicate');
        usleep(100_000);
        $this->killAgentProcess($agentB);

        $counts = (new Jobs($this->store))->countsByState($this->runId);
        self::assertSame(200, $counts['done']);
        self::assertSame(0, $counts['pending']);
        self::assertSame(0, $counts['leased']);
        self::assertSame(200, (int) (($this->store->one('SELECT COUNT(*) AS n FROM results') ?? [])['n'] ?? 0));
        self::assertSame(1, (int) (($this->store->one('SELECT COUNT(*) AS n FROM duplicates') ?? [])['n'] ?? 0));
        $byClient = array_column($this->store->all('SELECT c.name, COUNT(*) AS n FROM results r JOIN clients c ON c.id = r.client_id GROUP BY c.name'), 'n', 'name');
        self::assertGreaterThan(0, (int) ($byClient['agent-a'] ?? 0), 'agent-a completed jobs before its abrupt exit');
        self::assertGreaterThan(0, (int) ($byClient['agent-b'] ?? 0), 'agent-b completed the remaining jobs');
        $duplicateClient = $this->store->one('SELECT c.name FROM duplicates d JOIN clients c ON c.id = d.client_id');
        self::assertSame('agent-b', $duplicateClient['name'] ?? null, 'agent-b replayed a duplicate through its result outbox');
        self::assertLessThan(60.0, microtime(true) - $this->testStartedAt, 'integration scenario must finish under 60 seconds');
    }

    /** @return resource */
    private function startAgentProcess(string $client, string $root): mixed
    {
        if (!is_dir($root)) {
            mkdir($root, 0700, true);
        }
        $runner = __DIR__ . '/farm-agent.php';
        $env = [
            'PATH' => (string) getenv('PATH'),
            'BOTFARM_TEST_CLIENT' => $client,
            'BOTFARM_TEST_ROOT' => $root,
            'BOTFARM_TEST_SERVER' => "http://127.0.0.1:{$this->port}",
        ];
        foreach (['HOME', 'TMPDIR'] as $key) {
            $value = getenv($key);
            if (is_string($value) && $value !== '') {
                $env[$key] = $value;
            }
        }
        $process = proc_open([PHP_BINARY, $runner], [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', "{$root}/agent.log", 'a'],
            2 => ['file', "{$root}/agent.log", 'a'],
        ], $pipes, dirname(__DIR__, 2), $env);
        if (!is_resource($process)) {
            self::fail("Could not start {$client}");
        }
        $this->agents[] = $process;

        return $process;
    }

    private function leasedCount(string $clientName): int
    {
        $client = (new Clients($this->store))->byName($clientName) ?? throw new \LogicException("Missing {$clientName}");
        $row = $this->store->one("SELECT COUNT(*) AS n FROM jobs WHERE client_id = ? AND state = 'leased'", [$client->id]);

        return (int) ($row['n'] ?? 0);
    }

    private function resultCount(string $clientName): int
    {
        $client = (new Clients($this->store))->byName($clientName) ?? throw new \LogicException("Missing {$clientName}");
        $row = $this->store->one('SELECT COUNT(*) AS n FROM results WHERE client_id = ?', [$client->id]);

        return (int) ($row['n'] ?? 0);
    }

    private function duplicateCount(): int
    {
        $row = $this->store->one('SELECT COUNT(*) AS n FROM duplicates');

        return (int) ($row['n'] ?? 0);
    }

    private function spoolBytes(string $file): int
    {
        clearstatcache(true, $file);

        return is_file($file) ? (int) filesize($file) : 0;
    }

    private function pauseClient(string $name): void
    {
        $clients = new Clients($this->store);
        $client = $clients->byName($name) ?? throw new \LogicException("Missing {$name}");
        $settings = $client->settings;
        $settings['paused'] = true;
        $clients->setSettings($client->id, $settings);
    }

    /** @param resource $process */
    private function waitFor(\Closure $condition, mixed $process, float $timeoutS, string $description, ?\Closure $diagnostic = null): void
    {
        $deadline = microtime(true) + $timeoutS;
        while (microtime(true) < $deadline) {
            if ($condition()) {
                return;
            }
            if (!proc_get_status($process)['running']) {
                self::fail("Agent exited while waiting for {$description}; see its agent.log");
            }
            usleep(20_000);
        }
        self::fail("Timed out waiting for {$description}" . ($diagnostic === null ? '' : '; ' . $diagnostic()));
    }

    /** @param resource $process */
    private function killAgentProcess(mixed $process): void
    {
        proc_terminate($process, SIGKILL);
        $deadline = microtime(true) + 5;
        while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
            usleep(20_000);
        }
        proc_close($process);
        $this->agents = array_values(array_filter($this->agents, static fn($agent): bool => $agent !== $process));
    }
}
