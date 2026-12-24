<?php

declare(strict_types=1);

namespace Botfarm\Server\Bundles;

/**
 * Where the tarballs live: `<dir>/<project>/<code>/src.tar.gz` and `<dir>/vendor/<key>.tar.gz`
 * (the server home's `bundles/`). Every name that reaches a path is checked first, because the
 * download endpoints build paths from URL parts.
 */
final readonly class BundleStore
{
    public function __construct(public string $dir)
    {
    }

    public function srcPath(string $project, string $code): string
    {
        self::check($project, '/^[a-z0-9][a-z0-9-]*$/D', 'project name');
        self::check($code, '/^[0-9a-f]{10}(\+[0-9a-f]{8})?$/D', 'code id');

        return "{$this->dir}/{$project}/{$code}/src.tar.gz";
    }

    public function vendorPath(string $key): string
    {
        self::check($key, '/^[0-9a-f]{40}$/D', 'vendor key');

        return "{$this->dir}/vendor/{$key}.tar.gz";
    }

    /** Makes the file's directory; the file itself is the caller's. */
    public function prepare(string $path): void
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new BundleException("Cannot create the bundle directory {$dir}");
        }
    }

    /** Removes one code's directory. */
    public function removeCode(string $project, string $code): void
    {
        $path = $this->srcPath($project, $code);
        @unlink($path);
        @rmdir(dirname($path));
    }

    /** Removes a project's directory once its codes are gone; one with anything left in it stays. */
    public function removeProject(string $project): void
    {
        self::check($project, '/^[a-z0-9][a-z0-9-]*$/D', 'project name');
        @rmdir("{$this->dir}/{$project}");
    }

    public function removeVendor(string $key): void
    {
        @unlink($this->vendorPath($key));
    }

    private static function check(string $name, string $pattern, string $what): void
    {
        if (preg_match($pattern, $name) !== 1) {
            throw new \InvalidArgumentException("Not a valid {$what}: \"{$name}\"");
        }
    }
}
