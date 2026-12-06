<?php

declare(strict_types=1);

namespace Botfarm\Tests\Agent;

use Botfarm\Agent\System\Capture;

final class FakeCapture implements Capture
{
    public bool $done = false;

    public function __construct(private readonly ?string $output)
    {
    }

    public function finished(): bool
    {
        return $this->done;
    }

    public function output(): ?string
    {
        return $this->done ? $this->output : null;
    }
}
