<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Failures;

use Botfarm\Server\Failures\Clusterer;
use Botfarm\Server\Failures\History;
use Botfarm\Server\Failures\Signature;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\Failures;
use Botfarm\Tests\Server\Store\StoreTestCase;

/** Failures stored by hand, and a git history the test decides. */
abstract class ClusterTestCase extends StoreTestCase
{
    protected Clusters $clusters;
    protected Failures $failures;
    protected Clusterer $clusterer;
    protected History $history;
    protected int $projectId;
    protected int $codeId;
    /** What git says about every commit. */
    protected ?bool $contains = null;
    /** @var list<string> what git was asked */
    protected array $asked = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clusters = new Clusters($this->store);
        $this->failures = new Failures($this->store);
        $this->history = new class ($this->answer(...)) implements History {
            /** @param \Closure(string): ?bool $answer */
            public function __construct(private readonly \Closure $answer)
            {
            }

            public function contains(string $repoPath, string $commit, string $fix): ?bool
            {
                return ($this->answer)("{$repoPath} {$commit} {$fix}");
            }

            /** The repo has every commit but `gone`. */
            public function resolve(string $repoPath, string $commit): ?string
            {
                return $commit === 'gone' ? null : str_pad($commit, 40, '0');
            }
        };
        $this->clusterer = new Clusterer($this->store, $this->history);
        $this->projectId = $this->project();
        $this->codeId = $this->code($this->projectId);
    }

    private function answer(string $question): ?bool
    {
        $this->asked[] = $question;

        return $this->contains;
    }

    /** @param ?string $signature the one its message had before the normalizer changed; null = today's */
    protected function failure(string $message, ?string $signature = null, ?int $codeId = null, ?int $projectId = null, bool $noCode = false): int
    {
        return $this->failures->add(
            $projectId ?? $this->projectId, null, $noCode ? null : $codeId ?? $this->codeId, 7, '2p, seed 7', [], 'exception', 'LogicException', $message, null, null, 3,
            $signature ?? Signature::ofFields('exception', 'LogicException', $message, null, null), 'text', [], Failures::SOURCE_FARM, $this->clock->now(),
        );
    }

    /** @return int the failure's cluster */
    protected function assigned(string $message, ?string $signature = null): int
    {
        return $this->clusterer->assign($this->failure($message, $signature), $this->clock->now());
    }

    protected function clusterOf(int $failureId): ?int
    {
        return $this->failures->get($failureId)?->clusterId;
    }
}
