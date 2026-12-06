<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Bundles;

use Botfarm\Server\Bundles\Command;
use PHPUnit\Framework\TestCase;

/** A temporary directory per test, and small helpers for fixture git repos and tarballs. */
abstract class TempDirTestCase extends TestCase
{
    protected string $dir;

    protected function setUp(): void
    {
        $this->dir = (string) realpath(sys_get_temp_dir()) . '/botfarm-test-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        Command::run(['rm', '-rf', $this->dir]);
    }

    /**
     * A git repo with the given files in one commit.
     *
     * @param array<string, string> $files
     */
    protected function repo(array $files = ['README.md' => "hello\n"], string $name = 'repo'): string
    {
        $path = "{$this->dir}/{$name}";
        mkdir($path, 0700, true);
        $this->git($path, 'init', '-q', '-b', 'main');
        $this->write($path, $files);
        $this->git($path, 'add', '-A');
        $this->git($path, '-c', 'user.name=T', '-c', 'user.email=t@example.test', 'commit', '-q', '-m', 'first');

        return $path;
    }

    /** @param array<string, string> $files */
    protected function write(string $root, array $files): void
    {
        foreach ($files as $file => $content) {
            if (!is_dir(dirname("{$root}/{$file}"))) {
                mkdir(dirname("{$root}/{$file}"), 0700, true);
            }
            file_put_contents("{$root}/{$file}", $content);
        }
    }

    protected function git(string $repo, string ...$args): string
    {
        return Command::run(['git', ...array_values($args)], $repo);
    }

    /**
     * A game repo whose vendor/ has a path-repository kit (a symlink out of the repo, like
     * `../bga-botfarm/packages/bot-kit`), a Composer bin proxy, and a lock file.
     */
    protected function repoWithVendor(): string
    {
        $repo = $this->repo(['composer.json' => '{}']);
        $this->write($this->dir, ['kit/src/Kit.php' => "<?php\nfinal class Kit { public const SAYS = 'kit says hi'; }\n"]);
        $this->write($repo, [
            'composer.lock' => '{"packages": []}',
            'vendor/autoload.php' => "<?php\nrequire __DIR__ . '/kuwizard/bga-bot-kit/src/Kit.php';\n",
            'vendor/bin/hello' => "<?php\nrequire __DIR__ . '/../autoload.php';\necho Kit::SAYS;\n",
            'vendor/composer/installed.json' => json_encode(['packages' => [[
                'name' => 'kuwizard/bga-bot-kit', 'version' => 'dev-main', 'install-path' => '../../../kit',
            ]]], JSON_THROW_ON_ERROR),
        ]);
        mkdir("{$repo}/vendor/kuwizard");
        symlink("{$this->dir}/kit", "{$repo}/vendor/kuwizard/bga-bot-kit");

        return $repo;
    }

    /** @return list<string> */
    protected function glob(string $pattern): array
    {
        $found = glob($pattern);

        return $found === false ? [] : $found;
    }

    /** @return list<string> the files of a tarball, sorted, without directories */
    protected function listTar(string $tarball): array
    {
        $names = array_filter(explode("\n", Command::run(['tar', '-tzf', $tarball])), static fn(string $n): bool => $n !== '' && !str_ends_with($n, '/'));
        $names = array_map(static fn(string $n): string => preg_replace('#^\./#', '', $n) ?? $n, $names);
        sort($names);

        return $names;
    }
}
