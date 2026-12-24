<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Projects;

/** The manifest of §4.1, as a game repo would write it. */
final class ManifestFixtures
{
    /** @return array<string, mixed> */
    public static function nemesis(): array
    {
        return [
            'name' => 'nemesis',
            'title' => 'Nemesis: Retaliation',
            'requires' => ['php' => '>=8.4', 'extensions' => ['mysqli', 'mbstring'], 'mysql' => '8.4'],
            'bundle' => ['exclude' => ['img/', 'doc/', 'tools/bot-runs/', 'tools/bga-client/', 'node_modules/']],
            'bot' => [
                'list' => ['php', 'vendor/bin/botfarm-kit', 'list', '--test', 'BgaTools\\Tests\\Game\\RandomPlayTest', '--provider', 'games', '--seed-arg', '2'],
                'worker' => ['php', 'vendor/bin/phpunit', '-c', 'tools/tests/phpunit.xml', '--group', 'bot', '--filter', 'RandomPlayTest', '--do-not-cache-result', '--no-progress'],
                'batch_size' => 10,
                'job_timeout_s' => 1800,
                'worker_budget_mb' => 300,
                'schema_prefix' => 'bga_harness_nemesis_bot',
                'env' => ['HARNESS_TRACE' => '0', 'XDEBUG_MODE' => 'off'],
                'env_allowed' => ['BOT_CANT_LOSE', 'BOT_BRANCH', 'HARNESS_SNAPSHOTS', 'HARNESS_KEEP_DB'],
            ],
            'results' => [
                'export_dir' => 'tools/bot-runs',
                'tally' => ['round', 'end'],
                'splits' => ['Branches' => 'branch.index != null', "Can't-lose" => 'branch == null && cantLose == true'],
                'import' => ['name' => '{players}p {variant}, seed {seed}', 'data' => ['players', 'variant', 'seed'], 'labels' => []],
            ],
            'replay' => "BOT_SEEDS={seed} {env} composer bot -- --filter '{name},'",
        ];
    }

    /** @return array<string, mixed> only what has no default */
    public static function minimal(): array
    {
        return [
            'name' => 'tiny',
            'bot' => ['list' => ['php', 'list.php'], 'worker' => ['php', 'work.php'], 'schema_prefix' => 'tiny_bot'],
        ];
    }
}
