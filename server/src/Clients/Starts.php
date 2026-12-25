<?php

declare(strict_types=1);

namespace Botfarm\Server\Clients;

use Botfarm\Common\Protocol\ProtocolException;

/**
 * When a client that switches itself off is to be on again (H7): the setting `starts`, either times of the day
 * (`08:00, 22:00`) in the zone `starts_zone`, or `every 6 h`, counted from when it goes off.
 */
final readonly class Starts
{
    /** @param list<array{int, int}> $times hours and minutes; empty with `$everyH` */
    private function __construct(private array $times, private ?int $everyH, private \DateTimeZone $zone)
    {
    }

    /** @throws ProtocolException */
    public static function parse(string $text, string $zone): self
    {
        if (!in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw new ProtocolException("settings.starts_zone: not a time zone: \"{$zone}\"");
        }
        $zone = new \DateTimeZone($zone);
        if (preg_match('/^every (\d{1,3}) ?h$/D', $text, $m) === 1 && (int) $m[1] >= 1 && (int) $m[1] <= 168) {
            return new self([], (int) $m[1], $zone);
        }
        $times = [];
        foreach (explode(',', $text) as $time) {
            if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)$/D', trim($time), $m) !== 1) {
                throw new ProtocolException("settings.starts: expected times like \"08:00, 22:00\", or \"every 6 h\" (1 to 168), got \"{$text}\"");
            }
            $times[] = [(int) $m[1], (int) $m[2]];
        }

        return new self($times, null, $zone);
    }

    /** The start time that has just been; null with `every N h`, which has none of its own. */
    public function last(\DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $last = null;
        foreach ([0, -1] as $day) {
            foreach ($this->times as [$hour, $minute]) {
                $at = $now->setTimezone($this->zone)->modify("{$day} days")->setTime($hour, $minute);
                if ($at <= $now && ($last === null || $at > $last)) {
                    $last = $at;
                }
            }
        }

        return $last?->setTimezone(new \DateTimeZone('UTC'));
    }

    public function next(\DateTimeImmutable $now): \DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        if ($this->everyH !== null) {
            return $now->setTimezone($utc)->modify("+{$this->everyH} hours");
        }
        $next = null;
        foreach ([0, 1] as $day) {
            foreach ($this->times as [$hour, $minute]) {
                // From the date in its zone, so that 08:00 stays 08:00 when the clocks change
                $at = $now->setTimezone($this->zone)->modify("+{$day} days")->setTime($hour, $minute);
                if ($at > $now && ($next === null || $at < $next)) {
                    $next = $at;
                }
            }
        }

        return ($next ?? throw new \LogicException('A start time comes round every day'))->setTimezone($utc);
    }
}
