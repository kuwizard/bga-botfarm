<?php

declare(strict_types=1);

namespace Botfarm\Agent\Http;

/** One HTTP call, behind an interface the tests fake. {@see CurlHttp} is the real one. */
interface HttpClient
{
    /**
     * @param array<string, string> $headers
     * @return HttpReply whatever the status is: a 401 or a 500 is an answer
     * @throws TransportError nothing answered (refused, timed out, no route)
     */
    public function post(string $url, array $headers, string $body, float $timeoutS): HttpReply;
}
