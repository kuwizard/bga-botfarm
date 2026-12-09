<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use Botfarm\Agent\Agent;
use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Config\StatusFile;
use Botfarm\Agent\Events;
use Botfarm\Agent\Http\CurlHttp;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\Metrics\MetricsCollector;
use Botfarm\Agent\Runtime\SystemRuntime;
use Botfarm\Agent\System\LocalSystem;
use Botfarm\Agent\Workers\Outbox;
use Botfarm\Agent\Workers\Pool;
use Botfarm\Agent\Workers\Work;
use Botfarm\Agent\Workspace\Workspaces;
use Botfarm\Common\Log;
use Botfarm\Common\SystemClock;

$client = getenv('BOTFARM_TEST_CLIENT');
$root = getenv('BOTFARM_TEST_ROOT');
$server = getenv('BOTFARM_TEST_SERVER');
if (!is_string($client) || !is_string($root) || !is_string($server)) {
    fwrite(STDERR, "Missing test agent configuration\n");
    exit(2);
}

$clock = new SystemClock();
$system = new LocalSystem();
$hostname = gethostname();
$host = new HostInfo(
    $hostname === false ? 'farm-test' : $hostname,
    PHP_OS_FAMILY === 'Darwin' ? 'mac' : 'linux',
    php_uname('m'),
    false,
    1,
    1,
    4096,
    PHP_VERSION,
    get_loaded_extensions(),
    '8.4.4',
);
$log = new Log("{$root}/agent.log", $clock);
$api = new ServerApi(new CurlHttp(), $server, "token-{$client}", 'integration');
$metrics = new MetricsCollector($system, "{$root}/workspaces", static fn(): array => [], static fn(): ?int => null);
$workspaces = new Workspaces("{$root}/workspaces", $system, $api, $log);
$outbox = new Outbox("{$root}/spool/results.jsonl");
$pool = new Pool("{$root}/spool/batches", "{$root}/logs/workers", $client, $outbox, $system, $clock, $log, $metrics->rssMb(...));
$work = new Work($pool, $outbox, $workspaces, $api, $host, $clock, $log);
$agent = new Agent(
    $api,
    $metrics,
    new Events(),
    new StatusFile("{$root}/status.json"),
    new SystemRuntime(),
    $clock,
    $log,
    workspaces: $workspaces,
    work: $work,
);

exit($agent->run());
