<?php

declare(strict_types=1);

namespace Botfarm\Server\Releases;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Bundles\Command;
use Botfarm\Server\Bundles\Packed;
use Botfarm\Server\Bundles\Snapshotter;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Meta;
use Botfarm\Server\Store\Record\Release;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Store;

/**
 * `farm agent publish` (PLAN.md §7.7): packs the agent of this checkout as a release.
 *
 * ```
 * bin/botfarm-agent    the entry point; written here, because in the checkout it sits in agent/bin
 * agent/ common/       as git sees the working tree (a snapshot, as a game's code: untracked files too)
 * vendor/              Composer's autoloader only: the agent has no production packages
 * ```
 *
 * The version is the snapshot's code id, written over `Version::CURRENT` in the packed copy, so the
 * agent that runs the release says that version and the server sees it has arrived.
 */
final class Publisher
{
    private const string ENTRY = <<<'PHP'
        #!/usr/bin/env php
        <?php

        /** The release's entry point, written by `farm agent publish`. */

        declare(strict_types=1);

        require __DIR__ . '/../vendor/autoload.php';

        exit(Botfarm\Agent\Cli\AgentCli::main($argv, STDOUT, STDERR));

        PHP;

    private readonly Releases $releases;

    /** @param string $repo the farm's own checkout */
    public function __construct(
        private readonly string $repo,
        private readonly ReleaseStore $files,
        private readonly Store $store,
        private readonly Clock $clock,
        private readonly Snapshotter $snapshots = new Snapshotter(),
    ) {
        $this->releases = new Releases($store);
    }

    /**
     * @return array{Release, bool} the release, and whether it was built now: the same code is
     *         published once, so a client never sees two different files under one version
     * @throws BundleException
     */
    public function publish(?string $note, bool $target): array
    {
        $snapshot = $this->snapshots->take($this->repo);
        $version = $snapshot->code->toString();
        $release = $this->releases->get($version);
        $path = $this->files->path($version);
        $built = $release === null || !is_file($path);
        if ($built) {
            $packed = $this->pack($snapshot->tree, $version, $path);
            $this->releases->put($version, $packed->sha256, $packed->bytes, $this->clock->now(), $note);
            $release = $this->releases->get($version) ?? throw new \LogicException("Release {$version} vanished after it was registered");
        }
        if ($target) {
            (new Meta($this->store))->set(Heartbeats::TARGET_KEY, $version);
            (new Events($this->store))->add(null, null, EventLevel::Info, 'agent_target', "Clients should run agent {$version}", $this->clock->now());
        }

        return [$release, $built];
    }

    private function pack(string $tree, string $version, string $path): Packed
    {
        $work = "{$this->files->dir}/.work-" . bin2hex(random_bytes(6));
        $tmp = "{$path}.tmp" . getmypid();
        if (!@mkdir("{$work}/bin", 0700, true)) {
            throw new BundleException("Cannot create {$work}");
        }
        try {
            Command::run(['git', 'archive', '--format=tar', '-o', "{$work}/src.tar", $tree, 'agent', 'common', 'composer.json', 'composer.lock'], $this->repo);
            Command::run(['tar', '-xf', "{$work}/src.tar", '-C', $work]);
            $this->writeVersion("{$work}/common/src/Version.php", $version);
            // --no-dev: PHPUnit and PHPStan are the checkout's. Nothing is downloaded: only the autoloader is made
            Command::run(['composer', 'install', '--no-dev', '--no-interaction', '--no-scripts', '--no-plugins', '--no-progress', '--quiet'], $work);
            file_put_contents("{$work}/bin/botfarm-agent", self::ENTRY);
            chmod("{$work}/bin/botfarm-agent", 0755);
            // COPYFILE_DISABLE: bsdtar on macOS would add `._name` files for extended attributes
            Command::run(['tar', '-czf', $tmp, '-C', $work, 'bin', 'agent', 'common', 'vendor'], null, ['COPYFILE_DISABLE' => '1']);
            if (!rename($tmp, $path)) {
                throw new BundleException("Cannot move {$tmp} to {$path}"); // @codeCoverageIgnore
            }
        } finally {
            @unlink($tmp);
            Command::run(['rm', '-rf', $work]);
        }

        return Packed::of($path);
    }

    private function writeVersion(string $file, string $version): void
    {
        $text = preg_replace("/(const string CURRENT = )'[^']*'/", "\${1}'{$version}'", (string) @file_get_contents($file), -1, $count);
        if ($text === null || $count !== 1) {
            throw new BundleException('Cannot find Version::CURRENT to write the release\'s version into');
        }
        file_put_contents($file, $text);
    }
}
