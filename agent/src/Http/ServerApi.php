<?php

declare(strict_types=1);

namespace Botfarm\Agent\Http;

use Botfarm\Common\Json;
use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\Dto;
use Botfarm\Common\Protocol\EnrollRequest;
use Botfarm\Common\Protocol\EnrollResponse;
use Botfarm\Common\Protocol\ErrorResponse;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\HeartbeatResponse;
use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\LeaseResponse;
use Botfarm\Common\Protocol\ProtocolException;
use Botfarm\Common\Protocol\ResultsRequest;
use Botfarm\Common\Protocol\ResultsResponse;

/** The agent's calls to the server (PLAN.md §4.3): typed, with every failure as an {@see ApiException}. */
final class ServerApi
{
    public const float TIMEOUT_S = 10.0;
    /** A vendor bundle is tens of MB, and the laptop's line may be slow */
    public const float DOWNLOAD_TIMEOUT_S = 600.0;

    public function __construct(
        private readonly HttpClient $http,
        private readonly string $server,
        private readonly ?string $token,
        private readonly string $agentVersion,
    ) {
    }

    /** No bearer: the enroll token is in the body. */
    public function enroll(EnrollRequest $request): EnrollResponse
    {
        $data = $this->post('/api/agent/enroll', $request, self::TIMEOUT_S, bearer: false);

        return $this->parsed(fn() => EnrollResponse::fromArray($data), 'enroll');
    }

    public function heartbeat(HeartbeatRequest $request, float $timeoutS = self::TIMEOUT_S): HeartbeatResponse
    {
        $data = $this->post('/api/agent/heartbeat', $request, $timeoutS, bearer: true);

        return $this->parsed(fn() => HeartbeatResponse::fromArray($data), 'heartbeat');
    }

    public function ack(AckRequest $request): void
    {
        $this->post('/api/agent/ack', $request, self::TIMEOUT_S, bearer: true);
    }

    public function lease(LeaseRequest $request): LeaseResponse
    {
        $data = $this->post('/api/agent/lease', $request, self::TIMEOUT_S, bearer: true);

        return $this->parsed(fn() => LeaseResponse::fromArray($data), 'lease');
    }

    public function results(ResultsRequest $request, float $timeoutS = self::TIMEOUT_S): ResultsResponse
    {
        $data = $this->post('/api/agent/results', $request, $timeoutS, bearer: true);

        return $this->parsed(fn() => ResultsResponse::fromArray($data), 'results');
    }

    /**
     * A bundle download (§4.3): `$path` is the lease reply's `url`, relative to the server. It is
     * written to `$file`, from byte `$resumeFrom` on when the file is a partial one (the server may
     * send the whole file again; the file is then replaced).
     *
     * @throws ApiException 404 `not_found` (pruned), 416 `bad_range` (the partial file is longer than
     *         the bundle), `unreachable` (also when the connection breaks halfway: the file keeps
     *         what arrived, to resume from)
     */
    public function download(string $path, string $file, int $resumeFrom = 0): void
    {
        try {
            $reply = $this->http->download(
                $this->server . $path,
                ['Authorization' => 'Bearer ' . $this->token, 'X-Botfarm-Agent' => $this->agentVersion],
                $file,
                $resumeFrom,
                self::DOWNLOAD_TIMEOUT_S,
            );
        } catch (TransportError $e) {
            throw new ApiException(0, 'unreachable', $e->getMessage());
        }
        if ($reply->status === 200 || $reply->status === 206) {
            return;
        }
        if ($reply->status === 416) {
            throw new ApiException(416, 'bad_range', "{$path}: the partial file does not fit the bundle");
        }
        try {
            $error = ErrorResponse::fromArray(Json::decode($reply->body, $path));
        } catch (\JsonException | ProtocolException) {
            throw new ApiException($reply->status, 'bad_reply', "{$path} answered {$reply->status}");
        }
        throw new ApiException($reply->status, $error->error, $error->message);
    }

    /**
     * @template T
     * @param \Closure(): T $parse
     * @return T
     */
    private function parsed(\Closure $parse, string $what): mixed
    {
        try {
            return $parse();
        } catch (ProtocolException $e) {
            // A server newer than the agent may have changed a field: say so, don't crash the loop
            throw new ApiException(200, 'bad_reply', "The {$what} reply breaks the contract: {$e->getMessage()}");
        }
    }

    private function post(string $path, Dto $body, float $timeoutS, bool $bearer): mixed
    {
        $headers = ['X-Botfarm-Agent' => $this->agentVersion];
        if ($bearer) {
            $headers['Authorization'] = 'Bearer ' . $this->token;
        }
        try {
            $reply = $this->http->post($this->server . $path, $headers, Json::encode($body->toArray(), $path), $timeoutS);
        } catch (TransportError $e) {
            throw new ApiException(0, 'unreachable', $e->getMessage());
        }
        try {
            $data = Json::decode($reply->body, $path);
        } catch (\JsonException $e) {
            // A proxy's HTML page, or a server that died halfway: not an answer of ours
            throw new ApiException($reply->status, 'bad_reply', "{$path} answered {$reply->status} with something that is not JSON");
        }
        if ($reply->status >= 400) {
            try {
                $error = ErrorResponse::fromArray($data);
            } catch (ProtocolException) {
                throw new ApiException($reply->status, 'bad_reply', "{$path} answered {$reply->status} without an error code");
            }
            throw new ApiException($reply->status, $error->error, $error->message);
        }
        if ($reply->status >= 300) {
            throw new ApiException($reply->status, 'bad_reply', "{$path} answered {$reply->status}");
        }

        return $data;
    }
}
