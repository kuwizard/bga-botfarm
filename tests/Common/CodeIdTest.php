<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common;

use Botfarm\Common\CodeId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CodeIdTest extends TestCase
{
    public function testParseAClean(): void
    {
        $code = CodeId::parse('a1b2c3d4e5');
        self::assertSame('a1b2c3d4e5', $code->commit);
        self::assertNull($code->tree);
        self::assertTrue($code->isClean());
        self::assertSame('a1b2c3d4e5', $code->toString());
    }

    public function testParseADirty(): void
    {
        $code = CodeId::parse('a1b2c3d4e5+0f9e8d7c');
        self::assertSame('a1b2c3d4e5', $code->commit);
        self::assertSame('0f9e8d7c', $code->tree);
        self::assertFalse($code->isClean());
        self::assertSame('a1b2c3d4e5+0f9e8d7c', (string) $code);
    }

    /** @return iterable<string, array{string}> */
    public static function badCodes(): iterable
    {
        yield 'short commit' => ['a1b2c3d4e'];
        yield 'long commit' => ['a1b2c3d4e5f'];
        yield 'uppercase' => ['A1B2C3D4E5'];
        yield 'short tree' => ['a1b2c3d4e5+0f9e8d7'];
        yield 'empty tree' => ['a1b2c3d4e5+'];
        yield 'not hex' => ['a1b2c3d4eg'];
        yield 'trailing newline' => ["a1b2c3d4e5\n"];
        yield 'empty' => [''];
    }

    #[DataProvider('badCodes')]
    public function testParseRefuses(string $code): void
    {
        self::assertFalse(CodeId::isValid($code));
        $this->expectException(\InvalidArgumentException::class);
        CodeId::parse($code);
    }

    public function testOfFullHashes(): void
    {
        $commit = 'a1b2c3d4e5f60718293a4b5c6d7e8f9012345678';
        $tree = '0f9e8d7c6b5a49382716051f2e3d4c5b6a798081';
        self::assertSame('a1b2c3d4e5', CodeId::of($commit)->toString());
        self::assertSame('a1b2c3d4e5+0f9e8d7c', CodeId::of($commit, $tree)->toString());
        self::assertEquals(CodeId::parse('a1b2c3d4e5+0f9e8d7c'), CodeId::of($commit, $tree));
    }

    public function testOfRefusesABadHash(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Not a commit hash: "HEAD"');
        CodeId::of('HEAD');
    }

    public function testOfRefusesABadTreeHash(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Not a tree hash: "0f9e"');
        CodeId::of('a1b2c3d4e5f60718293a4b5c6d7e8f9012345678', '0f9e');
    }
}
