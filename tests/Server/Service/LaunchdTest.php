<?php

declare(strict_types=1);

namespace Botfarm\Tests\Server\Service;

use Botfarm\Common\FrozenClock;
use Botfarm\Server\Service\Launchd;
use PHPUnit\Framework\TestCase;

final class LaunchdTest extends TestCase
{
    public function testAgentsDir(): void
    {
        self::assertSame('/Users/p/Library/LaunchAgents', Launchd::agentsDir(['HOME' => '/Users/p/']));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('HOME is not set');
        Launchd::agentsDir([]);
    }

    public function testPlist(): void
    {
        $xml = Launchd::plist(
            'dev.botfarm.server',
            ['/opt/homebrew/bin/php', '/Users/p/BGA/bga-botfarm & co/bin/botfarm-server', 'serve'],
            '/Users/p/BGA/bga-botfarm & co',
            '/Users/p/.botfarm/server/logs/server.out',
            ['PATH' => Launchd::PATH, 'BOTFARM_SERVER_HOME' => '/srv/<farm>'],
        );

        $plist = simplexml_load_string($xml);
        self::assertNotFalse($plist, $xml);
        $dict = $plist->dict;
        $keys = array_map('strval', iterator_to_array($dict->key, false));
        self::assertSame(['Label', 'ProgramArguments', 'WorkingDirectory', 'EnvironmentVariables', 'RunAtLoad', 'KeepAlive', 'ThrottleInterval', 'StandardOutPath', 'StandardErrorPath'], $keys);
        $strings = array_map('strval', iterator_to_array($dict->string, false));
        self::assertSame(['dev.botfarm.server', '/Users/p/BGA/bga-botfarm & co', '/Users/p/.botfarm/server/logs/server.out', '/Users/p/.botfarm/server/logs/server.out'], $strings);
        self::assertSame(['/opt/homebrew/bin/php', '/Users/p/BGA/bga-botfarm & co/bin/botfarm-server', 'serve'], array_map('strval', iterator_to_array($dict->array->string, false)));
        // Sorted by name
        self::assertSame(['BOTFARM_SERVER_HOME', 'PATH'], array_map('strval', iterator_to_array($dict->dict->key, false)));
        self::assertSame(['/srv/<farm>', Launchd::PATH], array_map('strval', iterator_to_array($dict->dict->string, false)));
        self::assertSame(2, substr_count($xml, '<true/>'), 'RunAtLoad and KeepAlive');
    }

    public function testLaunchctl(): void
    {
        $os = new FakeOs(new FrozenClock());
        $os->runner = static fn(array $command): array => match ($command[2] ?? null) {
            'gui/501/dev.botfarm.server' => [0, "gui/501/dev.botfarm.server = {\n\tstate = running\n\tpid = 1610\n\t\tstate = active\n}\n"],
            'gui/501/dev.botfarm.ticker' => [0, "gui/501/dev.botfarm.ticker = {\n\tstate = not running\n}\n"],
            default => [113, "Could not find service \"x\" in domain for user gui: 501\n"],
        };
        $launchd = new Launchd($os, '/Users/p/Library/LaunchAgents');

        self::assertSame(1610, $launchd->pid(Launchd::SERVER));
        self::assertNull($launchd->pid(Launchd::TICKER), 'loaded, not running');
        self::assertNull($launchd->pid('dev.botfarm.other'));
        self::assertTrue($launchd->loaded(Launchd::TICKER));
        self::assertFalse($launchd->loaded('dev.botfarm.other'));

        $os->ran = [];
        $launchd->bootstrap(Launchd::SERVER);
        $launchd->kickstart(Launchd::SERVER);
        $launchd->bootout(Launchd::TICKER);
        self::assertSame([
            ['launchctl', 'bootstrap', 'gui/501', '/Users/p/Library/LaunchAgents/dev.botfarm.server.plist'],
            ['launchctl', 'kickstart', 'gui/501/dev.botfarm.server'],
            ['launchctl', 'bootout', 'gui/501/dev.botfarm.ticker'],
        ], $os->ran);
    }

    public function testInstalledMeansBothPlists(): void
    {
        $dir = sys_get_temp_dir() . '/botfarm-launchd-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $launchd = new Launchd(new FakeOs(new FrozenClock()), $dir);
        try {
            self::assertFalse($launchd->installed());
            touch($launchd->plistPath(Launchd::SERVER));
            self::assertFalse($launchd->installed());
            touch($launchd->plistPath(Launchd::TICKER));
            self::assertTrue($launchd->installed());
        } finally {
            $files = glob("{$dir}/*");
            array_map('unlink', $files === false ? [] : $files);
            rmdir($dir);
        }
    }
}
