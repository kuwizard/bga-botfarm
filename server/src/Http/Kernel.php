<?php

declare(strict_types=1);

namespace Botfarm\Server\Http;

use Botfarm\Common\Log;
use Botfarm\Common\Protocol\ProtocolException;

/**
 * Request in, response out: route, check access, run the handler, and turn every exception into
 * §4.3's error reply. Every reply carries `X-Request-Id`, and every exception is logged under
 * the same id, so an agent's error event and the server's log line can be matched up.
 */
final class Kernel
{
    /** @var \Closure(): string */
    private readonly \Closure $requestId;

    /** @param ?\Closure(): string $requestId a fixed id in tests */
    public function __construct(
        private readonly Router $router,
        private readonly Auth $auth,
        private readonly Log $log,
        ?\Closure $requestId = null,
    ) {
        $this->requestId = $requestId ?? static fn(): string => bin2hex(random_bytes(6));
    }

    public function handle(Request $request): Response
    {
        $id = ($this->requestId)();
        try {
            [$route, $params] = $this->router->match($request);
            $request = match ($route->access) {
                Access::Agent => $request->withClient($this->auth->agent($request)),
                Access::Ui => $this->checkUi($request),
                Access::Public => $request,
            };
            $response = ($route->handler)($request, $params);
        } catch (HttpError $e) {
            $this->logException('http_refused', $id, $request, $e, $e->status);
            $response = Response::error($e->status, $e->error, $e->getMessage())->withHeaders($e->headers);
        } catch (ProtocolException $e) {
            // A body that doesn't match the contract: the DTO's message names the bad field
            $this->logException('http_refused', $id, $request, $e, 400);
            $response = Response::error(400, 'bad_request', $e->getMessage());
        } catch (\Throwable $e) {
            $this->logException('http_exception', $id, $request, $e, 500);
            // The details stay in the log: the id is enough to find them
            $response = Response::error(500, 'internal', "Internal server error (request {$id}); see the server log");
        }

        return $response->withHeader('X-Request-Id', $id);
    }

    private function checkUi(Request $request): Request
    {
        $this->auth->ui($request);

        return $request;
    }

    private function logException(string $kind, string $id, Request $request, \Throwable $e, int $status): void
    {
        $context = [
            'request' => $id,
            'method' => $request->method,
            'path' => $request->path,
            'remote' => $request->remoteAddr,
            'status' => $status,
            'exception' => $e,
        ];
        $agent = $request->header('X-Botfarm-Agent');
        if ($agent !== null) {
            $context['agent'] = $agent;
        }
        $text = "{$request->method} {$request->path} → {$status}: {$e->getMessage()}";
        if ($status >= 500) {
            $context['trace'] = $e->getTraceAsString();
            $this->log->error($kind, $text, $context);
        } else {
            $this->log->warn($kind, $text, $context);
        }
    }
}
