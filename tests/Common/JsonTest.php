<?php

declare(strict_types=1);

namespace Botfarm\Tests\Common;

use Botfarm\Common\Json;
use PHPUnit\Framework\TestCase;

final class JsonTest extends TestCase
{
    public function testEncodeKeepsSlashesAndUnicodeAsTheGameReposDo(): void
    {
        // The flags of BotRuns::record: C4's export must stay byte-identical to it
        $entry = ['file' => 'tools/bot-runs/failures/x.txt', 'failure' => 'Can’t pick', 'peak' => 12.0];
        self::assertSame(
            json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            Json::encode($entry),
        );
        self::assertSame('{"file":"tools/bot-runs/failures/x.txt","failure":"Can’t pick","peak":12}', Json::encode($entry));
    }

    public function testEncodeErrorSaysWhat(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('Cannot encode heartbeat as JSON');
        Json::encode(['bad' => "\xB1\x31"], 'heartbeat');
    }

    public function testDecode(): void
    {
        self::assertSame(['a' => [1, 2], 'b' => null], Json::decode('{"a":[1,2],"b":null}'));
    }

    public function testDecodeErrorSaysWhatAndWhere(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessageMatches('/^Cannot decode results line 3 as JSON: .* in "\{"job": 1,"$/');
        Json::decode("{\"job\": 1,", 'results line 3');
    }

    public function testDecodeObject(): void
    {
        self::assertSame(['a' => 1], Json::decodeObject('{"a":1}'));
        self::assertSame([], Json::decodeObject('{}'));
    }

    public function testDecodeObjectRefusesAList(): void
    {
        $this->expectException(\JsonException::class);
        $this->expectExceptionMessage('Expected a JSON object for manifest');
        Json::decodeObject('[1,2]', 'manifest');
    }
}
