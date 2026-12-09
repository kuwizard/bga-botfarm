<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Scheduler;

use Botfarm\Common\Requirements;
use Botfarm\Server\Scheduler\ProjectRules;
use Botfarm\Server\Store\Record\Project;
use Botfarm\Server\Store\StoreException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The manifest values the scheduler reads (§4.1), and `requires` against a client's info. */
final class ProjectRulesTest extends TestCase
{
    /** @param array<string, mixed> $manifest */
    private static function project(array $manifest): Project
    {
        return new Project(1, 'nemesis', null, '/repo', $manifest, new \DateTimeImmutable());
    }

    public function testReadsTheManifest(): void
    {
        $rules = ProjectRules::of(self::project([
            'requires' => ['php' => '>=8.4', 'extensions' => ['mysqli'], 'mysql' => '8.4'],
            'bot' => ['batch_size' => 10, 'job_timeout_s' => 1800, 'worker_budget_mb' => 450],
            'results' => ['tally' => ['round', 'end', 'winner']],
        ]));

        self::assertSame([10, 1800, 450, ['round', 'end', 'winner']], [$rules->batchSize, $rules->jobTimeoutS, $rules->workerBudgetMb, $rules->compareKeys]);
        self::assertEquals(new Requirements('>=8.4', ['mysqli'], '8.4'), $rules->requires);
    }

    public function testDefaults(): void
    {
        $rules = ProjectRules::of(self::project(['bot' => ['batch_size' => 1, 'job_timeout_s' => 1, 'worker_budget_mb' => 300], 'results' => ['tally' => []]]));

        self::assertEquals(new Requirements(), $rules->requires);
        self::assertSame(ProjectRules::DEFAULT_COMPARE, $rules->compareKeys);
        self::assertSame(['round', 'end'], ProjectRules::of(self::project(['bot' => ['batch_size' => 1, 'job_timeout_s' => 1, 'worker_budget_mb' => 300]]))->compareKeys);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function bad(): iterable
    {
        $bot = ['batch_size' => 10, 'job_timeout_s' => 60, 'worker_budget_mb' => 300];
        yield 'no bot' => [[], 'bot is missing'];
        yield 'batch 0' => [['bot' => ['batch_size' => 0, 'job_timeout_s' => 60]], 'bot.batch_size is not a positive integer'];
        yield 'timeout text' => [['bot' => ['batch_size' => 1, 'job_timeout_s' => '60']], 'bot.job_timeout_s is not a positive integer'];
        yield 'budget zero' => [['bot' => ['batch_size' => 1, 'job_timeout_s' => 60, 'worker_budget_mb' => 0]], 'bot.worker_budget_mb is not a positive integer'];
        yield 'requires list' => [['bot' => $bot, 'requires' => 'php'], 'requires is not an object'];
        yield 'php number' => [['bot' => $bot, 'requires' => ['php' => 8.4]], 'requires has a value of the wrong type'];
        yield 'mysql number' => [['bot' => $bot, 'requires' => ['mysql' => 8]], 'requires has a value of the wrong type'];
        yield 'extensions map' => [['bot' => $bot, 'requires' => ['extensions' => ['a' => 'mysqli']]], 'requires has a value of the wrong type'];
        yield 'extensions ints' => [['bot' => $bot, 'requires' => ['extensions' => [1]]], 'requires has a value of the wrong type'];
        yield 'tally text' => [['bot' => $bot, 'results' => ['tally' => 'round']], 'results.tally is not a list of keys'];
        yield 'tally ints' => [['bot' => $bot, 'results' => ['tally' => [1]]], 'results.tally is not a list of keys'];
    }

    /** @param array<string, mixed> $manifest */
    #[DataProvider('bad')]
    public function testBadManifestsAreTheServersFault(array $manifest, string $message): void
    {
        $this->expectException(StoreException::class);
        $this->expectExceptionMessage("projects.manifest of nemesis: {$message}");
        ProjectRules::of(self::project($manifest));
    }

    /** @return iterable<string, array{string, string, bool}> */
    public static function versions(): iterable
    {
        yield '>= equal' => ['8.4.0', '>=8.4', true];
        yield '>= above' => ['8.5.1', '>=8.4', true];
        yield '>= below' => ['8.3.20', '>=8.4', false];
        yield '>' => ['8.4.0', '>8.4', true];
        yield '> equal' => ['8.4', '>8.4', false];
        yield '<' => ['8.3.9', '<8.4', true];
        yield '<=' => ['8.4', '<=8.4', true];
        yield '=' => ['8.4', '=8.4', true];
        yield '==' => ['8.4.1', '== 8.4', false];
        yield '!=' => ['8.4.1', '!=8.4', true];
        yield 'bare major' => ['8.4.4', '8.4', true];
        yield 'bare exact' => ['8.4', '8.4', true];
        yield 'bare other' => ['8.0.40', '8.4', false];
        yield 'bare not a prefix' => ['8.40.1', '8.4', false];
        yield 'distro suffix' => ['8.4.4-0ubuntu1', '>=8.4', true];
        yield 'bad constraint' => ['8.4.4', '~8.4', false];
        yield 'bad version' => ['unknown', '>=8.4', false];
    }

    #[DataProvider('versions')]
    public function testSatisfies(string $version, string $constraint, bool $expected): void
    {
        self::assertSame($expected, Requirements::satisfies($version, $constraint));
    }

    public function testUnmetBy(): void
    {
        $requires = new Requirements('>=8.4', ['mysqli', 'mbstring'], '8.4');
        $info = ['php_version' => '8.4.14', 'php_extensions' => ['MySQLi', 'mbstring'], 'mysql_version' => '8.4.4'];

        self::assertNull($requires->unmetBy($info));
        self::assertSame('PHP 8.3.0 does not meet >=8.4', $requires->unmetBy(['php_version' => '8.3.0'] + $info));
        self::assertSame('PHP unknown does not meet >=8.4', $requires->unmetBy(['php_version' => null] + $info));
        self::assertSame('missing PHP extensions: mbstring', $requires->unmetBy(['php_extensions' => ['mysqli', 7]] + $info));
        self::assertSame('missing PHP extensions: mysqli, mbstring', $requires->unmetBy(['php_extensions' => 'all'] + $info));
        self::assertSame('MySQL none does not meet 8.4', $requires->unmetBy(['mysql_version' => null] + $info));
        self::assertSame('MySQL 9.0.1 does not meet 8.4', $requires->unmetBy(['mysql_version' => '9.0.1'] + $info));
        self::assertNull((new Requirements())->unmetBy([]));
    }
}
