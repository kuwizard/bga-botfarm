<?php

declare(strict_types=1);

namespace Botfarm\Agent\Config;

use Botfarm\Common\Json;

/** `agent.json` (PLAN.md §7.2): server URL, client id and token. It holds a secret, so it is chmod 600. */
final readonly class AgentConfig
{
    public function __construct(
        public string $server,
        public int $clientId,
        public string $token,
        public string $name,
    ) {
    }

    /** What the user typed after `--server`: `http(s)://host[:port]`, no path. */
    public static function normalizeServer(string $url): string
    {
        $url = rtrim(trim($url), '/');
        if (preg_match('#^https?://[^/\s]+$#D', $url) !== 1) {
            throw new \InvalidArgumentException("Server must look like http://host:port, got '{$url}'");
        }

        return $url;
    }

    /** Null when the agent isn't enrolled. */
    public static function load(AgentHome $home): ?self
    {
        $text = @file_get_contents($home->configFile());
        if ($text === false) {
            return null;
        }
        $data = Json::decodeObject($text, $home->configFile());
        $server = $data['server'] ?? null;
        $id = $data['client_id'] ?? null;
        $token = $data['token'] ?? null;
        $name = $data['name'] ?? null;
        if (!is_string($server) || !is_int($id) || !is_string($token) || !is_string($name)) {
            throw new \RuntimeException("{$home->configFile()} is damaged: enroll again with `botfarm-agent enroll --force`");
        }

        return new self($server, $id, $token, $name);
    }

    public function save(AgentHome $home): void
    {
        if (!is_dir($home->dir) && !mkdir($home->dir, 0700, true) && !is_dir($home->dir)) {
            throw new \RuntimeException("Cannot create {$home->dir}"); // @codeCoverageIgnore
        }
        $file = $home->configFile();
        // Written under a temporary name with the final mode, so the token is never readable by others
        $tmp = "{$file}.tmp";
        touch($tmp);
        chmod($tmp, 0600);
        file_put_contents($tmp, Json::encode([
            'server' => $this->server,
            'client_id' => $this->clientId,
            'token' => $this->token,
            'name' => $this->name,
        ], 'agent.json', pretty: true) . "\n");
        rename($tmp, $file);
    }
}
