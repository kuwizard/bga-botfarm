<?php

declare(strict_types=1);

namespace Botfarm\Agent\Guard;

use Botfarm\Agent\Events;
use Botfarm\Agent\System\Capture;
use Botfarm\Agent\System\System;
use Botfarm\Agent\System\ProcessCapture;
use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\Event;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;

/**
 * The previous-boot OOM check and `collect_diagnostics` (PLAN.md §7.2 E5).
 *
 * `vmstat 1 3` takes seconds, so a collection is a set of background captures polled by the agent,
 * never a blocking command in its heartbeat. The finished text is an info event for the dashboard;
 * the previous boot's warning is an error event, because it is the clue §1's freeze was missing.
 */
final class Diagnostics
{
    private const string OOM_PATTERN = '/out of memory|page allocation failure|oom-kill/i';
    private const int JOURNAL_LINES = 20;
    private const string TOP = 'top processes by RSS';
    private const int EVENT_MAX_BYTES = 12_000;

    /** @var array<string, Capture>|null */
    private ?array $running = null;
    /** @var list<string> */
    private array $previousBootOom = [];
    private bool $previousBootChecked = false;

    public function __construct(
        private readonly System $system,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly Events $events,
        private readonly ?string $bootIdFile = null,
    ) {
    }

    /** On Linux only: what `journalctl -b -1 -k` says about the boot before this one. */
    public function previousBoot(): void
    {
        $this->previousBootChecked = true;
        if ($this->system->family() !== 'linux') {
            return;
        }
        $bootId = trim($this->system->readFile('/proc/sys/kernel/random/boot_id') ?? '');
        if ($bootId !== '' && $this->bootIdFile !== null && trim((string) @file_get_contents($this->bootIdFile)) === $bootId) {
            return;
        }
        $journal = $this->system->run(['journalctl', '-b', '-1', '-k', '--no-pager']);
        if ($journal === null || trim($journal) === '') {
            $this->log->info('previous_boot_journal_unavailable', 'The previous-boot journal check could not run (journalctl missing, denied, or no persistent journal)');
            $this->events->add(new Event(Time::format($this->clock->now()), EventLevel::Info, 'previous_boot_journal_unavailable', 'The previous-boot journal check could not run (journalctl missing, denied, or no persistent journal)'));
            $this->rememberBoot($bootId);
            return;
        }
        $this->rememberBoot($bootId);
        $this->previousBootOom = self::oomLines($journal);
        if ($this->previousBootOom !== []) {
            $this->log->error('previous_boot_oom', "The previous boot's kernel journal has OOM/allocation failures (up to 20 lines):\n" . implode("\n", $this->previousBootOom));
        }
    }

    /** Start a collection. @throws \RuntimeException when one is already running */
    public function collect(): void
    {
        if ($this->running !== null) {
            throw new \RuntimeException('diagnostics are already being collected');
        }
        if (!$this->previousBootChecked) {
            $this->previousBoot();
        }
        $commands = $this->system->family() === 'linux'
            ? [
                'free -m' => ['free', '-m'],
                'vmstat 1 3' => ['vmstat', '1', '3'],
                self::TOP => ['ps', '-eo', 'pid,rss,args', '--sort=-rss'],
            ]
            : [
                'memory' => ['vm_stat'],
                self::TOP => ['top', '-l', '1', '-o', 'mem', '-n', '10'],
            ];
        $this->running = [];
        foreach ($commands as $label => $command) {
            $this->running[$label] = $this->system->start($command);
        }
    }

    public function collecting(): bool
    {
        return $this->running !== null;
    }

    /** Poll from every agent tick; emits one `diagnostics` event when all commands have ended. */
    public function tick(): void
    {
        if ($this->running === null) {
            return;
        }
        foreach ($this->running as $capture) {
            if ($capture instanceof ProcessCapture && !$capture->finished() && $capture->elapsedS() >= 30) {
                $capture->terminate();
            }
            if (!$capture->finished()) {
                return;
            }
        }

        $sections = [];
        foreach ($this->running as $label => $capture) {
            $output = $capture->output() ?? '(command unavailable or failed)';
            if ($label === self::TOP && $this->system->family() === 'linux') {
                // A header plus ten processes; ps itself has sorted them descending.
                $output = implode("\n", array_slice(explode("\n", rtrim($output)), 0, 11));
            }
            $sections[] = "== {$label} ==\n{$output}";
        }
        $sections[] = "== previous boot kernel OOM excerpt ==\n" . ($this->previousBootOom === []
            ? ($this->system->family() === 'linux' ? '(no matching lines, or no previous-boot journal)' : '(Linux only)')
            : implode("\n", $this->previousBootOom));
        $text = implode("\n\n", $sections);
        if (strlen($text) > self::EVENT_MAX_BYTES) {
            $text = substr($text, 0, self::EVENT_MAX_BYTES - 40) . "\n… diagnostics truncated …\n";
        }
        $this->running = null;
        $this->log->info('diagnostics', $text);
        // Info records normally stay local; this one is the command's reply, so send it explicitly.
        $this->events->add(new Event(Time::format($this->clock->now()), EventLevel::Info, 'diagnostics', $text));
    }

    /** @return list<string> */
    private static function oomLines(?string $journal): array
    {
        if ($journal === null) {
            return [];
        }
        $hits = array_values(array_filter(explode("\n", $journal), static fn(string $line): bool => preg_match(self::OOM_PATTERN, $line) === 1));

        return array_slice($hits, -self::JOURNAL_LINES);
    }

    private function rememberBoot(string $bootId): void
    {
        if ($bootId === '' || $this->bootIdFile === null) {
            return;
        }
        $dir = dirname($this->bootIdFile);
        if ((!is_dir($dir) && !@mkdir($dir, 0700, true)) || @file_put_contents($this->bootIdFile, $bootId . "\n", LOCK_EX) === false) {
            $this->log->warn('previous_boot_journal_unavailable', 'Could not remember the current boot id; previous-boot journal check may repeat after restart');
        }
    }
}
