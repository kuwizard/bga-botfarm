<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

/**
 * What the farm reads of `tailscale status --json`. Tailscale warns that the format may change, so
 * anything missing is null or left out, never an exception.
 */
final readonly class TailscaleStatus
{
    /** @param list<TailscaleDevice> $peers */
    public function __construct(
        /** `Running`, `Stopped`, `NeedsLogin`, … */
        public string $state,
        public bool $magicDns,
        public ?TailscaleDevice $self,
        public array $peers,
    ) {
    }

    public static function parse(string $output): ?self
    {
        // The CLI may print a warning around the JSON (its version isn't the daemon's)
        $start = strpos($output, '{');
        $end = strrpos($output, '}');
        $data = $start === false || $end === false ? null : json_decode(substr($output, $start, $end - $start + 1), true);
        if (!is_array($data) || !is_string($data['BackendState'] ?? null)) {
            return null;
        }
        $tailnet = $data['CurrentTailnet'] ?? null;
        $peers = is_array($data['Peer'] ?? null) ? $data['Peer'] : [];

        return new self(
            $data['BackendState'],
            is_array($tailnet) && ($tailnet['MagicDNSEnabled'] ?? false) === true,
            TailscaleDevice::of($data['Self'] ?? null),
            array_values(array_filter(array_map(TailscaleDevice::of(...), $peers), static fn(?TailscaleDevice $d): bool => $d !== null)),
        );
    }

    public function running(): bool
    {
        return $this->state === 'Running' && $this->self !== null;
    }

    /** The name or address other devices reach this Mac at. */
    public function host(): ?string
    {
        return !$this->running() || $this->self === null ? null : ($this->magicDns ? $this->self->dnsName : $this->self->ip);
    }
}
