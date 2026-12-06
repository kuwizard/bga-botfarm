<?php

declare(strict_types=1);

namespace Botfarm\Tests\Kit;

use Botfarm\Kit\Cli;
use Botfarm\Tests\Kit\Fixtures\FakeBotGame;
use PHPUnit\Framework\TestCase;

final class CliTest extends TestCase
{
    use KitEnv;

    private const TEST = 'Botfarm\\Tests\\Kit\\Fixtures\\FakeBotGame';

    /**
     * @param list<string> $args
     * @return array{int, string, string}
     */
    private function kit(array $args, ?string $cwd = null): array
    {
        $out = fopen('php://memory', 'w+');
        $err = fopen('php://memory', 'w+');
        self::assertNotFalse($out);
        self::assertNotFalse($err);
        $code = Cli::main(['botfarm-kit', ...$args], [], $cwd ?? $this->repo(), $out, $err);
        rewind($out);
        rewind($err);

        return [$code, (string) stream_get_contents($out), (string) stream_get_contents($err)];
    }

    /** A game repo whose vendor/autoload.php is there (the fixture class is loaded by this repo's own). */
    private function repo(): string
    {
        $repo = $this->dir() . '/repo';
        if (!is_dir($repo . '/vendor')) {
            mkdir($repo . '/vendor', 0777, true);
            file_put_contents($repo . '/vendor/autoload.php', "<?php\n");
        }

        return $repo;
    }

    public function testItListsTheGamesOfTheProviderWithTheirSeed(): void
    {
        $this->env('BOT_SEEDS', '7,9');

        [$code, $out, $err] = $this->kit(['list', '--test', self::TEST, '--provider', 'games', '--seed-arg', '2']);

        self::assertSame([0, ''], [$code, $err]);
        $lines = explode("\n", rtrim($out));
        self::assertCount(4, $lines);
        self::assertSame('{"name":"1p standard, seed 7","data":[1,"standard",7],"seed":7}', $lines[0]);
        self::assertSame('{"name":"5p standard, seed 9","data":[5,"standard",9],"seed":9}', $lines[3]);
    }

    public function testALeadingBackslashOnTheClassIsFine(): void
    {
        [$code] = $this->kit(['list', '--test', '\\' . self::TEST, '--provider', 'games', '--seed-arg', '2']);

        self::assertSame(0, $code);
    }

    public function testItNeedsTheListCommand(): void
    {
        self::assertSame(1, $this->kit([])[0]);
        [$code, , $err] = $this->kit(['run']);
        self::assertSame(1, $code);
        self::assertStringContainsString('usage: botfarm-kit list', $err);
    }

    /** @return iterable<string, array{list<string>, string}> */
    public static function badOptions(): iterable
    {
        yield 'unknown' => [['--nope', 'x'], 'unknown option --nope'];
        yield 'no value' => [['--test'], '--test needs a value'];
        yield 'missing provider' => [['--test', 'A', '--seed-arg', '2'], '--provider is required'];
        yield 'missing test' => [['--provider', 'games', '--seed-arg', '2'], '--test is required'];
        yield 'missing seed arg' => [['--test', 'A', '--provider', 'games'], '--seed-arg is required'];
        yield 'seed arg not a number' => [['--test', 'A', '--provider', 'games', '--seed-arg', 'x'], 'expected the index'];
        yield 'seed arg negative' => [['--test', 'A', '--provider', 'games', '--seed-arg', '-1'], 'expected the index'];
    }

    /** @param list<string> $options */
    #[\PHPUnit\Framework\Attributes\DataProvider('badOptions')]
    public function testBadOptionsAreExplained(array $options, string $message): void
    {
        [$code, $out, $err] = $this->kit(['list', ...$options]);

        self::assertSame([1, ''], [$code, $out]);
        self::assertStringContainsString($message, $err);
    }

    public function testItNeedsToRunInAGameRepo(): void
    {
        [$code, , $err] = $this->kit(['list', '--test', self::TEST, '--provider', 'games', '--seed-arg', '2'], $this->dir());

        self::assertSame(1, $code);
        self::assertStringContainsString('vendor/autoload.php: not found', $err);
    }

    public function testAnUnknownClassIsExplained(): void
    {
        [$code, , $err] = $this->kit(['list', '--test', 'No\\Such\\Test', '--provider', 'games', '--seed-arg', '2']);

        self::assertSame(1, $code);
        self::assertStringContainsString('No\\Such\\Test: class not found', $err);
    }

    public function testTheProviderMustBeAStaticMethod(): void
    {
        foreach (['missing', 'notStatic'] as $method) {
            [$code, , $err] = $this->kit(['list', '--test', self::TEST, '--provider', $method, '--seed-arg', '2']);

            self::assertSame(1, $code);
            self::assertStringContainsString("{$method}: not a static method", $err);
        }
    }

    public function testTheSeedMustBeAnIntegerInEveryDataSet(): void
    {
        [$code, , $err] = $this->kit(['list', '--test', self::TEST, '--provider', 'noSeed', '--seed-arg', '0']);

        self::assertSame(1, $code);
        self::assertStringContainsString('the data set "one" has no integer at index 0', $err);
    }

    public function testTheBinaryRunsInAGameRepoWithNoOtherAutoloader(): void
    {
        $repo = $this->repo();
        // The game's own autoloader, which knows the game's test class and nothing of the kit
        file_put_contents($repo . '/vendor/autoload.php', "<?php\nrequire " . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ";\n");
        $bin = dirname(__DIR__, 2) . '/packages/bot-kit/bin/botfarm-kit';

        $out = (string) shell_exec('cd ' . escapeshellarg($repo) . ' && BOT_SEEDS=2 php ' . escapeshellarg($bin)
            . ' list --test ' . escapeshellarg(self::TEST) . ' --provider games --seed-arg 2');

        self::assertSame(
            ['{"name":"1p standard, seed 2","data":[1,"standard",2],"seed":2}', '{"name":"5p standard, seed 2","data":[5,"standard",2],"seed":2}'],
            explode("\n", rtrim($out)),
        );
        self::assertSame(FakeBotGame::class, self::TEST);
    }
}
