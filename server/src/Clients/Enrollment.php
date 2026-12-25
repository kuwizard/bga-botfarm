<?php

declare(strict_types=1);

namespace Botfarm\Server\Clients;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\EnrollRequest;
use Botfarm\Common\Protocol\EnrollResponse;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Time;
use Botfarm\Server\Http\Auth;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\EnrollTokens;
use Botfarm\Server\Store\Events;
use Botfarm\Server\Store\Record\EnrollToken;
use Botfarm\Server\Store\Store;

/**
 * Enroll tokens and enrollment (§4.3, B3).
 *
 * An enroll token is one-time and short-lived (24 h by default, §13.10: it ends up in a URL and
 * maybe in shell history). Enrolling consumes it and gives the client its own bearer token, which
 * is shown once: the server keeps only both tokens' sha256.
 */
final class Enrollment
{
    public const int DEFAULT_TTL_S = 86400;

    /** A new client's settings (B3): automatic workers, every project, not paused. */
    public const array DEFAULT_SETTINGS = [
        'max_workers' => null,
        'projects' => ['*'],
        'paused' => false,
        'mem_floor_pct' => 12,
        'offline_buffer_min' => 10,
    ];

    /** The enroll fields that have a column of their own, or are a secret, and so stay out of `info`. */
    private const array NOT_INFO = ['enroll_token', 'name', 'location', 'agent_version'];

    private readonly Clients $clients;
    private readonly EnrollTokens $tokens;
    private readonly Events $events;

    public function __construct(private readonly Store $store, private readonly Clock $clock)
    {
        $this->clients = new Clients($store);
        $this->tokens = new EnrollTokens($store);
        $this->events = new Events($store);
    }

    /** @return array{token: string, expires_at: \DateTimeImmutable} the token is shown once and stored hashed */
    public function createToken(int $ttlSeconds = self::DEFAULT_TTL_S): array
    {
        if ($ttlSeconds < 1) {
            throw new \InvalidArgumentException("An enroll token lives at least 1 s, got {$ttlSeconds}");
        }
        $token = bin2hex(random_bytes(16));
        $now = $this->clock->now();
        $expiresAt = $now->modify("+{$ttlSeconds} seconds");
        $this->tokens->add(Auth::hashToken($token), $now, $expiresAt);

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    /**
     * Whether an enroll token lets its bearer download the installer and the agent (H2). A used one still
     * does until it expires, so an install that broke off after enrolling is finished by the same command.
     *
     * @throws HttpError 401 when it is unknown or expired
     */
    public function checkInstaller(string $token): void
    {
        $record = $this->tokens->get(Auth::hashToken($token)) ?? throw self::unknownToken();
        if ($record->expiresAt <= $this->clock->now()) {
            throw self::expiredToken($record);
        }
    }

    /**
     * Creates the client, or, for a name that exists, gives it a new token and the new machine's
     * info (a reinstall, a new disk). The old token stops working.
     *
     * @throws HttpError 401 when the enroll token is unknown, used or expired
     */
    public function enroll(EnrollRequest $request): EnrollResponse
    {
        return $this->store->transaction(function () use ($request): EnrollResponse {
            $now = $this->clock->now();
            $hash = Auth::hashToken($request->enrollToken);
            $token = $this->tokens->get($hash) ?? throw self::unknownToken();
            if ($token->usedBy !== null) {
                throw HttpError::unauthorized('This enroll token was used already; make a new one with `farm enroll-token`');
            }
            if ($token->expiresAt <= $now) {
                throw self::expiredToken($token);
            }

            $clientToken = bin2hex(random_bytes(32));
            $info = array_diff_key($request->toArray(), array_flip(self::NOT_INFO));
            $existing = $this->clients->byName($request->name);
            if ($existing !== null) {
                $id = $existing->id;
                $this->clients->reenroll($id, $request->location, Auth::hashToken($clientToken), $info, $request->agentVersion);
                $this->events->add($id, null, EventLevel::Info, 'client_reenrolled', "{$request->name} enrolled again from {$request->hostname}", $now);
            } else {
                $id = $this->clients->add($request->name, $request->location, Auth::hashToken($clientToken), $info, self::DEFAULT_SETTINGS, $now);
                $this->clients->setInfo($id, $info, $request->agentVersion);
                $this->events->add($id, null, EventLevel::Info, 'client_enrolled', "{$request->name} enrolled from {$request->hostname}", $now);
            }
            // BEGIN IMMEDIATE holds the write lock, so the checks above still hold here
            $used = $this->tokens->use($hash, $id, $now);
            assert($used === 1, 'The enroll token changed inside the transaction');

            return new EnrollResponse($id, $clientToken);
        });
    }

    private static function unknownToken(): HttpError
    {
        return HttpError::unauthorized('Unknown enroll token; make one with `farm enroll-token`');
    }

    private static function expiredToken(EnrollToken $token): HttpError
    {
        return HttpError::unauthorized('This enroll token expired at ' . Time::format($token->expiresAt) . '; make a new one with `farm enroll-token`');
    }
}
