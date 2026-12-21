<?php

declare(strict_types=1);

namespace Botfarm\Agent\Update;

use Botfarm\Agent\Config\AgentConfig;
use Botfarm\Agent\Http\ApiException;
use Botfarm\Agent\Http\HttpClient;
use Botfarm\Agent\Http\ServerApi;
use Botfarm\Common\Protocol\AckRequest;

/**
 * `botfarm-agent self-test` (PLAN.md §7.7), run by the old agent on a new release before it switches:
 * every class loads on this PHP, `agent.json` parses, and the server knows this client's token.
 */
final readonly class SelfTest
{
    /** @param string $root the release (or checkout): the parent of `agent/` and `common/` */
    public function __construct(private string $root, private HttpClient $http, private string $version)
    {
    }

    /**
     * @return int how many classes were loaded
     * @throws \RuntimeException what is wrong
     */
    public function run(?AgentConfig $config): int
    {
        $classes = $this->loadClasses('agent/src', 'Botfarm\\Agent\\') + $this->loadClasses('common/src', 'Botfarm\\Common\\');
        if ($config === null) {
            throw new \RuntimeException('Not enrolled: there is no agent.json');
        }
        try {
            // An ack of nothing: it needs the token and changes nothing on the server
            (new ServerApi($this->http, $config->server, $config->token, $this->version))->ack(new AckRequest([], []));
        } catch (ApiException $e) {
            throw new \RuntimeException("{$config->server}: {$e->errorCode}: {$e->getMessage()}", 0, $e);
        }

        return $classes;
    }

    private function loadClasses(string $dir, string $namespace): int
    {
        $base = "{$this->root}/{$dir}";
        if (!is_dir($base)) {
            throw new \RuntimeException("{$base} is missing");
        }
        $count = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof \SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $class = $namespace . str_replace('/', '\\', substr($file->getPathname(), strlen($base) + 1, -4));
            // A syntax error or a missing parent is a fatal or an Error here: the self-test ends non-zero
            if (!class_exists($class) && !interface_exists($class) && !enum_exists($class)) {
                throw new \RuntimeException("{$file->getPathname()} does not define {$class}");
            }
            $count++;
        }

        return $count;
    }
}
