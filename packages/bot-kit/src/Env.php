<?php

declare(strict_types=1);

namespace Botfarm\Kit;

/** Environment variables, where an empty one counts as not set. */
final class Env
{
    public static function get(string $name): ?string
    {
        $value = getenv($name);

        return $value === false || $value === '' ? null : $value;
    }
}
