<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Common\Protocol\Failure;
use Botfarm\Common\Protocol\FailureKind;
use Botfarm\Server\Failures\Signature;
use Botfarm\Server\Import\LegacyFailure;

/**
 * Real failures from Nemesis's `tools/bot-runs/failures/`, one directory per cluster of its
 * `doc/test-failures.md`, which is the ground truth for the normalizer (§10). The files are cut before
 * the moves.
 *
 * - **D and G share a directory**: two causes with one symptom, B2's "where no Room or Corridor is placed".
 *   Nothing in the text tells them apart; it took replaying them. That is what G2's split is for.
 * - **F** has no paragraph there, only "F x2" of run `20261201-143411`. Its failures that are neither G nor H
 *   are all ResolveBurst's "Please assign all Hits", so that is F.
 */
final class NemesisClustersTest extends ClusterTestCase
{
    /** @return array<string, list<Failure>> */
    private static function fixtures(): array
    {
        $clusters = [];
        $files = glob(__DIR__ . '/fixtures/*/*.txt');
        foreach ($files === false ? [] : $files as $file) {
            $text = (string) file_get_contents($file);
            $clusters[basename(dirname($file))][] = LegacyFailure::parse(explode("\n", $text, 2)[0], $text);
        }

        return $clusters;
    }

    public function testTheyGroupAsTheFileSays(): void
    {
        $clusters = self::fixtures();
        self::assertSame(['A', 'B', 'C', 'DG', 'E', 'F', 'H', 'I'], array_keys($clusters));

        $found = [];
        foreach ($clusters as $letter => $failures) {
            foreach ($failures as $f) {
                $id = $this->clusterer->assign($this->failures->add(
                    $this->projectId, null, $this->codeId, 1, 'x', [], $f->kind->value, $f->class, $f->message, $f->frame, $f->check, $f->move,
                    Signature::of($f), $f->text, [], 'import', $this->clock->now(),
                ), $this->clock->now());
                $found[$letter][$id] = $this->clusters->get($id)?->title;
            }
        }

        self::assertSame([
            'A' => [1 => 'validate C2: validate after …'],
            'B' => [2 => 'validate T9: validate after …'],
            'C' => [3 => 'validate B8: validate after …'],
            'DG' => [4 => 'validate B2: validate after …'],
            'E' => [5 => 'validate B4: validate after …'],
            'F' => [6 => 'BgaUserException: please assign all hits to intruders. unassigned hits count: ${n} @ modules/php/Actions/ResolveBurst.php'],
            'H' => [7 => 'validate P8: validate after …'],
            'I' => [8 => 'LogicException: nothing to pick from'],
        ], $found);
    }

    public function testTheKitsFailureJoinsTheImportedOnes(): void
    {
        $imported = self::fixtures();
        // As Nemesis's RandomPlayTest sends them now
        $validate = new Failure(FailureKind::Validate, 'PHPUnit\Framework\ExpectationFailedException', 'Validate after actPassOptionalAction', null, 'C2', 5, [], [], [], 't');
        $exception = new Failure(FailureKind::Exception, 'LogicException', 'Nothing to pick from', null, null, 5, [], [], [], 't');

        self::assertSame(Signature::of($imported['A'][0]), Signature::of($validate));
        self::assertSame(Signature::of($imported['I'][0]), Signature::of($exception));
    }
}
