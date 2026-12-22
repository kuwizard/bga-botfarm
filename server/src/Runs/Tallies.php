<?php

declare(strict_types=1);

namespace Botfarm\Server\Runs;

use Botfarm\Common\Json;
use Botfarm\Common\Seeds;
use Botfarm\Server\Projects\SplitExpression;

/**
 * What a run's games add up to, as Nemesis's `composer bot-report` counts it (`report()` and `tally()` of
 * its `tools/bot.php`): games, seeds, failures, the rounds reached and the end reasons, then the same
 * for each split. What is counted comes from the manifest: `results.tally` and `results.splits` (§4.1).
 *
 * As there, a game is one line of `runs.jsonl`. A branched game logged several, which are its `entry` and the
 * `entry.branches` before it (§4.2), so there can be more games here than jobs in the run.
 */
final class Tallies
{
    /** @var list<int> */
    private array $seeds = [];

    /** @var array<int|string, list<array{path: list<string>, op: '=='|'!=', value: null|bool|int|float|string}>> by the split's label */
    private readonly array $splits;

    /** @var array<int|string, array{games: int, failed: int, counts: array<string, array<int|string, int>>}> '' = every game */
    private array $groups = [];

    /**
     * @param list<string> $keys the manifest's `results.tally`
     * @param array<int|string, string> $splits its `results.splits`: label → expression
     */
    public function __construct(private readonly array $keys, array $splits)
    {
        $parsed = [];
        foreach ($splits as $label => $expression) {
            $parsed[$label] = SplitExpression::parse($expression, "results.splits.{$label}");
        }
        $this->splits = $parsed;
    }

    /** @param array<string, mixed> $entry a result's */
    public function add(array $entry): void
    {
        $branches = $entry['branches'] ?? null;
        unset($entry['branches']);
        foreach ([...(is_array($branches) ? array_filter($branches, is_array(...)) : []), $entry] as $line) {
            if (is_int($line['seed'] ?? null)) {
                $this->seeds[] = $line['seed'];
            }
            $this->count('', $line);
            foreach ($this->splits as $label => $conditions) {
                if (SplitExpression::matches($conditions, $line)) {
                    $this->count((string) $label, $line);
                }
            }
        }
    }

    /**
     * @return array{keys: list<string>, seeds: string, groups: list<array{label: ?string, games: int, failed: int, counts: list<list<array{string, int}>>}>}
     *         the first group (label null) is every game, the others are the splits that have games, in the
     *         manifest's order; `counts` has a list of [value, games] for each of `keys`
     */
    public function toArray(): array
    {
        $groups = [];
        foreach (['', ...array_keys($this->splits)] as $label) {
            $group = $this->groups[$label] ?? null;
            if ($group !== null) {
                $groups[] = [
                    'label' => $label === '' ? null : (string) $label, 'games' => $group['games'], 'failed' => $group['failed'],
                    'counts' => array_map(static fn(string $key): array => self::sorted($group['counts'][$key]), $this->keys),
                ];
            }
        }

        return ['keys' => $this->keys, 'seeds' => Seeds::compact($this->seeds), 'groups' => $groups];
    }

    /** @param array<mixed> $line */
    private function count(string $label, array $line): void
    {
        $this->groups[$label] ??= ['games' => 0, 'failed' => 0, 'counts' => array_fill_keys($this->keys, [])];
        $this->groups[$label]['games']++;
        $this->groups[$label]['failed'] += ($line['result'] ?? null) === 'fail' ? 1 : 0;
        foreach ($this->keys as $key) {
            $value = self::value($line, $key);
            $this->groups[$label]['counts'][$key][$value] = ($this->groups[$label]['counts'][$key][$value] ?? 0) + 1;
        }
    }

    /**
     * `?` for a game logged before the key was, or with the table unreadable, `not ended` for a game
     * without an end reason.
     *
     * @param array<mixed> $line
     */
    private static function value(array $line, string $key): int|string
    {
        if (!array_key_exists($key, $line)) {
            return '?';
        }
        $value = $line[$key];

        return match (true) {
            $value === null => $key === 'end' ? 'not ended' : '?',
            is_int($value), is_string($value) => $value,
            default => Json::encode($value, "the tally of {$key}"),
        };
    }

    /**
     * Numbers first, in order, then the rest, the most frequent first.
     *
     * @param array<int|string, int> $counts
     * @return list<array{string, int}>
     */
    private static function sorted(array $counts): array
    {
        uksort($counts, static fn(int|string $a, int|string $b): int => is_int($a) && is_int($b)
            ? $a <=> $b
            : (is_int($a) ? -1 : (is_int($b) ? 1 : $counts[$b] <=> $counts[$a])));

        return array_map(static fn(int|string $value, int $n): array => [(string) $value, $n], array_keys($counts), $counts);
    }
}
