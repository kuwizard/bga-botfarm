<?php

declare(strict_types=1);

namespace Botfarm\Agent\Http;

final readonly class HttpReply
{
    public function __construct(public int $status, public string $body)
    {
    }
}
