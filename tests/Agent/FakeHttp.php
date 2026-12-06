<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\Http\HttpClient;
use Botfarm\Agent\Http\HttpReply;
use Botfarm\Agent\Http\TransportError;
use Botfarm\Common\Json;

/** Scripted replies, and a record of the calls. */
final class FakeHttp implements HttpClient
{
    /** @var list<array{url: string, headers: array<string, string>, body: array<string, mixed>, timeout: float}> */
    public array $calls = [];
    /** @var list<HttpReply|TransportError|\Closure(string, array<string, mixed>): HttpReply> */
    public array $replies = [];
    /** What an empty queue answers: a heartbeat reply with no commands */
    public ?HttpReply $default = null;

    public function post(string $url, array $headers, string $body, float $timeoutS): HttpReply
    {
        $decoded = Json::decodeObject($body);
        $this->calls[] = ['url' => $url, 'headers' => $headers, 'body' => $decoded, 'timeout' => $timeoutS];
        $reply = array_shift($this->replies) ?? $this->default ?? self::json(200, self::heartbeatReply());
        if ($reply instanceof TransportError) {
            throw $reply;
        }
        if ($reply instanceof \Closure) {
            return $reply($url, $decoded);
        }

        return $reply;
    }

    /** @param array<string, mixed>|list<mixed> $data */
    public static function json(int $status, array $data): HttpReply
    {
        return new HttpReply($status, Json::encode($data));
    }

    /**
     * @param list<array<string, mixed>> $commands
     * @return array<string, mixed>
     */
    public static function heartbeatReply(array $commands = []): array
    {
        return [
            'server_time' => '2026-12-06T10:00:00Z',
            'settings' => ['max_workers' => null, 'projects' => ['*'], 'paused' => false, 'mem_floor_pct' => 12, 'offline_buffer_min' => 30],
            'commands' => $commands,
            'agent_target' => null,
        ];
    }

    /** @return list<string> */
    public function paths(): array
    {
        return array_map(fn(array $c) => substr($c['url'], strlen('http://s:8787')), $this->calls);
    }
}
