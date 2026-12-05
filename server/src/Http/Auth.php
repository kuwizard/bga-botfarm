<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Record\Client;

/**
 * Who may call what (§4.3, D-BF-4, Q-BF-5).
 *
 * - An **agent** proves itself with its bearer token. The server keeps only the token's sha256
 *   (`clients.token_hash`), so a copy of `state.db` doesn't let anyone post results.
 * - The **dashboard** has no password: being on localhost or the tailnet (`100.64.0.0/10`) is
 *   enough, since only Pavel's devices are on it. The server binds to those addresses only
 *   (B5); this check is the second lock, for a bind address set wrong by hand.
 */
final class Auth
{
    /** The tailnet's addresses: Tailscale gives every device one from the CGNAT range. */
    private const string TAILNET_V4 = '100.64.0.0/10';
    private const string LOOPBACK_V4 = '127.0.0.0/8';

    public function __construct(private readonly Clients $clients)
    {
    }

    /** What `clients.token_hash` stores for a token. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * @throws HttpError 401 when the token is missing, unknown, or its client is retired
     */
    public function agent(Request $request): Client
    {
        $token = $request->bearer() ?? throw HttpError::unauthorized('Missing "Authorization: Bearer <token>"');
        $hash = self::hashToken($token);
        $client = $this->clients->byTokenHash($hash);
        // The lookup goes by the hash, an index hit; hash_equals re-checks it in constant time so
        // that no comparison in PHP leaks how much of a guessed hash was right
        if ($client === null || !hash_equals($client->tokenHash, $hash)) {
            throw HttpError::unauthorized('Unknown client token; enroll again');
        }
        if ($client->retiredAt !== null) {
            throw HttpError::unauthorized("Client {$client->name} is retired");
        }

        return $client;
    }

    /**
     * @throws HttpError 403 from any other address, or for a cross-site write
     */
    public function ui(Request $request): void
    {
        if (!self::isUiAddress($request->remoteAddr)) {
            throw HttpError::forbidden("The dashboard answers on localhost and the tailnet only, not {$request->remoteAddr}");
        }
        // No password means any web page open in Pavel's browser could POST to localhost:8787
        // (stop a run, retire a client). A browser always sends Origin on a cross-site POST, so a
        // write whose Origin isn't this server is refused. GETs change nothing.
        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            $origin = $request->header('Origin');
            if ($origin !== null && !self::sameOrigin($origin, $request->header('Host'))) {
                throw HttpError::forbidden("Cross-site request from {$origin} refused");
            }
        }
    }

    /** Loopback (IPv4, IPv6, and IPv4 mapped into IPv6) or the tailnet's IPv4 range. */
    public static function isUiAddress(string $address): bool
    {
        $binary = @inet_pton($address);
        if ($binary === false) {
            return false;
        }
        if (strlen($binary) === 16) {
            if ($binary === inet_pton('::1')) {
                return true;
            }
            // ::ffff:a.b.c.d, what a dual-stack socket reports for an IPv4 peer
            if (str_starts_with($binary, str_repeat("\0", 10) . "\xff\xff")) {
                $binary = substr($binary, 12);
            } else {
                return false;
            }
        }

        return self::inRange($binary, self::LOOPBACK_V4) || self::inRange($binary, self::TAILNET_V4);
    }

    /** @param string $binary a packed IPv4 address */
    private static function inRange(string $binary, string $cidr): bool
    {
        [$network, $bits] = explode('/', $cidr);
        $ip = unpack('N', $binary);
        $net = unpack('N', (string) inet_pton($network));
        $mask = (0xFFFFFFFF << (32 - (int) $bits)) & 0xFFFFFFFF;

        return $ip !== false && $net !== false && ($ip[1] & $mask) === ($net[1] & $mask);
    }

    private static function sameOrigin(string $origin, ?string $host): bool
    {
        $parts = parse_url($origin);
        if ($host === null || !is_array($parts) || !isset($parts['host'])) {
            return false; // "null" (a sandboxed frame, a file:// page) or garbage
        }
        $originHost = $parts['host'] . (isset($parts['port']) ? ":{$parts['port']}" : '');

        return strcasecmp($originHost, $host) === 0;
    }
}
