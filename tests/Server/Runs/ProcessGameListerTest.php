<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Runs;

use Botfarm\Server\Runs\ProcessGameLister;
use Botfarm\Server\Runs\RunError;
use Botfarm\Server\Store\Record\Project;
use PHPUnit\Framework\TestCase;

final class ProcessGameListerTest extends TestCase
{
    /** @param array<string, mixed> $bot */
    private static function project(array $bot): Project
    {
        return new Project(1, 'nemesis', null, (string) realpath(sys_get_temp_dir()), ['name' => 'nemesis', 'bot' => $bot], new \DateTimeImmutable());
    }

    public function testItRunsTheListCommandInTheRepoWithTheSeedsAndTheEnv(): void
    {
        $script = 'foreach (explode(",", getenv("BOT_SEEDS")) as $s) { echo json_encode(["name" => "2p, seed $s", "data" => [2, (int) $s, getenv("FROM_RUN"), getenv("FROM_MANIFEST"), getcwd()], "seed" => (int) $s]), "\n"; }';
        $project = self::project(['list' => [PHP_BINARY, '-r', $script], 'env' => ['FROM_MANIFEST' => 'm', 'FROM_RUN' => 'overridden']]);

        $games = (new ProcessGameLister())->list($project, '3,9', ['FROM_RUN' => 'r']);

        $cwd = (string) realpath(sys_get_temp_dir());
        self::assertSame([
            ['name' => '2p, seed 3', 'data' => [2, 3, 'r', 'm', $cwd], 'seed' => 3],
            ['name' => '2p, seed 9', 'data' => [2, 9, 'r', 'm', $cwd], 'seed' => 9],
        ], $games);
    }

    public function testACommandThatFailsIsARunError(): void
    {
        $project = self::project(['list' => [PHP_BINARY, '-r', 'fwrite(STDERR, "no kit"); exit(3);']]);

        $this->expectException(RunError::class);
        $this->expectExceptionMessageMatches('/^Listing the games of nemesis failed: .*exit 3.*no kit/');
        (new ProcessGameLister())->list($project, '1', []);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function projectsWithoutAList(): iterable
    {
        yield 'no bot' => [[]];
        yield 'empty' => [['list' => []]];
        yield 'not a list' => [['list' => 'php list.php']];
        yield 'not strings' => [['list' => ['php', 5]]];
    }

    /** @param array<string, mixed> $bot */
    #[\PHPUnit\Framework\Attributes\DataProvider('projectsWithoutAList')]
    public function testAProjectWithoutAListCommand(array $bot): void
    {
        $this->expectException(RunError::class);
        $this->expectExceptionMessage('Project nemesis has no bot.list command; refresh its manifest');
        (new ProcessGameLister())->list(self::project($bot), '1', []);
    }

    public function testAProjectWithAnOddBotSectionOrEnv(): void
    {
        $project = new Project(1, 'p', null, (string) realpath(sys_get_temp_dir()), ['bot' => 'nope'], new \DateTimeImmutable());
        try {
            (new ProcessGameLister())->list($project, '1', []);
            self::fail('no exception');
        } catch (RunError $e) {
            self::assertStringContainsString('has no bot.list', $e->getMessage());
        }
        $odd = self::project(['list' => [PHP_BINARY, '-r', 'echo "";'], 'env' => 'nope']);
        self::assertSame([], (new ProcessGameLister())->list($odd, '1', []));
    }

    public function testParseSkipsBlankLines(): void
    {
        self::assertSame(
            [['name' => 'a', 'data' => [], 'seed' => 1]],
            ProcessGameLister::parse("\n{\"name\":\"a\",\"data\":[],\"seed\":1}\n\n", 'p'),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function badOutput(): iterable
    {
        yield 'noise' => ["PHPUnit 12\n", 'bot.list of p, line 1: not a JSON object: PHPUnit 12'];
        yield 'a list' => ['[1]', 'line 1: not a JSON object: [1]'];
        yield 'no name' => ['{"data":[],"seed":1}', 'line 1: expected {"name": string, "data": list, "seed": int}, got {"data":[],"seed":1}'];
        yield 'empty name' => ['{"name":"","data":[],"seed":1}', 'line 1: expected'];
        yield 'data an object' => ['{"name":"a","data":{"x":1},"seed":1}', 'line 1: expected'];
        yield 'seed a string' => ["{\"name\":\"a\",\"data\":[],\"seed\":1}\n{\"name\":\"b\",\"data\":[],\"seed\":\"2\"}", 'line 2: expected'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('badOutput')]
    public function testParseRejectsWhatIsNotAGame(string $output, string $message): void
    {
        $this->expectException(RunError::class);
        $this->expectExceptionMessage($message);
        ProcessGameLister::parse($output, 'p');
    }
}
