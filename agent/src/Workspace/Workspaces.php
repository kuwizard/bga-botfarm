<?php

declare(strict_types=1);

namespace Botfarm\Agent\Workspace;

use Botfarm\Agent\Config\HostInfo;
use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Agent\System\System;
use Botfarm\Common\CodeId;
use Botfarm\Common\Json;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\Bundle;
use Botfarm\Common\Protocol\BundleFile;
use Botfarm\Common\Protocol\Patterns;
use Botfarm\Common\Protocol\ProjectCode;
use Botfarm\Common\Requirements;

/**
 * The code a worker runs on (PLAN.md §7.2 E3, D-BF-6):
 *
 * ```
 * workspaces/<project>/<code>/          the src bundle, extracted; `.ready` (the vendor's key) is written last
 *                         vendor/       hard links to the files of `_vendor/<key>/vendor`
 * workspaces/_vendor/<key>/vendor/      the vendor bundle, shared by every code with the same lock
 * workspaces/_downloads/<sha256>.part   a download in progress, resumed after a break
 * ```
 *
 * `vendor/` must be a real directory, not a link to the shared one: Composer finds the game's own
 * classes from `dirname(dirname(__DIR__))` of `vendor/composer/`, and PHP's `__DIR__` follows links, so
 * through a link they were looked for under `_vendor/<key>/` (E4, seen with Nemesis). Hard links cost
 * no disk.
 *
 * A workspace without `.ready` is an interrupted one: it is deleted and made again, never used.
 * Everything here is plain files, so the tests run it on a temporary directory with a real `tar`;
 * only the HTTP call is faked (through {@see ServerApi}).
 *
 * Inside a Fiber (the agent's lease task) the download and `tar` yield to the loop, so the workers are
 * watched and the heartbeats go out, with state `preparing`, while a bundle arrives.
 */
final class Workspaces
{
    /** Under this much free disk the agent leases nothing and says so (§7.2 E3) */
    public const int DISK_LOW_MB = 2048;
    /** Back above this it leases again: a margin, so the warning doesn't repeat at the edge */
    public const int DISK_OK_MB = 2560;
    public const int KEEP_PER_PROJECT = 3;
    /** A partial download nobody resumed in this long is deleted */
    public const int PART_MAX_AGE_S = 86_400;

    private ?ProjectCode $preparing = null;
    private bool $diskShort = false;

    public function __construct(
        private readonly string $root,
        private readonly System $system,
        private readonly ServerApi $api,
        private readonly Log $log,
    ) {
    }

    public function path(string $project, string $code): string
    {
        // These names become paths: refuse anything but the contract's formats
        if (preg_match(Patterns::NAME, $project) !== 1 || !CodeId::isValid($code)) {
            throw new \InvalidArgumentException("Not a project and a code id: \"{$project}\", \"{$code}\"");
        }

        return "{$this->root}/{$project}/{$code}";
    }

    /** The code whose workspace is being made now; null otherwise (the heartbeat's `preparing` state). */
    public function preparing(): ?ProjectCode
    {
        return $this->preparing;
    }

    /**
     * Makes the workspace ready and returns its directory (the worker's cwd). A workspace that is
     * ready already costs nothing; using it marks it as the newest, so {@see gc()} keeps it.
     *
     * @throws WorkspaceException
     */
    public function ensure(string $project, string $code, Bundle $bundle, HostInfo $host): string
    {
        $dir = $this->path($project, $code);
        if ($this->isReady($dir)) {
            touch("{$dir}/.ready");
            clearstatcache();

            return $dir;
        }
        $this->preparing = new ProjectCode($project, $code);
        try {
            self::removeTree($dir); // an interrupted extraction
            $src = $this->fetch($bundle->src);
            $this->extract($src, $dir);
            @unlink($src);
            $this->checkRequirements($project, $dir, $host);
            $key = $this->vendorKey($bundle->vendor);
            $this->ensureVendor($key, $bundle->vendor);
            self::linkTree("{$this->root}/_vendor/{$key}/vendor", "{$dir}/vendor");
            if (file_put_contents("{$dir}/.ready", $key) === false) {
                throw new WorkspaceException("Cannot write {$dir}/.ready");
            }
        } catch (WorkspaceException $e) {
            self::removeTree($dir);
            $this->log->warn('workspace_failed', "{$project}/{$code}: {$e->getMessage()}");
            throw $e;
        } finally {
            $this->preparing = null;
        }
        $this->log->info('workspace_ready', "Workspace {$project}/{$code} is ready");

        return $dir;
    }

    /** @return list<ProjectCode> what the heartbeat's `projects_ready` says */
    public function ready(): array
    {
        $ready = [];
        foreach ($this->codes() as $project => $codes) {
            foreach ($codes as $code) {
                if ($this->isReady("{$this->root}/{$project}/{$code}")) {
                    $ready[] = new ProjectCode($project, $code);
                }
            }
        }

        return $ready;
    }

    /**
     * Keeps the 3 newest codes per project plus those a job holds, and the vendors they link
     * (§7.2 E3). Also clears interrupted workspaces and partial downloads older than a day.
     *
     * @param list<ProjectCode> $held codes of jobs the agent still holds
     * @return list<string> what was removed, as `<project>/<code>` and `_vendor/<key>`
     */
    public function gc(array $held): array
    {
        return $this->sweep(null, self::KEEP_PER_PROJECT, $held);
    }

    /**
     * The `purge_workspace` command: every workspace of the project (of all projects without one)
     * that no job holds, and every partial download.
     *
     * @param list<ProjectCode> $held
     * @return list<string>
     */
    public function purge(?string $project, array $held): array
    {
        return $this->sweep($project, 0, $held);
    }

    /**
     * §7.2 E3's last rule, with a margin: below {@see DISK_LOW_MB} MB free the agent stops leasing
     * and one warning goes out (it reaches the dashboard as an event); above {@see DISK_OK_MB} it
     * goes on.
     *
     * @return bool whether leasing may go on
     */
    public function checkDisk(int $freeMb): bool
    {
        if (!$this->diskShort && $freeMb < self::DISK_LOW_MB) {
            $this->diskShort = true;
            $this->log->warn('disk_low', "Only {$freeMb} MB free: no new jobs until there are " . self::DISK_OK_MB . ' MB. `purge_workspace` frees the old codes');
        } elseif ($this->diskShort && $freeMb >= self::DISK_OK_MB) {
            $this->diskShort = false;
            $this->log->info('disk_ok', "{$freeMb} MB free again: leasing resumes");
        }

        return !$this->diskShort;
    }

    private function isReady(string $dir): bool
    {
        // A linked `vendor` is E3's layout, which could not load the game's classes: made again
        return is_file("{$dir}/.ready") && is_dir("{$dir}/vendor") && !is_link("{$dir}/vendor");
    }

    /**
     * The verified tarball of a bundle file, downloaded to `_downloads/<sha256>.part` (resumed from
     * what is there). A copy that fails its sha256 is deleted and fetched once more from the start.
     *
     * @throws WorkspaceException
     */
    private function fetch(BundleFile $file): string
    {
        $dir = "{$this->root}/_downloads";
        if (!$this->system->ensureDir($dir)) {
            throw new WorkspaceException("Cannot create {$dir}");
        }
        $part = "{$dir}/{$file->sha256}.part";
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $have = is_file($part) ? (int) filesize($part) : 0;
            if ($have > $file->bytes) {
                @unlink($part); // longer than the bundle: not a start of it
                $have = 0;
            }
            if ($have < $file->bytes) {
                try {
                    $this->api->download($file->url, $part, $have);
                } catch (ApiException $e) {
                    if ($e->status === 416) {
                        @unlink($part);
                        continue;
                    }
                    // The partial file stays: the next lease resumes it
                    throw new WorkspaceException("Cannot download {$file->url}: {$e->errorCode}: {$e->getMessage()}", $e->status !== 404);
                }
            }
            if (hash_file('sha256', $part) === $file->sha256) {
                return $part;
            }
            @unlink($part);
        }

        throw new WorkspaceException("{$file->url} does not match its sha256 after two downloads");
    }

    /** @throws WorkspaceException */
    private function extract(string $tarball, string $into): void
    {
        if (!$this->system->ensureDir($into) || !$this->untar($tarball, $into)) {
            self::removeTree($into);
            throw new WorkspaceException("Cannot extract {$tarball} into {$into} (disk full, or no tar?)");
        }
    }

    private function untar(string $tarball, string $into): bool
    {
        $tar = $this->system->start(['tar', '-xzf', $tarball, '-C', $into]);
        while (!$tar->finished()) {
            if (\Fiber::getCurrent() !== null) {
                \Fiber::suspend();
            } else {
                usleep(10_000);
            }
        }

        return $tar->output() !== null;
    }

    /**
     * `$from` as a tree of real directories and hard-linked files at `$to`.
     *
     * @throws WorkspaceException
     */
    private static function linkTree(string $from, string $to): void
    {
        if (is_link($from)) {
            $ok = @symlink((string) readlink($from), $to);
        } elseif (is_dir($from)) {
            $ok = @mkdir($to, 0700);
            foreach ($ok ? self::entries($from) : [] as $name) {
                self::linkTree("{$from}/{$name}", "{$to}/{$name}");
            }
        } else {
            $ok = @link($from, $to);
        }
        if (!$ok) {
            throw new WorkspaceException("Cannot link {$to}");
        }
    }

    /**
     * `requires` of the bundle's own `botfarm.json`: the lease reply doesn't carry it, and the
     * server has checked it already at lease time; this is the second look, on the computer that
     * will run the code (§7.2 E3).
     *
     * @throws WorkspaceException not retryable
     */
    private function checkRequirements(string $project, string $dir, HostInfo $host): void
    {
        $text = @file_get_contents("{$dir}/botfarm.json");
        if ($text === false) {
            throw new WorkspaceException("The bundle of {$project} has no botfarm.json", false);
        }
        try {
            $requires = Json::decodeObject($text, 'botfarm.json')['requires'] ?? [];
        } catch (\JsonException $e) {
            throw new WorkspaceException("The botfarm.json in the bundle of {$project} is not valid: {$e->getMessage()}", false);
        }
        $requires = is_array($requires) ? $requires : [];
        $extensions = is_array($requires['extensions'] ?? null) ? array_values(array_filter($requires['extensions'], is_string(...))) : [];
        $php = $requires['php'] ?? null;
        $mysql = $requires['mysql'] ?? null;
        $why = (new Requirements(is_string($php) ? $php : null, $extensions, is_string($mysql) ? $mysql : null))->unmetBy([
            'php_version' => $host->phpVersion,
            'php_extensions' => $host->phpExtensions,
            'mysql_version' => $host->mysqlVersion,
        ]);
        if ($why !== null) {
            throw new WorkspaceException("This computer cannot play {$project}: {$why}", false);
        }
    }

    /** @throws WorkspaceException */
    private function vendorKey(BundleFile $vendor): string
    {
        if (preg_match('#/vendor/([0-9a-f]{40})\.tar\.gz$#D', $vendor->url, $m) !== 1) {
            throw new WorkspaceException("Not a vendor bundle URL: {$vendor->url}", false);
        }

        return $m[1];
    }

    /** @throws WorkspaceException */
    private function ensureVendor(string $key, BundleFile $file): void
    {
        $base = "{$this->root}/_vendor/{$key}";
        if (is_file("{$base}/.ready")) {
            return;
        }
        self::removeTree($base);
        $tarball = $this->fetch($file);
        try {
            $this->extract($tarball, "{$base}/vendor");
        } catch (WorkspaceException $e) {
            self::removeTree($base);
            throw $e;
        }
        @unlink($tarball);
        if (file_put_contents("{$base}/.ready", $key) === false) {
            throw new WorkspaceException("Cannot write {$base}/.ready");
        }
    }

    /**
     * @param list<ProjectCode> $held
     * @return list<string>
     */
    private function sweep(?string $only, int $keepNewest, array $held): array
    {
        $heldKeys = array_map(static fn(ProjectCode $p): string => "{$p->project}/{$p->code}", $held);
        $removed = [];
        $linked = [];
        foreach ($this->codes() as $project => $codes) {
            $kept = 0;
            foreach ($this->newestFirst($project, $codes) as $code) {
                $dir = "{$this->root}/{$project}/{$code}";
                $keep = in_array("{$project}/{$code}", $heldKeys, true)
                    || ($only !== null && $only !== $project)
                    || ($this->isReady($dir) && $kept++ < $keepNewest);
                if ($keep) {
                    $linked[trim((string) @file_get_contents("{$dir}/.ready"))] = true;
                    continue;
                }
                self::removeTree($dir);
                $removed[] = "{$project}/{$code}";
            }
        }
        foreach (self::entries("{$this->root}/_vendor") as $key) {
            if (!isset($linked[$key])) {
                self::removeTree("{$this->root}/_vendor/{$key}");
                $removed[] = "_vendor/{$key}";
            }
        }
        foreach (self::entries("{$this->root}/_downloads") as $part) {
            $file = "{$this->root}/_downloads/{$part}";
            if ($keepNewest > 0 && time() - (int) filemtime($file) < self::PART_MAX_AGE_S) {
                continue;
            }
            @unlink($file);
        }
        if ($removed !== []) {
            $this->log->info('workspace_gc', 'Removed ' . implode(', ', $removed));
        }

        return $removed;
    }

    /**
     * Every `<project>/<code>` directory on disk, ready or not.
     *
     * @return array<string, list<string>> project → codes
     */
    private function codes(): array
    {
        $all = [];
        foreach (self::entries($this->root) as $project) {
            if (preg_match(Patterns::NAME, $project) !== 1) {
                continue; // `_vendor`, `_downloads`
            }
            $codes = array_values(array_filter(self::entries("{$this->root}/{$project}"), CodeId::isValid(...)));
            if ($codes !== []) {
                $all[$project] = $codes;
            }
        }

        return $all;
    }

    /**
     * Ready workspaces by `.ready`'s time, newest first; the others (interrupted) last.
     *
     * @param list<string> $codes
     * @return list<string>
     */
    private function newestFirst(string $project, array $codes): array
    {
        $age = [];
        foreach ($codes as $code) {
            $ready = "{$this->root}/{$project}/{$code}/.ready";
            $age[$code] = is_file($ready) ? (int) filemtime($ready) : 0;
        }
        arsort($age);

        return array_keys($age);
    }

    /** @return list<string> names in a directory; empty when it isn't there */
    private static function entries(string $dir): array
    {
        $names = is_dir($dir) ? scandir($dir) : false;

        return $names === false ? [] : array_values(array_diff($names, ['.', '..']));
    }

    /** `rm -rf`, links not followed: a workspace's `vendor` link is removed, not its target. */
    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        foreach (self::entries($path) as $name) {
            self::removeTree("{$path}/{$name}");
        }
        @rmdir($path);
    }
}
