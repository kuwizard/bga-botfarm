<?php

declare(strict_types=1);

namespace Botfarm\Agent\Http;

/**
 * The real HTTP client, with curl. One blocking call per heartbeat: with no workers (E1) nothing
 * else waits on it, and its timeout is 10 s (3 s for the goodbye). E4 moves it to `curl_multi`
 * when the loop has workers to tick (PLAN.md §7.2).
 */
final class CurlHttp implements HttpClient
{
    public function post(string $url, array $headers, string $body, float $timeoutS): HttpReply
    {
        $curl = curl_init($url);
        $lines = ['Content-Type: application/json', 'Accept: application/json'];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => (int) ($timeoutS * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) min($timeoutS * 1000, 5000),
        ]);
        $reply = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $error = curl_error($curl);
        if (!is_string($reply)) {
            throw new TransportError("{$url}: {$error}");
        }

        return new HttpReply($status, $reply);
    }
}
