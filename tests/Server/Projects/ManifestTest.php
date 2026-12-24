<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Projects;

use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Server\Projects\Manifest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ManifestTest extends TestCase
{
    public function testTheManifestOfThePlanIsValidAndKeptAsItIs(): void
    {
        self::assertSame(ManifestFixtures::nemesis(), Manifest::parse(ManifestFixtures::nemesis()));
    }

    public function testWhatTheFileLeavesOutGetsItsDefault(): void
    {
        self::assertSame([
            'name' => 'tiny',
            'title' => null,
            'requires' => ['php' => null, 'extensions' => [], 'mysql' => null],
            'bundle' => ['exclude' => []],
            'bot' => [
                'list' => ['php', 'list.php'],
                'worker' => ['php', 'work.php'],
                'batch_size' => 10,
                'job_timeout_s' => 1800,
                'worker_budget_mb' => 300,
                'schema_prefix' => 'tiny_bot',
                'env' => [],
                'env_allowed' => [],
            ],
            'results' => ['export_dir' => null, 'tally' => [], 'splits' => [], 'import' => null],
            'replay' => null,
        ], Manifest::parse(ManifestFixtures::minimal()));
    }

    public function testNullsAreTheSameAsLeavingOut(): void
    {
        $m = ManifestFixtures::minimal();
        $m['requires'] = ['php' => null, 'mysql' => null];
        $m['results'] = ['export_dir' => null];
        $m['title'] = null;
        self::assertSame(Manifest::parse(ManifestFixtures::minimal()), Manifest::parse($m));
    }

    /**
     * @param callable(array<string, mixed>): array<string, mixed> $break
     */
    #[DataProvider('invalid')]
    public function testEveryInvalidManifestSaysWhatIsWrongAndWhere(callable $break, string $message): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage($message);
        Manifest::parse($break(ManifestFixtures::nemesis()));
    }

    /** @return iterable<string, array{callable, string}> */
    public static function invalid(): iterable
    {
        $set = static fn(string $path, mixed $value): \Closure => static function (array $m) use ($path, $value): array {
            $ref = &$m;
            foreach (explode('.', $path) as $key) {
                $ref = &$ref[$key];
            }
            $ref = $value;

            return $m;
        };
        $drop = static fn(string $path): \Closure => static function (array $m) use ($path): array {
            $keys = explode('.', $path);
            $last = array_pop($keys);
            $ref = &$m;
            foreach ($keys as $key) {
                $ref = &$ref[$key];
            }
            unset($ref[$last]);

            return $m;
        };

        yield 'not an object' => [static fn(array $m): array => ['x'], 'botfarm.json: expected an object, got an array'];
        yield 'unknown top-level key' => [$set('jobs', 1), 'botfarm.json: unknown key jobs'];
        yield 'unknown key in bot' => [$set('bot.job_timeout', 5), 'botfarm.json.bot: unknown key job_timeout'];
        yield 'unknown key in results' => [$set('results.export', 'x'), 'botfarm.json.results: unknown key export'];
        yield 'unknown key in requires' => [$set('requires.python', '3'), 'botfarm.json.requires: unknown key python'];
        yield 'unknown key in bundle' => [$set('bundle.include', []), 'botfarm.json.bundle: unknown key include'];
        yield 'no name' => [$drop('name'), 'botfarm.json.name: missing'];
        yield 'name with capitals' => [$set('name', 'Nemesis'), 'botfarm.json.name: "Nemesis" doesn\'t match'];
        yield 'name with a slash' => [$set('name', 'a/b'), 'botfarm.json.name: "a/b" doesn\'t match'];
        yield 'name is a number' => [$set('name', 5), 'botfarm.json.name: expected a string, got 5'];
        yield 'empty title' => [$set('title', '  '), 'botfarm.json.title: must not be empty'];
        yield 'title is a list' => [$set('title', ['x']), 'botfarm.json.title: expected a string, got an array'];
        yield 'requires is a string' => [$set('requires', '8.4'), 'botfarm.json.requires: expected an object, got "8.4"'];
        yield 'php constraint unreadable' => [$set('requires.php', 'latest'), 'botfarm.json.requires.php: expected a version like "8.4" or ">=8.4", got "latest"'];
        yield 'php constraint a number' => [$set('requires.php', 8.4), 'botfarm.json.requires.php: expected a string, got 8.4'];
        yield 'mysql constraint unreadable' => [$set('requires.mysql', '8.x'), 'botfarm.json.requires.mysql: expected a version'];
        yield 'extensions not a list' => [$set('requires.extensions', 'mysqli'), 'botfarm.json.requires.extensions: expected an array, got "mysqli"'];
        yield 'extension with a space' => [$set('requires.extensions', ['my sql']), 'botfarm.json.requires.extensions[0]: "my sql" doesn\'t match'];
        yield 'exclude not a list' => [$set('bundle.exclude', 'img/'), 'botfarm.json.bundle.exclude: expected an array'];
        yield 'exclude absolute' => [$set('bundle.exclude', ['/etc']), 'botfarm.json.bundle.exclude[0]: "/etc" must be a path inside the repo'];
        yield 'exclude a pathspec magic' => [$set('bundle.exclude', [':(top)x']), 'botfarm.json.bundle.exclude[0]: ":(top)x" must be a path inside the repo'];
        yield 'exclude climbing out' => [$set('bundle.exclude', ['img/../../x']), 'must be a path inside the repo'];
        yield 'exclude empty' => [$set('bundle.exclude', ['']), 'botfarm.json.bundle.exclude[0]: must not be empty'];
        yield 'no bot' => [$drop('bot'), 'botfarm.json.bot: missing'];
        yield 'bot is a list' => [$set('bot', ['php']), 'botfarm.json.bot: expected an object, got an array'];
        yield 'no list command' => [$drop('bot.list'), 'botfarm.json.bot.list: missing'];
        yield 'list command is a string' => [$set('bot.list', 'php vendor/bin/botfarm-kit list'), 'botfarm.json.bot.list: expected an array, got "php vendor/bin/botfarm-kit list"'];
        yield 'list command empty' => [$set('bot.list', []), 'botfarm.json.bot.list: must name a program'];
        yield 'worker command with a number' => [$set('bot.worker', ['php', 5]), 'botfarm.json.bot.worker[1]: expected a string, got 5'];
        yield 'worker command with an empty part' => [$set('bot.worker', ['php', '']), 'botfarm.json.bot.worker[1]: must not be empty'];
        yield 'no worker' => [$drop('bot.worker'), 'botfarm.json.bot.worker: missing'];
        yield 'batch size zero' => [$set('bot.batch_size', 0), 'botfarm.json.bot.batch_size: expected at least 1, got 0'];
        yield 'batch size a string' => [$set('bot.batch_size', '10'), 'botfarm.json.bot.batch_size: expected an integer, got "10"'];
        yield 'batch size a fraction' => [$set('bot.batch_size', 2.5), 'botfarm.json.bot.batch_size: expected an integer, got 2.5'];
        yield 'timeout negative' => [$set('bot.job_timeout_s', -1), 'botfarm.json.bot.job_timeout_s: expected at least 1, got -1'];
        yield 'budget zero' => [$set('bot.worker_budget_mb', 0), 'botfarm.json.bot.worker_budget_mb: expected at least 1, got 0'];
        yield 'no schema prefix' => [$drop('bot.schema_prefix'), 'botfarm.json.bot.schema_prefix: missing'];
        yield 'schema prefix with a dash' => [$set('bot.schema_prefix', 'bga-harness'), 'botfarm.json.bot.schema_prefix: "bga-harness" doesn\'t match'];
        yield 'schema prefix too long' => [$set('bot.schema_prefix', str_repeat('a', 41)), 'botfarm.json.bot.schema_prefix'];
        yield 'env not an object' => [$set('bot.env', ['A=1']), 'botfarm.json.bot.env: expected an object, got an array'];
        yield 'env key in lower case' => [$set('bot.env', ['harness' => '0']), 'botfarm.json.bot.env: bad key "harness"'];
        yield 'env value a number' => [$set('bot.env', ['HARNESS_TRACE' => 0]), 'botfarm.json.bot.env.HARNESS_TRACE: expected a string, got 0'];
        yield 'env_allowed bad name' => [$set('bot.env_allowed', ['bot_branch']), 'botfarm.json.bot.env_allowed[0]: "bot_branch" doesn\'t match'];
        yield 'results is a list' => [$set('results', ['x']), 'botfarm.json.results: expected an object, got an array'];
        yield 'export dir absolute' => [$set('results.export_dir', '/tmp/x'), 'botfarm.json.results.export_dir: "/tmp/x" must be a path inside the repo'];
        yield 'export dir a number' => [$set('results.export_dir', 5), 'botfarm.json.results.export_dir: expected a string, got 5'];
        yield 'tally not a list' => [$set('results.tally', 'round'), 'botfarm.json.results.tally: expected an array, got "round"'];
        yield 'tally with an empty key' => [$set('results.tally', ['round', ' ']), 'botfarm.json.results.tally[1]: must not be empty'];
        yield 'splits is a list' => [$set('results.splits', ['a == 1']), 'botfarm.json.results.splits: expected an object, got an array'];
        yield 'split not a string' => [$set('results.splits', ['Branches' => true]), 'botfarm.json.results.splits.Branches: expected a string, got true'];
        yield 'split empty' => [$set('results.splits', ['Branches' => '']), 'botfarm.json.results.splits.Branches: must not be empty'];
        yield 'import not an object' => [$set('results.import', 'x'), 'botfarm.json.results.import: expected an object, got "x"'];
        yield 'import unknown key' => [$set('results.import.nam', 'x'), 'botfarm.json.results.import: unknown key nam'];
        yield 'import name missing' => [$drop('results.import.name'), 'botfarm.json.results.import.name: missing'];
        yield 'import name empty' => [$set('results.import.name', ' '), 'botfarm.json.results.import.name: must not be empty'];
        yield 'import name without a field' => [$set('results.import.name', 'seed 7'), 'botfarm.json.results.import.name: must name the game from the line\'s fields'];
        yield 'import data missing' => [$drop('results.import.data'), 'botfarm.json.results.import.data: missing'];
        yield 'import label of a field the name lacks' => [$set('results.import.labels', ['option' => ['1' => 'Base']]), 'botfarm.json.results.import.labels.option: the name has no {option}'];
        yield 'import label not a string' => [$set('results.import.labels', ['variant' => ['a' => 1]]), 'botfarm.json.results.import.labels.variant.a: expected a string, got 1'];
        yield 'import labels not an object' => [$set('results.import.labels', 'x'), 'botfarm.json.results.import.labels: expected an object, got "x"'];
        yield 'import data key odd' => [$set('results.import.data', ['play ers']), 'botfarm.json.results.import.data[0]'];
        yield 'split unreadable' => [$set('results.splits', ['Branches' => 'branch > 1']), 'botfarm.json.results.splits.Branches: expected `key.path == value`'];
        yield 'replay empty' => [$set('replay', ''), 'botfarm.json.replay: must not be empty'];
        yield 'replay a list' => [$set('replay', ['composer', 'bot']), 'botfarm.json.replay: expected a string, got an array'];
    }
}
