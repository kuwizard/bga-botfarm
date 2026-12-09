<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Guard;

use Botfarm\Agent\Events;
use Botfarm\Agent\Guard\Diagnostics;
use Botfarm\Common\FrozenClock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Tests\Agent\FakeSystem;
use PHPUnit\Framework\TestCase;

final class DiagnosticsTest extends TestCase
{
    private const string JOURNAL = 'journalctl -b -1 -k --no-pager';
    private FrozenClock $clock;
    private FakeSystem $system;
    private Events $events;
    private Diagnostics $diagnostics;
    /** @var list<array{level: string, kind: string, text: string}> */
    private array $logged = [];

    protected function setUp(): void
    {
        $this->clock = new FrozenClock('2026-12-06T10:00:00Z');
        $this->system = new FakeSystem();
        $this->events = new Events();
        $log = new Log(null, $this->clock);
        $log->onRecord(function (array $r): void {
            $this->logged[] = ['level' => $r['level'], 'kind' => $r['kind'], 'text' => $r['text']];
        });
        $this->diagnostics = new Diagnostics($this->system, $this->clock, $log, $this->events);
    }

    public function testPreviousBootOomBecomesAnErrorWithAtMostTwentyLines(): void
    {
        $lines = ['kernel: ordinary line'];
        for ($i = 1; $i <= 25; $i++) {
            $lines[] = "kernel: Out Of Memory condition {$i}";
        }
        $lines[] = 'kernel: page allocation failure: order:4';
        $this->system->commands[self::JOURNAL] = implode("\n", $lines);

        $this->diagnostics->previousBoot();

        self::assertSame('previous_boot_oom', $this->logged[0]['kind']);
        self::assertSame('error', $this->logged[0]['level']);
        self::assertSame(19, substr_count($this->logged[0]['text'], 'Out Of Memory condition'));
        self::assertStringContainsString('condition 20', $this->logged[0]['text']);
        self::assertStringNotContainsString('condition 6', $this->logged[0]['text']);
    }

    public function testNoPreviousJournalOrANonLinuxHostIsQuiet(): void
    {
        $this->diagnostics->previousBoot();
        self::assertSame('previous_boot_journal_unavailable', $this->logged[0]['kind']);

        $this->system->family = 'darwin';
        $this->diagnostics->previousBoot();
        self::assertCount(1, $this->logged, 'the non-Linux check does not log');
        self::assertSame([self::JOURNAL], $this->system->ran, 'journalctl was only tried on Linux');
    }

    public function testCollectionRunsInBackgroundAndSendsOneInfoEvent(): void
    {
        $this->system->commands = [
            self::JOURNAL => "kernel: oom-kill invoked\n",
            'free -m' => "Mem: 7900 7000 900\n",
            'vmstat 1 3' => "procs -- memory --\nr 0 100 200\n",
            'ps -eo pid,rss,args --sort=-rss' => "PID RSS COMMAND\n" . implode("\n", array_map(static fn(int $i): string => "{$i} 1000 php{$i}", range(1, 15))),
        ];

        $this->diagnostics->collect();
        self::assertTrue($this->diagnostics->collecting());
        self::assertCount(3, $this->system->captures);
        $this->diagnostics->tick();
        self::assertSame([], $this->events->pending(), 'nothing waits for vmstat');

        try {
            $this->diagnostics->collect();
            self::fail('A concurrent collection was accepted');
        } catch (\RuntimeException $e) {
            self::assertSame('diagnostics are already being collected', $e->getMessage());
        }

        $this->system->captures[0]->done = true;
        $this->system->captures[1]->done = true;
        $this->diagnostics->tick();
        self::assertSame([], $this->events->pending());
        $this->system->captures[2]->done = true;
        $this->diagnostics->tick();

        self::assertFalse($this->diagnostics->collecting());
        self::assertCount(1, $this->events->pending());
        $event = $this->events->pending()[0];
        self::assertSame([EventLevel::Info, 'diagnostics'], [$event->level, $event->kind]);
        self::assertStringContainsString("== free -m ==\nMem: 7900 7000 900", $event->text);
        self::assertStringContainsString("== vmstat 1 3 ==\nprocs", $event->text);
        self::assertStringContainsString('oom-kill invoked', $event->text);
        self::assertStringContainsString('php10', $event->text);
        self::assertStringNotContainsString('php11', $event->text, 'only the top ten processes');
        self::assertSame('diagnostics', $this->logged[1]['kind']);
    }

    public function testFailedCommandsAndNoJournalHitsAreExplicitInTheEvent(): void
    {
        $this->diagnostics->collect();
        foreach ($this->system->captures as $capture) {
            $capture->done = true; // all commands were not found in FakeSystem
        }
        $this->diagnostics->tick();

        $diagnostics = array_values(array_filter($this->events->pending(), static fn($event): bool => $event->kind === 'diagnostics'))[0];
        $text = $diagnostics->text;
        self::assertSame(3, substr_count($text, '(command unavailable or failed)'));
        self::assertStringContainsString('(no matching lines, or no previous-boot journal)', $text);
    }

    public function testMacDiagnosticsUseNativeCommandsAndSkipJournalctl(): void
    {
        $this->system->family = 'darwin';
        $this->system->commands = [
            'vm_stat' => "Pages free: 1000\n",
            'top -l 1 -o mem -n 10' => "PhysMem: 8 GB used\nProcesses",
        ];

        $this->diagnostics->collect();
        foreach ($this->system->captures as $capture) {
            $capture->done = true;
        }
        $this->diagnostics->tick();

        self::assertSame(['vm_stat', 'top -l 1 -o mem -n 10'], $this->system->ran);
        self::assertStringContainsString('(Linux only)', $this->events->pending()[0]->text);
    }
}
