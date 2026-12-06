<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

/**
 * Packs the two tarballs of a code (D-BF-6): **src**, the snapshot's tree, and **vendor**, the
 * Mac's `vendor/` (clients need neither Composer nor GitHub).
 */
final class Bundler
{
    public const string KIT_PACKAGE = 'kuwizard/bga-bot-kit';

    public function __construct(private readonly BundleStore $store)
    {
    }

    /**
     * `git archive` of the snapshot's tree, minus the manifest's `bundle.exclude`, gzipped. Rebuilt
     * each time: it is fast, and the same tree gives the same bytes (fixed mtime, git's own gzip
     * without a timestamp), so the sha256 doesn't change.
     *
     * @param list<string> $exclude repo-relative paths from `bundle.exclude`
     */
    public function src(string $repoPath, string $project, Snapshot $snapshot, array $exclude): Packed
    {
        $path = $this->store->srcPath($project, $snapshot->code->toString());

        return $this->write($path, static function (string $tmp) use ($repoPath, $snapshot, $exclude): void {
            Command::run([
                'git', 'archive', '--format=tar.gz', '--mtime=' . $snapshot->commitTime->format('c'),
                '-o', $tmp, $snapshot->tree,
                // `literal` so a name is never read as a glob or as pathspec magic
                ...array_map(static fn(string $p): string => ':(exclude,literal)' . $p, $exclude),
            ], $repoPath);
        });
    }

    public function vendorFile(string $key): string
    {
        return $this->store->vendorPath($key);
    }

    /**
     * The key of the repo's `vendor/` as it would be packed: `sha1(composer.lock + the kit)`. The
     * kit is a Composer path repository, symlinked, so its version doesn't change when its code
     * does: its files are hashed too.
     *
     * @throws BundleException when there is no `composer.lock`
     */
    public function vendorKey(string $repoPath): string
    {
        $lock = @file_get_contents("{$repoPath}/composer.lock");
        if ($lock === false) {
            throw new BundleException("{$repoPath} has no composer.lock: run `composer install` there");
        }

        return sha1($lock . "\0" . $this->kitFingerprint($repoPath));
    }

    /** The repo's `vendor/` with symlinks followed (`-h`: the kit is a symlink to the Mac's checkout), gzipped. */
    public function vendor(string $repoPath, string $key): Packed
    {
        $vendor = "{$repoPath}/vendor";
        if (!is_dir($vendor)) {
            throw new BundleException("{$repoPath} has no vendor/: run `composer install` there");
        }
        $path = $this->store->vendorPath($key);

        return $this->write($path, static function (string $tmp) use ($vendor): void {
            // COPYFILE_DISABLE: bsdtar on macOS would add `._name` files for extended attributes
            Command::run(['tar', '-czhf', $tmp, '-C', $vendor, '.'], null, ['COPYFILE_DISABLE' => '1']);
        });
    }

    /** What identifies the kit's code: its Composer version and every file under it; `none` without a kit. */
    private function kitFingerprint(string $repoPath): string
    {
        $installed = @file_get_contents("{$repoPath}/vendor/composer/installed.json");
        $data = $installed === false ? null : json_decode($installed, true);
        $packages = is_array($data) ? ($data['packages'] ?? $data) : [];
        foreach (is_array($packages) ? $packages : [] as $package) {
            if (!is_array($package) || ($package['name'] ?? null) !== self::KIT_PACKAGE) {
                continue;
            }
            $version = is_string($package['version'] ?? null) ? $package['version'] : '';
            $install = is_string($package['install-path'] ?? null) ? $package['install-path'] : '';
            $dir = realpath("{$repoPath}/vendor/composer/{$install}");

            return $version . ':' . ($dir === false ? '' : self::hashTree($dir));
        }

        return 'none';
    }

    private static function hashTree(string $dir): string
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo $f): bool => !in_array($f->getFilename(), ['.git', 'vendor'], true),
        ));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile()) {
                $files[substr($file->getPathname(), strlen($dir))] = (string) sha1_file($file->getPathname());
            }
        }
        ksort($files);

        return sha1(serialize($files));
    }

    /**
     * Builds into a temporary name and renames, so a download never sees half a tarball.
     *
     * @param \Closure(string): void $build writes the tarball at the given path
     */
    private function write(string $path, \Closure $build): Packed
    {
        $this->store->prepare($path);
        $tmp = $path . '.tmp' . getmypid();
        try {
            $build($tmp);
            if (!rename($tmp, $path)) {
                throw new BundleException("Cannot move {$tmp} to {$path}");
            }
        } finally {
            @unlink($tmp);
        }

        return Packed::of($path);
    }
}
