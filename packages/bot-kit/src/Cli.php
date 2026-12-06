<?php

declare(strict_types=1);

namespace Botfarm\Kit;

/**
 * `botfarm-kit list --test <class> --provider <method> --seed-arg <i>` (PLAN.md §7.1 D1): prints the
 * games the test's static data provider yields, one `{"name", "data", "seed"}` JSON line each, with
 * `BOT_SEEDS` taken from the environment as the provider reads it. `seed` is data set item `<i>`.
 * PHPUnit's runner is not loaded: the provider is called directly (it is a plain static method).
 */
final class Cli
{
    /**
     * @param list<string> $argv
     * @param array<string, string|false> $env
     * @param resource $out
     * @param resource $err
     */
    public static function main(array $argv, array $env, string $cwd, $out, $err): int
    {
        try {
            $command = $argv[1] ?? null;
            if ($command !== 'list') {
                throw new KitException('usage: botfarm-kit list --test <class> --provider <method> --seed-arg <index>');
            }
            $options = self::options(array_slice($argv, 2));
            self::autoload($cwd);
            foreach (self::games($options['test'], $options['provider'], $options['seed-arg']) as $game) {
                fwrite($out, json_encode($game, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n");
            }

            return 0;
        } catch (KitException $e) {
            fwrite($err, $e->getMessage() . "\n");

            return 1;
        }
    }

    /**
     * @param list<string> $args
     * @return array{test: class-string, provider: string, seed-arg: int}
     * @throws KitException
     */
    public static function options(array $args): array
    {
        $found = [];
        for ($i = 0; $i < count($args); $i += 2) {
            $name = $args[$i];
            if (!in_array($name, ['--test', '--provider', '--seed-arg'], true)) {
                throw new KitException("unknown option {$name}");
            }
            if (!isset($args[$i + 1])) {
                throw new KitException("{$name} needs a value");
            }
            $found[substr($name, 2)] = $args[$i + 1];
        }
        foreach (['test', 'provider', 'seed-arg'] as $required) {
            if (!isset($found[$required])) {
                throw new KitException("--{$required} is required");
            }
        }
        if (preg_match('/^\d+$/', $found['seed-arg']) !== 1) {
            throw new KitException("--seed-arg {$found['seed-arg']}: expected the index of the seed in the data set, from 0");
        }

        /** @var class-string $test */
        $test = ltrim($found['test'], '\\');

        return ['test' => $test, 'provider' => $found['provider'], 'seed-arg' => (int) $found['seed-arg']];
    }

    /** @throws KitException */
    private static function autoload(string $cwd): void
    {
        $file = $cwd . '/vendor/autoload.php';
        if (!is_file($file)) {
            throw new KitException("{$file}: not found; run botfarm-kit in the game repo");
        }
        require_once $file;
    }

    /**
     * @param class-string $test
     * @return \Generator<int, array{name: string, data: list<mixed>, seed: int}>
     * @throws KitException
     */
    public static function games(string $test, string $provider, int $seedArg): \Generator
    {
        if (!class_exists($test)) {
            throw new KitException("{$test}: class not found (is its namespace in the game's autoload-dev?)");
        }
        if (!method_exists($test, $provider) || !(new \ReflectionMethod($test, $provider))->isStatic()) {
            throw new KitException("{$test}::{$provider}: not a static method");
        }
        /** @var iterable<string, mixed> $sets */
        $sets = (new \ReflectionMethod($test, $provider))->invoke(null);
        foreach ($sets as $name => $data) {
            if (!is_array($data) || !array_is_list($data) || !is_int($data[$seedArg] ?? null)) {
                throw new KitException("{$test}::{$provider}: the data set \"{$name}\" has no integer at index {$seedArg}");
            }
            yield ['name' => $name, 'data' => $data, 'seed' => $data[$seedArg]];
        }
    }
}
