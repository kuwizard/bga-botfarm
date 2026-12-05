<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Store;

use Botfarm\Server\Store\Codes;
use Botfarm\Server\Store\Projects;

final class ProjectsCodesTest extends StoreTestCase
{
    public function testProjects(): void
    {
        $projects = new Projects($this->store);
        $id = $projects->add('robinson', 'Robinson Crusoe', '/r', [], $this->clock->now());
        $projects->add('nemesis', null, '/n', ['bot' => ['batch_size' => 10]], $this->clock->now());

        $robinson = $projects->get($id);
        self::assertNotNull($robinson);
        self::assertSame('robinson', $robinson->name);
        self::assertSame('Robinson Crusoe', $robinson->title);
        self::assertSame('/r', $robinson->repoPath);
        self::assertSame([], $robinson->manifest);
        self::assertSame('{}', $this->store->value('SELECT manifest FROM projects WHERE id = ?', [$id]));
        self::assertSame('2026-12-05T12:00:00Z', $robinson->addedAt->format('Y-m-d\TH:i:s\Z'));

        $projects->update($id, 'Robinson', '/r2', ['name' => 'robinson']);
        $robinson = $projects->byName('robinson');
        self::assertNotNull($robinson);
        self::assertSame(['Robinson', '/r2', ['name' => 'robinson']], [$robinson->title, $robinson->repoPath, $robinson->manifest]);

        self::assertSame(['nemesis', 'robinson'], array_map(fn($p) => $p->name, $projects->all()));
        self::assertSame(['bot' => ['batch_size' => 10]], $projects->all()[0]->manifest);
        self::assertNull($projects->get(999));
        self::assertNull($projects->byName('nope'));
    }

    public function testProjectNamesAreUnique(): void
    {
        $this->project('nemesis');
        $this->expectException(\PDOException::class);
        $this->project('nemesis');
    }

    public function testCodesAndVendors(): void
    {
        $codes = new Codes($this->store);
        $projectId = $this->project();
        $id = $codes->add($projectId, '0123456789+abcdef01', str_repeat('c', 40), str_repeat('t', 40), $this->clock->now());

        $code = $codes->get($id);
        self::assertNotNull($code);
        self::assertSame([$projectId, '0123456789+abcdef01', null, null, null], [$code->projectId, $code->code, $code->srcSha256, $code->srcBytes, $code->vendorKey]);
        self::assertSame(str_repeat('c', 40), $code->commitSha);
        self::assertSame(str_repeat('t', 40), $code->treeSha);

        $codes->addVendor('vkey', str_repeat('v', 64), 12_345_678, $this->clock->now());
        $codes->setBundle($id, str_repeat('s', 64), 4321, 'vkey');
        $code = $codes->find($projectId, '0123456789+abcdef01');
        self::assertNotNull($code);
        self::assertSame([str_repeat('s', 64), 4321, 'vkey'], [$code->srcSha256, $code->srcBytes, $code->vendorKey]);
        self::assertEquals($this->clock->now(), $code->createdAt);

        $vendor = $codes->vendor('vkey');
        self::assertNotNull($vendor);
        self::assertSame(['vkey', str_repeat('v', 64), 12_345_678], [$vendor->key, $vendor->sha256, $vendor->bytes]);
        self::assertEquals($this->clock->now(), $vendor->createdAt);

        self::assertNull($codes->get(999));
        self::assertNull($codes->find($projectId, 'other'));
        self::assertNull($codes->vendor('nope'));
    }

    public function testACodeIsUniquePerProjectAndNeedsOne(): void
    {
        $projectId = $this->project();
        $this->code($projectId, 'same');
        $this->code($this->project('robinson'), 'same');
        try {
            $this->code($projectId, 'same');
            self::fail('no unique violation');
        } catch (\PDOException $e) {
            self::assertStringContainsString('UNIQUE', $e->getMessage());
        }
        $this->expectExceptionMessage('FOREIGN KEY');
        $this->code(999);
    }
}
