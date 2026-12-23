<?php

declare(strict_types=1);

namespace Botfarm\Server\Service;

/** A device of the tailnet, from `tailscale status --json`. */
final readonly class TailscaleDevice
{
    public function __construct(
        /** `attic-laptop.tail1234.ts.net` */
        public string $dnsName,
        /** What the computer calls itself */
        public string $hostName,
        public string $ip,
        /** When its login ends and it drops off the tailnet; null once key expiry is disabled */
        public ?\DateTimeImmutable $keyExpiry,
    ) {
    }

    /** null for anything without a name and an address of the tailnet. */
    public static function of(mixed $data): ?self
    {
        if (!is_array($data) || !is_string($data['DNSName'] ?? null) || $data['DNSName'] === '' || !is_array($data['TailscaleIPs'] ?? null)) {
            return null;
        }
        $ips = array_filter($data['TailscaleIPs'], static fn(mixed $ip): bool => is_string($ip) && Tailscale::isTailnetIp($ip));
        $ip = reset($ips);
        if (!is_string($ip)) {
            return null;
        }
        $expiry = is_string($data['KeyExpiry'] ?? null) ? date_create_immutable($data['KeyExpiry']) : false;

        return new self(
            rtrim($data['DNSName'], '.'),
            is_string($data['HostName'] ?? null) ? $data['HostName'] : '',
            $ip,
            // Go writes "no time" as the year 1
            $expiry === false || $expiry->getTimestamp() <= 0 ? null : $expiry,
        );
    }

    /** `attic-laptop`: what `ssh` and a browser on the tailnet call it. */
    public function name(): string
    {
        return explode('.', $this->dnsName)[0];
    }
}
