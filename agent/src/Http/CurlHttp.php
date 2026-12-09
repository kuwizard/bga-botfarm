<?php

declare(strict_types=1);

namespace Botfarm\Agent\Http;

/**
 * The real HTTP client, with `curl_multi` (PLAN.md §7.2). Called inside a Fiber (the agent's tasks),
 * a transfer yields between reads, so the loop goes on watching the workers. Outside one (`enroll`,
 * the goodbye) it blocks until the answer, or the timeout.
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
        $error = self::perform($curl);
        if ($error !== null) {
            throw new TransportError("{$url}: {$error}");
        }

        return new HttpReply(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), (string) curl_multi_getcontent($curl));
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
        try {
            $why = self::perform($curl);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        if ($why !== null) {
            throw new TransportError("{$url}: {$why}");
        }
        if ($status === 200 && $handle === null) {
            file_put_contents($file, ''); // a 200 with no body replaces the file with nothing
        }

        return new HttpReply($status, $error);
    }

    /** @return ?string what went wrong with the transfer; null when an answer arrived */
    private static function perform(\CurlHandle $curl): ?string
    {
        $multi = curl_multi_init();
        curl_multi_add_handle($multi, $curl);
        try {
            do {
                $code = curl_multi_exec($multi, $running);
                if ($code !== CURLM_OK) {
                    return (string) curl_multi_strerror($code); // @codeCoverageIgnore
                }
                if ($running > 0) {
                    // Wait for bytes: briefly when there is a loop to go back to
                    $fiber = \Fiber::getCurrent();
                    curl_multi_select($multi, $fiber === null ? 0.25 : 0.02);
                    if ($fiber !== null) {
                        \Fiber::suspend();
                    }
                }
            } while ($running > 0);
            $info = curl_multi_info_read($multi);
            $result = is_array($info) ? $info['result'] : CURLE_OK;

            if ($result === CURLE_OK) {
                return null;
            }
            $why = curl_error($curl);

            return $why !== '' ? $why : (string) curl_strerror($result);
        } finally {
            curl_multi_remove_handle($multi, $curl);
        }
    }
}
