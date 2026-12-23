<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Server\Failures\ReplayCommand;
use PHPUnit\Framework\TestCase;

final class ReplayCommandTest extends TestCase
{
    private const string TEMPLATE = "BOT_SEEDS={seed} {env} composer bot -- --filter '{name}'";

    public function testTheTemplateIsFilledIn(): void
    {
        self::assertSame(
            "BOT_SEEDS=7 BOT_BRANCH=1 BOT_CANT_LOSE=0.5 composer bot -- --filter '5p coop, seed 7'",
            ReplayCommand::of(self::TEMPLATE, 7, '5p coop, seed 7', ['BOT_BRANCH' => '1', 'BOT_CANT_LOSE' => '0.5']),
        );
    }

    public function testWithoutAnEnvironmentNoGapIsLeft(): void
    {
        self::assertSame("BOT_SEEDS=7 composer bot -- --filter '2p'", ReplayCommand::of(self::TEMPLATE, 7, '2p', []));
    }

    public function testNothingInTheValuesReachesTheShell(): void
    {
        self::assertSame(
            "BOT_SEEDS=7 A='x; rm y' B='' composer bot -- --filter 'it'\\''s {seed}'",
            ReplayCommand::of(self::TEMPLATE, 7, "it's {seed}", ['A' => 'x; rm y', 'B' => '']),
        );
    }
}
