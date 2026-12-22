<?php

declare(strict_types=1);

namespace Botfarm\Server\Notify;

/** Where alerts go. macOS only for now (Q-BF-6); a phone would be another implementation. */
interface Channel
{
    /** @return ?string why it could not be sent; null when it was */
    public function send(string $title, string $message): ?string;
}
