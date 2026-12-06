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

    public function download(string $url, array $headers, string $file, int $resumeFrom, float $timeoutS): HttpReply
    {
        $curl = curl_init($url);
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        if ($resumeFrom > 0) {
            $lines[] = "Range: bytes={$resumeFrom}-";
        }
        $handle = null;
        $error = '';
        // The status is known when the first bytes arrive, which is when the file is opened: appended
        // to on a 206, started again on a 200, never written on an error
        $write = static function (\CurlHandle $c, string $chunk) use (&$handle, &$error, $file, $resumeFrom): int {
            $status = curl_getinfo($c, CURLINFO_RESPONSE_CODE);
            if ($status !== 200 && $status !== 206) {
                if (strlen($error) < 2048) {
                    $error .= $chunk;
                }

                return strlen($chunk);
            }
            if ($handle === null) {
                $opened = @fopen($file, $status === 206 && $resumeFrom > 0 ? 'ab' : 'wb');
                if ($opened === false) {
                    return 0; // curl stops: "Failed writing body"
                }
                $handle = $opened;
            }

            return (int) fwrite($handle, $chunk);
        };
        curl_setopt_array($curl, [
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_WRITEFUNCTION => $write,
            CURLOPT_TIMEOUT_MS => (int) ($timeoutS * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) min($timeoutS * 1000, 5000),
        ]);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        $why = curl_error($curl);
        if (is_resource($handle)) {
            fclose($handle);
        }
        if ($ok === false) {
            throw new TransportError("{$url}: {$why}");
        }
        if ($status === 200 && $handle === null) {
            file_put_contents($file, ''); // a 200 with no body replaces the file with nothing
        }

        return new HttpReply($status, $error);
    }
}
