<?php

declare(strict_types=1);

namespace Botfarm\Agent\Update;

use Botfarm\Agent\Config\AgentHome;
use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\System\ProcessCapture;
use Botfarm\Agent\System\System;
use Botfarm\Agent\Tasks;
use Botfarm\Common\Clock;
use Botfarm\Common\CodeId;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\AgentTarget;

/**
 * The self-update (PLAN.md §7.7):
 *
 * ```
 * releases/<version>/   a release that passed its self-test
 * releases/.new/        the one being fetched and tested
 * current, previous     symlinks; the launcher runs `current/bin/botfarm-agent run`
 * rollback              written by the launcher: the version it switched away from
 * rolled-back           the same, once reported: that version is not followed again by itself
 * ```
 *
 * It fetches and tests a wanted release in the background while the games go on. Then
 * {@see ready()} is true, and the {@see \Botfarm\Agent\Agent} decides when to stop the workers,
 * calls {@see activate()} and restarts.
 *
 * What is wanted: an `update_agent` command's version first, else the server's `agent_target` when
 * auto-update is on. A command is one try. The target is tried again every {@see RETRY_S}.
 *
 * Only an agent the launcher started updates: any other (a checkout run by hand) would exit with
 * nobody to start the new version.
 */
final class Updater
{
    public const int RETRY_S = 300;
    public const int SELF_TEST_TIMEOUT_S = 60;
    public const string TASK = 'update';
    /** Set by the launcher */
    public const string LAUNCHER_ENV = 'BOTFARM_LAUNCHER';

    private ?AgentTarget $target = null;
    private ?AgentTarget $command = null;
    private bool $now = false;
    /** The version in `releases/.new`, tested */
    private ?string $prepared = null;
    private int $nextTryAt = 0;
    private ?string $triedVersion = null;
    private ?string $lastFailure = null;
    private ?string $rolledBack = null;
    private bool $saidUnsupervised = false;

    public function __construct(
        private readonly AgentHome $home,
        private readonly System $system,
        private readonly ServerApi $api,
        private readonly Clock $clock,
        private readonly Log $log,
        private readonly string $running,
        private readonly string $php = PHP_BINARY,
    ) {
    }

    /** Whether something starts the agent again when it exits. */
    public function supervised(): bool
    {
        return ($this->system->env(self::LAUNCHER_ENV) ?? '') !== '';
    }

    /** Reports the launcher's rollback, once, as an event. */
    public function start(): void
    {
        $bad = @file_get_contents($this->home->rollbackFile());
        if ($bad !== false) {
            $bad = trim($bad);
            $this->log->error('rollback', "Agent {$bad} kept failing right after its start: the launcher went back to {$this->running}. {$bad} is not tried again unless `update_agent` asks for it");
            @rename($this->home->rollbackFile(), $this->home->rolledBackFile());
        }
        $known = @file_get_contents($this->home->rolledBackFile());
        $this->rolledBack = $known === false ? null : trim($known);
    }

    /** What the last heartbeat reply said (§4.3). */
    public function follow(?AgentTarget $target, bool $auto): void
    {
        $this->target = $auto && $target !== null && $target->version !== $this->running && $target->version !== $this->rolledBack ? $target : null;
    }

    /** `update_agent`. @return ?string why not; null when it is under way or already done */
    public function request(AgentTarget $target, bool $now): ?string
    {
        if (!$this->supervised()) {
            return 'this agent was not started by the launcher, so nothing would start the new version';
        }
        if (!CodeId::isValid($target->version)) {
            return "\"{$target->version}\" is not an agent version";
        }
        if ($target->version !== $this->running) {
            $this->command = $target;
            $this->now = $now;
            $this->nextTryAt = 0;
        }

        return null;
    }

    /** Starts fetching when a release is wanted that isn't here yet. */
    public function tick(Tasks $tasks): void
    {
        $wanted = $this->wanted();
        if ($wanted === null || $this->prepared === $wanted->version) {
            return;
        }
        if (!$this->supervised()) {
            if (!$this->saidUnsupervised) {
                $this->saidUnsupervised = true;
                $this->log->info('update_skipped', "The server wants agent {$wanted->version}, but this one was not started by the launcher: not updating");
            }

            return;
        }
        // Another version than the one that failed is tried at once
        if ($wanted->version === $this->triedVersion && $this->clock->now()->getTimestamp() < $this->nextTryAt) {
            return;
        }
        $tasks->start(self::TASK, fn() => $this->prepare($wanted));
    }

    /** The wanted release is here and passed its self-test. */
    public function ready(): bool
    {
        return $this->prepared !== null && $this->prepared === $this->wanted()?->version;
    }

    /** `mode: now`: don't wait for the running batches. */
    public function now(): bool
    {
        return $this->command !== null && $this->now;
    }

    /**
     * Makes the prepared release the `current` one. `previous` is set first: whatever happens in
     * between, `current` names a whole release.
     *
     * @return bool false when it couldn't (an event says why); it is tried again later
     */
    public function activate(): bool
    {
        $version = $this->prepared ?? throw new \LogicException('No release is ready');
        $dir = $this->home->release($version);
        $old = @readlink($this->home->current());
        $this->prepared = null;
        $this->remove($dir); // an older copy, when going back to a version that was here before
        $ok = @rename($this->newDir(), $dir)
            && ($old === false || $this->link($old, $this->home->previous()))
            && $this->link("releases/{$version}", $this->home->current());
        if (!$ok) {
            $this->failed($version, "Cannot switch {$this->home->current()} to {$version}");

            return false;
        }
        if ($version === $this->rolledBack) {
            @unlink($this->home->rolledBackFile()); // asked for again, by name
        }
        foreach ((array) @scandir($this->home->releases()) as $name) {
            $keep = ['.', '..', $version, $old === false ? $version : basename($old)];
            if (is_string($name) && !in_array($name, $keep, true)) {
                $this->remove("{$this->home->releases()}/{$name}");
            }
        }
        $this->log->info('agent_update', "Agent {$this->running} hands over to {$version}");

        return true;
    }

    private function wanted(): ?AgentTarget
    {
        return $this->command ?? $this->target;
    }

    private function prepare(AgentTarget $wanted): void
    {
        $this->prepared = null;
        $this->triedVersion = $wanted->version;
        try {
            $this->fetch($wanted);
            $this->selfTest($wanted->version);
        } catch (ApiException | UpdateException $e) {
            $this->failed($wanted->version, $e->getMessage());

            return;
        }
        $this->lastFailure = null;
        $this->prepared = $wanted->version;
        $this->log->info('update_ready', "Agent {$wanted->version} is here and passed its self-test");
    }

    /** @throws ApiException|UpdateException */
    private function fetch(AgentTarget $wanted): void
    {
        if (!CodeId::isValid($wanted->version)) {
            throw new UpdateException('not an agent version'); // it becomes a path
        }
        $tarball = "{$this->home->releases()}/.new.tar.gz";
        $this->remove($this->newDir());
        if (!$this->system->ensureDir($this->newDir())) {
            throw new UpdateException("cannot create {$this->newDir()}");
        }
        try {
            $this->api->download('/api/agent/release/' . rawurlencode($wanted->version) . '.tar.gz', $tarball);
            if (@hash_file('sha256', $tarball) !== $wanted->sha256) {
                throw new UpdateException('the download does not match its sha256');
            }
            if ($this->background(['tar', '-xzf', $tarball, '-C', $this->newDir()]) === null) {
                throw new UpdateException('cannot extract it (disk full, or no tar?)');
            }
        } finally {
            @unlink($tarball);
        }
    }

    /**
     * The new release's own `self-test`, on this computer, before anything depends on it. It must say
     * the version it was fetched as: otherwise it would never match the target, and update for ever.
     *
     * @throws UpdateException
     */
    private function selfTest(string $version): void
    {
        // Through sh: the text of a failure is wanted too, and a capture gives none for a non-zero exit
        $output = $this->background(['sh', '-c', '"$0" "$@" 2>&1; echo "exit $?"', $this->php, "{$this->newDir()}/bin/botfarm-agent", 'self-test']);
        if ($output === null || !str_ends_with($output, "\nexit 0\n")) {
            throw new UpdateException('its self-test failed: ' . ($output === null ? 'no answer' : mb_scrub(substr(trim($output), -1000), 'UTF-8')));
        }
        if (!str_contains($output, "self-test ok: agent {$version}\n")) {
            throw new UpdateException('it reports another version: ' . mb_scrub(substr(trim($output), -200), 'UTF-8'));
        }
    }

    /**
     * Runs a command, yielding to the agent's loop meanwhile.
     *
     * @param list<string> $command
     */
    private function background(array $command): ?string
    {
        $capture = $this->system->start($command);
        while (!$capture->finished()) {
            if ($capture instanceof ProcessCapture && $capture->elapsedS() > self::SELF_TEST_TIMEOUT_S) {
                $capture->terminate(); // @codeCoverageIgnore

                return null; // @codeCoverageIgnore
            }
            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            } else {
                usleep(10_000); // @codeCoverageIgnore
            }
        }

        return $capture->output();
    }

    private function failed(string $version, string $why): void
    {
        $this->nextTryAt = $this->clock->now()->getTimestamp() + self::RETRY_S;
        $failure = "Agent {$this->running} cannot update to {$version}: {$why}";
        // A command that came while another version was being fetched is still to be tried
        $commanded = $this->command?->version === $version;
        // Said once, not on every retry: the server may be away all night
        if ($commanded || $failure !== $this->lastFailure) {
            $this->log->error('update_failed', $failure);
        }
        $this->lastFailure = $failure;
        if ($commanded) {
            $this->command = null;
        }
        $this->remove($this->newDir());
    }

    private function newDir(): string
    {
        return "{$this->home->releases()}/.new";
    }

    /** Renamed into place, so the link always names something. */
    private function link(string $target, string $link): bool
    {
        @unlink("{$link}.new");

        return @symlink($target, "{$link}.new") && @rename("{$link}.new", $link);
    }

    private function remove(string $path): void
    {
        $this->system->run(['rm', '-rf', $path]);
    }
}
