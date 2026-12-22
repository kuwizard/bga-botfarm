<?php

declare(strict_types=1);

namespace Botfarm\Server\Notify;

use Botfarm\Common\Json;
use Botfarm\Server\Store\Meta;

/** Which alerts are turned off (`farm alerts on|off`): a JSON list of kinds in `server_meta`. */
final class AlertSettings
{
    public const string OFF_KEY = 'alerts.off';

    public function __construct(private readonly Meta $meta)
    {
    }

    public function isOn(AlertKind $kind): bool
    {
        return !in_array($kind->value, $this->off(), true);
    }

    public function set(AlertKind $kind, bool $on): void
    {
        $off = array_filter($this->off(), static fn(mixed $k): bool => $k !== $kind->value);
        if (!$on) {
            $off[] = $kind->value;
        }
        $this->meta->set(self::OFF_KEY, Json::encode(array_values($off), self::OFF_KEY));
    }

    /** @return array<mixed> */
    private function off(): array
    {
        $stored = $this->meta->get(self::OFF_KEY);
        $off = $stored === null ? [] : Json::decode($stored, self::OFF_KEY);

        return is_array($off) ? $off : [];
    }
}
