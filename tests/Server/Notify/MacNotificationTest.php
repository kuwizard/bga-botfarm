<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Notify;

use Botfarm\Common\FrozenClock;
use Botfarm\Server\Notify\MacNotification;
use Botfarm\Tests\Server\Service\FakeOs;
use PHPUnit\Framework\TestCase;

final class MacNotificationTest extends TestCase
{
    private FakeOs $os;

    protected function setUp(): void
    {
        $this->os = new FakeOs(new FrozenClock('2026-12-05T12:00:00Z'));
        $this->os->programs['osascript'] = '/usr/bin/osascript';
    }

    public function testTheTextsAreArgumentsNotScript(): void
    {
        self::assertNull((new MacNotification($this->os))->send('Run finished', '- "quoted" \\ & done'));

        self::assertSame([[
            '/usr/bin/osascript', '-e', 'on run argv', '-e', 'display notification (item 2 of argv) with title (item 1 of argv)', '-e', 'end run',
            'Botfarm: Run finished', '- "quoted" \\ & done',
        ]], $this->os->ran);
    }

    public function testSaysWhyItFailed(): void
    {
        $this->os->runner = static fn(array $command): array => [1, "execution error\n"];
        self::assertSame('osascript exited with 1: execution error', (new MacNotification($this->os))->send('a', 'b'));

        $this->os->programs = [];
        self::assertSame('no osascript on this machine', (new MacNotification($this->os))->send('a', 'b'));
    }
}
