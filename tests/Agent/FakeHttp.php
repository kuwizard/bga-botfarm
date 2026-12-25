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
    public HttpReply|TransportError|null $default = null;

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

    /** @var list<array{url: string, headers: array<string, string>, file: string, resumeFrom: int}> */
    public array $downloads = [];
    /**
     * What a download writes and answers, in order: a string is the file's whole text (a 200, or a
     * 206 when resumed: the tail from the resume offset); a reply is returned as is, the file
     * untouched; a closure gets `(file, resumeFrom)` and answers itself
     *
     * @var list<string|HttpReply|TransportError|\Closure(string, int): HttpReply>
     */
    public array $files = [];

    public function download(string $url, array $headers, string $file, int $resumeFrom, float $timeoutS): HttpReply
    {
        $this->downloads[] = ['url' => $url, 'headers' => $headers, 'file' => $file, 'resumeFrom' => $resumeFrom];
        $next = array_shift($this->files) ?? new HttpReply(404, Json::encode(['error' => 'not_found', 'message' => 'no such bundle']));
        if ($next instanceof TransportError) {
            throw $next;
        }
        if ($next instanceof \Closure) {
            return $next($file, $resumeFrom);
        }
        if ($next instanceof HttpReply) {
            return $next;
        }
        if ($resumeFrom > 0) {
            file_put_contents($file, substr($next, $resumeFrom), FILE_APPEND);

            return new HttpReply(206, '');
        }
        file_put_contents($file, $next);

        return new HttpReply(200, '');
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
