<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Runs;

use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Server\Runs\Tallies;
use PHPUnit\Framework\TestCase;

/** The rules of Nemesis's `bot.php` `report()` and `tally()`, on entries like its own. */
final class TalliesTest extends TestCase
{
    /** All six splits of `report()`, as a manifest writes them. */
    private const array SPLITS = [
        'Stacked' => 'stacked != null',
        'Not stacked' => 'stacked == null',
        'Branches' => 'branch.index != null',
        'Climbs ended early' => 'branch != null && branch.index == null',
        "Can't-lose" => 'branch == null && cantLose == true',
        'Normal' => 'branch == null && cantLose == false',
    ];

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed>
     */
    private static function entry(int $seed, ?int $round, ?string $end, array $change = []): array
    {
        return array_replace([
            'seed' => $seed, 'round' => $round, 'end' => $end, 'stacked' => null, 'cantLose' => false, 'branch' => null, 'result' => 'pass',
        ], $change);
    }

    /**
     * Each group as bot.php prints it: `label: games, failed | rounds | ends`.
     *
     * @return list<string>
     */
    private static function lines(Tallies $tallies): array
    {
        return array_map(static fn(array $g): string => ($g['label'] ?? 'All') . ": {$g['games']}, {$g['failed']} | " . implode(' | ', array_map(
            static fn(array $counts): string => implode(', ', array_map(static fn(array $c): string => "{$c[0]} ×{$c[1]}", $counts)),
            $g['counts'],
        )), $tallies->toArray()['groups']);
    }

    public function testGroupsSplitsAndSortOrder(): void
    {
        $tallies = new Tallies(['round', 'end'], self::SPLITS);
        $tallies->add(self::entry(12, 10, 'timeUp'));
        $tallies->add(self::entry(1, 2, 'allDead', ['stacked' => ['event' => ['X']], 'cantLose' => true]));
        $tallies->add(self::entry(2, 2, 'allDead'));
        $tallies->add(self::entry(3, null, null, ['result' => 'fail'])); // the table was unreadable
        $tallies->add(self::entry(4, 3, 'allLeft', ['branch' => ['at' => 8, 'index' => null]]));

        self::assertSame([
            // Numbers in order, then `?`; ends by how many, and as they came when equal
            'All: 5, 1 | 2 ×2, 3 ×1, 10 ×1, ? ×1 | allDead ×2, timeUp ×1, not ended ×1, allLeft ×1',
            'Stacked: 1, 0 | 2 ×1 | allDead ×1',
            'Not stacked: 4, 1 | 2 ×1, 3 ×1, 10 ×1, ? ×1 | timeUp ×1, allDead ×1, not ended ×1, allLeft ×1',
            'Climbs ended early: 1, 0 | 3 ×1 | allLeft ×1',
            "Can't-lose: 1, 0 | 2 ×1 | allDead ×1",
            'Normal: 3, 1 | 2 ×1, 10 ×1, ? ×1 | timeUp ×1, allDead ×1, not ended ×1',
        ], self::lines($tallies), 'a split without games is left out');
        self::assertSame(['round', 'end'], $tallies->toArray()['keys']);
        self::assertSame('1-4,12', $tallies->toArray()['seeds']);
    }

    public function testEveryLineOfABranchedGameCounts(): void
    {
        $tallies = new Tallies(['round'], ['Branches' => 'branch.index != null']);
        $branch = static fn(int $i): array => ['branch' => ['at' => 8, 'index' => $i]];
        $tallies->add(self::entry(7, 9, 'timeUp', $branch(3) + ['branches' => [
            self::entry(7, 8, 'allDead', $branch(1)), self::entry(7, 8, 'allDead', $branch(2) + ['result' => 'fail']), 'not a line',
        ]]));

        self::assertSame(['All: 3, 1 | 8 ×2, 9 ×1', 'Branches: 3, 1 | 8 ×2, 9 ×1'], self::lines($tallies));
        self::assertSame('7', $tallies->toArray()['seeds']);
    }

    public function testKeysThatAreMissingOrNeitherNumberNorText(): void
    {
        $tallies = new Tallies(['won', 'end'], ['2026' => 'seed == 1']);
        $tallies->add(['seed' => 1, 'won' => true]);
        $tallies->add(['won' => false, 'end' => null]);
        $tallies->add(['won' => null, 'end' => 'x']);

        self::assertSame(['All: 3, 0 | true ×1, false ×1, ? ×1 | ? ×1, not ended ×1, x ×1', '2026: 1, 0 | true ×1 | ? ×1'], self::lines($tallies));
    }

    public function testNoGames(): void
    {
        self::assertSame(['keys' => ['round'], 'seeds' => '', 'groups' => []], (new Tallies(['round'], self::SPLITS))->toArray());
    }

    public function testABadSplitSaysWhich(): void
    {
        $this->expectException(ProtocolException::class);
        $this->expectExceptionMessage('results.splits.Odd: ');
        new Tallies([], ['Odd' => 'round > 3']);
    }
}
