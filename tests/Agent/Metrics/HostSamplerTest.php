<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Metrics;

use Botfarm\Agent\Metrics\HostSampler;
use Botfarm\Common\FrozenClock;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

final class HostSamplerTest extends TestCase
{
    private const string POWERSHELL = 'powershell.exe -NoProfile -Command (Get-CimInstance Win32_OperatingSystem) | Select FreePhysicalMemory,TotalVisibleMemorySize | ConvertTo-Json';

    public function testSamplesOnceAMinuteWithoutBlocking(): void
    {
        $system = new FakeSystem();
        $system->commands[self::POWERSHELL] = FakeSystem::fixture('linux/powershell.json');
        $clock = new FrozenClock();
        $sampler = new HostSampler($system, $clock);

        $first = $sampler->current();
        self::assertNull($first);
        self::assertCount(1, $system->captures);
        $second = $sampler->current(); // still running: no second one, no wait
        self::assertNull($second);

        $system->captures[0]->done = true;
        $clock->advance(2);
        $third = $sampler->current();
        self::assertSame(5120, $third?->memAvailMb);
        self::assertCount(1, $system->captures); // 2 s after the start: not due

        $clock->advance(HostSampler::EVERY_S);
        $fourth = $sampler->current();
        self::assertSame(5120, $fourth?->memAvailMb); // the old value stays while the new sample runs
        self::assertCount(2, $system->captures);
    }

    public function testAFailedSampleClearsTheValue(): void
    {
        $system = new FakeSystem(); // powershell.exe "not found"
        $clock = new FrozenClock();
        $sampler = new HostSampler($system, $clock);
        $sampler->current();
        $system->captures[0]->done = true;

        self::assertNull($sampler->current());
    }
}
