<?php

declare(strict_types=1);

namespace Botfarm\Server\Api;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\AckRequest;
use Botfarm\Common\Protocol\EnrollRequest;
use Botfarm\Common\Protocol\HeartbeatRequest;
use Botfarm\Common\Protocol\LeaseRequest;
use Botfarm\Common\Protocol\ResultsRequest;
use Botfarm\Server\Clients\CommandDelivery;
use Botfarm\Server\Clients\Enrollment;
use Botfarm\Server\Clients\Heartbeats;
use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use Botfarm\Server\Scheduler\ResultIngest;
use Botfarm\Server\Scheduler\Scheduler;
use Botfarm\Server\Store\Store;

/** The agent's endpoints (§4.3). Release downloads come in E7; the bundles are {@see BundleApi}. */
final class AgentApi
{
    public static function register(Router $router, Store $store, Clock $clock): void
    {
        $enrollment = new Enrollment($store, $clock);
        $heartbeats = new Heartbeats($store, $clock);
        $commands = new CommandDelivery($store);
        $scheduler = new Scheduler($store, $clock);
        $ingest = new ResultIngest($store, $clock);

        // No bearer yet: the body carries the one-time enroll token
        $router->post('/api/agent/enroll', Access::Public, static fn(Request $r): Response => Response::json(
            $enrollment->enroll(EnrollRequest::fromArray($r->json()))->toArray(),
        ));
        $router->post('/api/agent/heartbeat', Access::Agent, static fn(Request $r): Response => Response::json(
            $heartbeats->receive($r->client(), HeartbeatRequest::fromArray($r->json()))->toArray(),
        ));
        $router->post('/api/agent/lease', Access::Agent, static fn(Request $r): Response => Response::json(
            $scheduler->lease($r->client(), LeaseRequest::fromArray($r->json()))->toArray(),
        ));
        $router->post('/api/agent/results', Access::Agent, static fn(Request $r): Response => Response::json(
            $ingest->ingest($r->client(), ResultsRequest::fromArray($r->json()))->toArray(),
        ));
        $router->post('/api/agent/ack', Access::Agent, static function (Request $r) use ($commands, $clock): Response {
            $commands->ack($r->client()->id, AckRequest::fromArray($r->json()), $clock->now());

            return Response::json(new \stdClass());
        });
    }
}
