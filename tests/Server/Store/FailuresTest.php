<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\StoreException;

final class FailuresTest extends StoreTestCase
{
    public function testAddAndGetWithTheTextGzipped(): void
    {
        $project = $this->project();
        $failures = new Failures($this->store);
        $text = str_repeat("LogicException: Nothing to pick from\n", 200);

        $id = $failures->add($project, null, null, 7, '5p coop, seed 7', [], null, null, null, null, null, null,
            'sig', $text, [], Failures::SOURCE_IMPORT, $this->clock->now());

        $failure = $failures->get($id) ?? throw new \LogicException();
        self::assertSame([$text, [], [], 'import', 'sig', null], [$failure->text, $failure->env, $failure->detail, $failure->source, $failure->signature, $failure->jobId]);
        self::assertSame('blob', $this->store->value('SELECT typeof(text_gz) FROM failures WHERE id = ?', [$id]));
        self::assertLessThan(200, $this->store->value('SELECT length(text_gz) FROM failures WHERE id = ?', [$id]));
        self::assertNull($failures->get(999));
        self::assertSame([], $failures->forJob(1));
    }

    public function testTextThatIsNotGzipIsRefused(): void
    {
        $id = (new Failures($this->store))->add($this->project(), null, null, 7, 'x', [], null, null, null, null, null, null,
            'sig', 'text', [], Failures::SOURCE_FARM, $this->clock->now());
        $this->store->execute("UPDATE failures SET text_gz = 'plain' WHERE id = ?", [$id]);

        $this->expectException(StoreException::class);
        $this->expectExceptionMessage("failures.text_gz of failure {$id} is not gzip");
        (new Failures($this->store))->get($id);
    }
}
