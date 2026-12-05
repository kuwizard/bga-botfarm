<?php

declare(strict_types=1);

namespace Botfarm\Server\Store;

/**
 * Bytes for a BLOB column (a failure's gzipped text, D-BF-2). Bound as a LOB, so SQLite stores
 * them as a blob, not as text that isn't valid UTF-8.
 */
final readonly class Blob
{
    public function __construct(public string $bytes)
    {
    }
}
