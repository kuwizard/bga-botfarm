<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common\Protocol;

/** A valid wire form of every body in PROTOCOL.md §4.2–§4.3, as the other side would send it. */
final class Fixtures
{
    public const string SHA = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** @return array<string, mixed> */
    public static function enroll(): array
    {
        return [
            'enroll_token' => 'tok-123',
            'name' => 'attic-laptop',
            'location' => 'attic',
            'hostname' => 'DESKTOP-1',
            'os' => 'Linux',
            'arch' => 'x86_64',
            'wsl' => true,
            'cpus' => 8,
            'threads' => 16,
            'mem_total_mb' => 7900,
            'php_version' => '8.4.14',
            'php_extensions' => ['mysqli', 'mbstring'],
            'mysql_version' => '8.4.4',
            'agent_version' => '0.1.0',
        ];
    }

    /** @return array<string, mixed> */
    public static function info(): array
    {
        return array_diff_key(self::enroll(), array_flip(['enroll_token', 'name', 'location', 'agent_version']));
    }

    /** @return array<string, mixed> */
    public static function metrics(): array
    {
        return [
            'cpu_pct' => 87.5,
            'load1' => 15.25,
            'mem_total_mb' => 7900,
            'mem_avail_mb' => 2100,
            'swap_total_mb' => 2048,
            'swap_used_mb' => 0,
            'disk_free_mb' => 40000,
            'php_rss_mb' => 2870,
            'mysql_rss_mb' => 1650,
            'workers' => 16,
            'host' => ['mem_avail_mb' => 3000, 'mem_total_mb' => 16000],
        ];
    }

    /** @return array<string, mixed> */
    public static function heartbeat(): array
    {
        return [
            'agent_version' => '0.1.0',
            'state' => 'working',
            'metrics' => self::metrics(),
            'held' => [81234, 81235],
            'running' => [['job' => 81234, 'pid' => 4242, 'rss_mb' => 143.5, 'started_at' => '2026-12-05T12:00:00Z']],
            'projects_ready' => [['project' => 'nemesis', 'code' => 'a1b2c3d4e5+0f9e8d7c']],
            'events' => [['time' => '2026-12-05T12:00:01Z', 'level' => 'warn', 'kind' => 'mem_low', 'text' => 'Backing off']],
            'spooled' => 0,
            'rate_per_min' => 3.5,
        ];
    }

    /** @return array<string, mixed> */
    public static function heartbeatReply(): array
    {
        return [
            'server_time' => '2026-12-05T12:00:02Z',
            'settings' => [
                'max_workers' => null,
                'projects' => ['*'],
                'paused' => false,
                'mem_floor_pct' => 12,
                'offline_buffer_min' => 60,
                'batch_size_override' => 5,
                'worker_budget_mb' => 300,
                'auto_update' => false,
                'power_off' => 'sleep',
                'off_after_min' => 15,
                'starts' => '08:00',
                'starts_zone' => 'Europe/London',
            ],
            'commands' => [
                ['id' => 7, 'kind' => 'cancel_jobs', 'args' => ['jobs' => [81234]]],
                ['id' => 8, 'kind' => 'drain', 'args' => []],
            ],
            'agent_target' => ['version' => '0.2.0', 'sha256' => self::SHA],
        ];
    }

    /** @return array<string, mixed> */
    public static function lease(): array
    {
        return ['want' => 40, 'projects_ready' => [['project' => 'nemesis', 'code' => 'a1b2c3d4e5']]];
    }

    /** @return array<string, mixed> */
    public static function leaseReply(): array
    {
        $file = fn(string $url) => ['url' => $url, 'sha256' => self::SHA, 'bytes' => 1234];

        return [
            'jobs' => [[
                'job' => 81234,
                'run' => 'nemesis/20261205-120110',
                'project' => 'nemesis',
                'code' => 'a1b2c3d4e5',
                'name' => '5p coop, seed 7',
                'data' => [5, 'coop', 7],
                'seed' => 7,
                'env' => ['BOT_CANT_LOSE' => '0.5'],
                'batch_size' => 10,
                'job_timeout_s' => 1800,
                'attempt' => 1, 'priority' => 5, 'weight' => 2.5,
            ]],
            'bundles' => [
                'nemesis/a1b2c3d4e5' => [
                    'src' => $file('/api/agent/bundle/nemesis/a1b2c3d4e5/src.tar.gz'),
                    'vendor' => $file('/api/agent/bundle/vendor/abc.tar.gz'),
                ],
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function failure(): array
    {
        return [
            'kind' => 'exception',
            'class' => 'LogicException',
            'message' => 'Nothing to pick from',
            'frame' => 'modules/php/Actions/RevealPlayerObjectives.php:88',
            'check' => null,
            'move' => 107,
            'moves_tail' => ['actPass', 'actPick 3'],
            'args' => ['_private' => ['active' => true]],
            'trace' => ['request 1'],
            'text' => "LogicException: Nothing to pick from\n…",
        ];
    }

    /** @return array<string, mixed> */
    public static function entry(string $result): array
    {
        return ['time' => '2026-12-05T12:00:00+00:00', 'run' => '20261205-120110', 'seed' => 7, 'result' => $result, 'round' => 3];
    }

    /** @return array<string, mixed> */
    public static function results(): array
    {
        return ['results' => [
            [
                'job' => 81234, 'attempt' => 1, 'status' => 'pass', 'entry' => self::entry('pass'),
                'peak_mb' => 143.25, 'rss_mb' => 150.5, 'duration_ms' => 23411, 'finished_at' => '2026-12-05T12:00:23Z',
            ],
            [
                'job' => 81235, 'attempt' => 1, 'status' => 'fail', 'entry' => self::entry('fail'),
                'failure' => self::failure(), 'finished_at' => '2026-12-05T12:00:24Z',
            ],
            [
                'job' => 81236, 'attempt' => 2, 'status' => 'error',
                'error' => ['kind' => 'crash', 'text' => 'PHP Fatal error'], 'finished_at' => '2026-12-05T12:00:25Z',
            ],
            ['job' => 81237, 'attempt' => 1, 'status' => 'cancelled', 'finished_at' => '2026-12-05T12:00:26Z'],
        ]];
    }

    /** @return array<string, mixed> */
    public static function kitResult(): array
    {
        return [
            'job' => 81234, 'status' => 'fail', 'entry' => self::entry('fail'), 'failure' => self::failure(),
            'peak_mb' => 143.2, 'duration_ms' => 23411,
        ];
    }
}
