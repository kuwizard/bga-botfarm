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

    /**
     * GET into a file. With `$resumeFrom` > 0 it asks for the rest (`Range: bytes=N-`) and appends if
     * the server answers 206; a server that ignores the header answers 200 with the whole file,
     * which replaces what was there. Only a 200 or 206 body is written: an error's body goes in the
     * reply (its first 2 KB), the file is left alone.
     *
     * @param array<string, string> $headers
     * @throws TransportError nothing answered, or the connection broke (the file keeps what arrived)
     */
    public function download(string $url, array $headers, string $file, int $resumeFrom, float $timeoutS): HttpReply;
}
