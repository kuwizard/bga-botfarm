<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent\Update;

use Botfarm\Agent\Config\AgentConfig;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Agent\Update\SelfTest;
use Botfarm\Tests\Agent\FakeHttp;
use PHPUnit\Framework\TestCase;

final class SelfTestTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private FakeHttp $http;

    protected function setUp(): void
    {
        $this->http = new FakeHttp();
        $this->http->default = FakeHttp::json(200, []);
    }

    private function config(): AgentConfig
    {
        return new AgentConfig('http://s:8787', 4, 'tok', 'attic');
    }

    public function testEveryClassLoadsAndTheServerKnowsTheToken(): void
    {
        self::assertGreaterThan(50, (new SelfTest(self::ROOT, $this->http, 'v'))->run($this->config()));

        self::assertSame(['/api/agent/ack'], $this->http->paths());
        self::assertSame('Bearer tok', $this->http->calls[0]['headers']['Authorization']);
        self::assertSame(['command_ids' => [], 'outcome' => []], $this->http->calls[0]['body']);
    }

    public function testNotEnrolled(): void
    {
        $this->expectExceptionMessage('Not enrolled');
        (new SelfTest(self::ROOT, $this->http, 'v'))->run(null);
    }

    public function testTheServerIsAway(): void
    {
        $this->http->replies = [new TransportError('refused')];
        $this->expectExceptionMessage('http://s:8787: unreachable: refused');
        (new SelfTest(self::ROOT, $this->http, 'v'))->run($this->config());
    }

    public function testAHalfRelease(): void
    {
        $this->expectExceptionMessage('/agent/src is missing');
        (new SelfTest('/nonexistent', $this->http, 'v'))->run($this->config());
    }

    public function testAFileWithoutItsClass(): void
    {
        $root = sys_get_temp_dir() . '/botfarm-selftest-' . bin2hex(random_bytes(4));
        mkdir("{$root}/agent/src", 0700, true);
        file_put_contents("{$root}/agent/src/README", 'not PHP');
        file_put_contents("{$root}/agent/src/Nowhere.php", "<?php\n");
        try {
            $this->expectExceptionMessage('does not define Botfarm\\Agent\\Nowhere');
            (new SelfTest($root, $this->http, 'v'))->run($this->config());
        } finally {
            exec('rm -rf ' . escapeshellarg($root));
        }
    }
}
