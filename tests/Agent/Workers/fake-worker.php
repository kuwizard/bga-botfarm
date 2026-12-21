<?php

// A worker for the pool's tests: plays BOTFARM_JOBS the way each game's data says, and writes
// BOTFARM_RESULTS as the kit does.
//
// data: ["pass"], ["slow"] (a second, then passes), ["fail"], ["crash"], ["hang"], ["stubborn"] (hangs and ignores SIGTERM),
// ["junk"] (bad lines before its result), ["spam"] (6 MB of output, then hangs)

declare(strict_types=1);

$results = (string) getenv('BOTFARM_RESULTS');

$lines = file((string) getenv('BOTFARM_JOBS'), FILE_IGNORE_NEW_LINES);

foreach ($lines === false ? [] : $lines as $line) {
    $job = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $how = $job['data'][0];
    echo "playing {$job['name']}\n";
    if ($how === 'crash') {
        echo "boom\n";
        exit(255);
    }
    if ($how === 'stubborn') {
        pcntl_signal(SIGTERM, SIG_IGN);
        echo "ignoring SIGTERM\n";
    }
    if ($how === 'spam') {
        echo str_repeat(str_repeat('x', 1023) . "\n", 6 * 1024), "the end of the spam\n";
    }
    if (in_array($how, ['hang', 'stubborn', 'spam'], true)) {
        sleep(60);
    }
    if ($how === 'slow') {
        sleep(1);
    }
    $status = $how === 'fail' ? 'fail' : 'pass';
    $env = [];
    foreach (['BOT_RUN', 'BOT_CODE', 'HARNESS_DB_SCHEMA', 'HARNESS_TRACE', 'BOT_CANT_LOSE', 'BOTFARM_CLIENT'] as $name) {
        $env[$name] = getenv($name);
    }
    $failure = $status === 'pass' ? null : [
        'kind' => 'exception', 'class' => 'LogicException', 'message' => 'Nothing to pick from', 'frame' => null,
        'check' => null, 'move' => 3, 'moves_tail' => [], 'args' => null, 'trace' => [], 'text' => 'full text',
    ];
    if ($how === 'junk') {
        file_put_contents($results, "not json\n{\"job\": 999999, \"status\": \"pass\", \"entry\": {\"seed\": 1, \"result\": \"pass\"}, \"failure\": null, \"peak_mb\": 1, \"duration_ms\": 1}\n", FILE_APPEND);
    }
    file_put_contents($results, json_encode([
        'job' => $job['job'], 'status' => $status,
        'entry' => ['seed' => $job['data'][1] ?? $job['job'], 'result' => $status, 'env' => $env, 'cwd' => getcwd()],
        'failure' => $failure, 'peak_mb' => 12.5, 'duration_ms' => 7,
    ]) . "\n", FILE_APPEND | LOCK_EX);
}
