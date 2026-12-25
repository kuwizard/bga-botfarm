<?php

declare(strict_types=1);

namespace Botfarm\Server\Api;

use Botfarm\Common\Clock;
use Botfarm\Common\Log;
use Botfarm\Common\Protocol\CommandKind;
use Botfarm\Common\Protocol\EventLevel;
use Botfarm\Common\Protocol\Reader;
use Botfarm\Server\Bundles\BundleException;
use Botfarm\Server\Clients\ClientError;
use Botfarm\Server\Clients\ClientService;
use Botfarm\Server\Failures\TriageError;
use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use Botfarm\Server\Projects\ProjectError;
use Botfarm\Server\Releases\TargetVersion;
use Botfarm\Server\Runs\CreatedRun;
use Botfarm\Server\Runs\RunError;
use Botfarm\Server\Runs\RunOptions;
use Botfarm\Server\Runs\RunService;
use Botfarm\Server\Scheduler\Away;
use Botfarm\Server\Store\Clients;
use Botfarm\Server\Store\Record\Client;
use Botfarm\Server\Store\Record\Run;
use Botfarm\Server\Store\Releases;
use Botfarm\Server\Store\Runs;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Ui\ClientDetails;
use Botfarm\Server\Ui\RunDetails;
use Botfarm\Server\Ui\State;
use Botfarm\Server\Ui\Sync;

/**
 * The dashboard's API (PLAN.md §8 F1): one state to poll, and the actions, which go through the same
 * services as the `farm` CLI. {@see \Botfarm\Server\Http\Auth::ui()} guards it, writes from other sites included.
 *
 * A run id has a slash in it (`nemesis/20261205-120110`), so it is two segments of the path. A body
 * with a bad field is a 400; something that can't be done now (a finished run to pause, an unknown
 * seed spec) is a 409 `refused`, whose message is the CLI's own.
 */
final class UiApi
{
    private const string RUN = '/api/ui/runs/{project}/{time}';
    private const string CLIENT = '/api/ui/clients/{id}';
    private const string ORIGIN = 'ui';

    public static function register(Router $router, Store $store, Clock $clock, Log $log, RunService $service): void
    {
        $state = new State($store, $clock);
        $router->get('/api/ui/state', Access::Ui, static fn(Request $r): Response => self::state($r, $state));

        $details = new RunDetails($store, $clock);
        $runs = new Runs($store);
        $router->get(self::RUN, Access::Ui, static function (Request $r, array $params) use ($details, $runs): Response {
            $run = self::findRun($runs, $params);

            return self::unlessKnown($r, $details->etag($run), static fn(): array => $details->toArray($run));
        });
        self::runs($router, $service, $runs);
        self::clientPage($router, new ClientDetails($store, $clock), new Clients($store));
        self::clients($router, new ClientService($store, $clock), new Clients($store));

        $sync = new Sync($store, $clock, $log);
        $router->post('/api/ui/sync', Access::Ui, static fn(): Response => Response::json($sync->run()));

        $away = new Away($store, $clock);
        $router->post('/api/ui/away', Access::Ui, static function (Request $r) use ($away): Response {
            Reader::of($r->json(), 'away', ['on'], strict: true)->bool('on') ? $away->start() : $away->stop();

            return Response::json(['away' => $away->toArray()]);
        });

        $target = new TargetVersion($store, $clock);
        $releases = new Releases($store);
        $router->post('/api/ui/agent/target', Access::Ui, static function (Request $r) use ($target, $releases): Response {
            $version = Reader::of($r->json(), 'target', ['version'], strict: true)->stringOrNull('version');
            $release = $version === null ? null : $releases->get($version) ?? throw HttpError::refused("No published agent {$version}");
            $target->set($release);

            return Response::json(['agent_target' => $release?->version]);
        });
    }

    private static function state(Request $r, State $state): Response
    {
        $zone = $r->queryString('tz') ?? 'UTC';
        if (!in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true)) {
            throw HttpError::badRequest("tz: not a time zone: \"{$zone}\"");
        }
        $zone = new \DateTimeZone($zone);

        return self::unlessKnown($r, $state->etag($zone), static fn(): array => $state->toArray($zone));
    }

    /**
     * The JSON with its ETag, or 304 when the page has it already.
     *
     * @param \Closure(): array<string, mixed> $read called after the ETag was read, so a write in between shows up in the next poll
     */
    public static function unlessKnown(Request $r, string $etag, \Closure $read): Response
    {
        if (in_array($etag, [trim($r->queryString('since') ?? '', '"'), trim($r->header('If-None-Match') ?? '', '"')], true)) {
            $response = Response::text('', 304);
        } else {
            $response = Response::json($read());
        }

        return $response->withHeader('ETag', "\"{$etag}\"");
    }

    private static function runs(Router $router, RunService $service, Runs $runs): void
    {
        $router->post('/api/ui/runs', Access::Ui, static function (Request $r) use ($service): Response {
            $options = self::runOptions($r->json());

            return self::created(self::orRefused(static fn(): CreatedRun => $service->create($options)));
        });
        /** @param \Closure(string, Request): Run $do */
        $action = static function (string $name, \Closure $do) use ($router, $runs): void {
            $router->post(self::RUN . "/{$name}", Access::Ui, static function (Request $r, array $params) use ($do, $runs): Response {
                $id = self::runId($runs, $params);
                $run = self::orRefused(static fn(): Run => $do($id, $r));

                return Response::json(['run' => $run->id, 'status' => $run->status->value, 'priority' => $run->priority, 'clients' => $run->clients]);
            });
        };
        $action('stop', static fn(string $id): Run => $service->stop($id));
        $action('pause', static fn(string $id): Run => $service->pause($id));
        $action('resume', static fn(string $id): Run => $service->resume($id));
        $action('priority', static fn(string $id, Request $r): Run => $service->setPriority(
            $id,
            Reader::of($r->json(), 'run', ['priority'], strict: true)->int('priority'),
        ));
        $action('clients', static fn(string $id, Request $r): Run => $service->setClients(
            $id,
            self::names(Reader::of($r->json(), 'run', ['clients'], strict: true), 'clients', optional: false),
        ));
        $name = static fn(Request $r): string => Reader::of($r->json(), 'run', ['client'], strict: true)->string('client');
        $action('include', static fn(string $id, Request $r): Run => $service->includeClient($id, $name($r)));
        $action('exclude', static fn(string $id, Request $r): Run => $service->excludeClient($id, $name($r)));
        $router->post(self::RUN . '/restart-on-current', Access::Ui, static function (Request $r, array $params) use ($service, $runs): Response {
            $id = self::runId($runs, $params);

            return self::created(self::orRefused(static fn(): CreatedRun => $service->restartOnCurrent($id, self::ORIGIN)));
        });
    }

    /** What the client page polls (F4): the client, and once a minute its charts. */
    private static function clientPage(Router $router, ClientDetails $details, Clients $clients): void
    {
        $find = static function (array $params) use ($clients): Client {
            /** @var array<string, string> $params */
            $client = self::findClient($clients, $params);

            // Its page would only offer what a retired client refuses
            return $client->retiredAt === null ? $client : throw HttpError::notFound("Client {$client->name} is retired");
        };
        $router->get(self::CLIENT, Access::Ui, static function (Request $r, array $params) use ($details, $find): Response {
            $client = $find($params);
            $asked = $r->queryString('level') ?? EventLevel::Info->value;
            $level = EventLevel::tryFrom($asked) ?? throw HttpError::badRequest("level: expected one of info|warn|error, got \"{$asked}\"");

            return self::unlessKnown($r, $details->etag($client, $level), static fn(): array => $details->toArray($client, $level));
        });
        $router->get(self::CLIENT . '/metrics', Access::Ui, static function (Request $r, array $params) use ($details, $find): Response {
            $client = $find($params);

            return self::unlessKnown($r, $details->metricsEtag($client), static fn(): array => $details->metrics($client));
        });
    }

    private static function clients(Router $router, ClientService $service, Clients $clients): void
    {
        /** @param \Closure(int, array<string, mixed>): array<string, mixed> $do */
        $action = static function (string $name, \Closure $do) use ($router, $clients): void {
            $router->post(self::CLIENT . "/{$name}", Access::Ui, static function (Request $r, array $params) use ($do, $clients): Response {
                $id = self::findClient($clients, $params)->id;
                // An action without fields needs no body
                $body = trim($r->body) === '' ? [] : $r->json();

                return Response::json(self::orRefused(static fn(): array => $do($id, $body)));
            });
        };
        $action('settings', static fn(int $id, array $body): array => ['settings' => $service->change($id, $body)]);
        $action('command', static function (int $id, array $body) use ($service): array {
            $read = Reader::of($body, 'command', ['kind', 'project'], strict: true);

            return ['command' => $service->command($id, $read->enum('kind', CommandKind::class), $read->stringOrNull('project', optional: true))];
        });
        $action('update', static function (int $id, array $body) use ($service): array {
            $read = Reader::of($body, 'update', ['version', 'mode'], strict: true);

            return ['command' => $service->update($id, $read->stringOrNull('version', optional: true), $read->stringOrNull('mode', optional: true) ?? 'drain')];
        });
        $action('power-off', static function (int $id, array $body) use ($service): array {
            return ['command' => $service->powerOff($id, Reader::of($body, 'power_off', ['until'], strict: true)->string('until'))];
        });
        $action('retire', static function (int $id, array $body) use ($service): array {
            Reader::of($body, 'retire', [], strict: true);

            return ['released' => $service->retire($id)];
        });
    }

    /** @param array<string, mixed> $body the fields of `farm run`; only `project` is required */
    private static function runOptions(array $body): RunOptions
    {
        $r = Reader::of($body, 'run', [
            'project', 'seeds', 'env', 'only', 'clients', 'priority', 'weight', 'offline_hours', 'replace', 'note',
        ], strict: true);

        return new RunOptions(
            $r->string('project'),
            $r->stringOrNull('seeds', optional: true) ?? '1',
            ($body['env'] ?? null) === null ? [] : $r->mapOf('env', static fn(mixed $v, string $p): string => Reader::checkString($v, $p, null), '/^[A-Z_][A-Z0-9_]*$/D'),
            $r->stringOrNull('only', optional: true),
            self::names($r, 'clients', optional: true),
            $r->intOrNull('priority', optional: true) ?? 0,
            $r->floatOrNull('weight', optional: true) ?? 1.0,
            $r->floatOrNull('offline_hours', optional: true),
            $r->boolOrNull('replace', optional: true) ?? false,
            $r->stringOrNull('note', optional: true),
            self::ORIGIN,
        );
    }

    /** @return ?list<string> client names; null = any client */
    public static function names(Reader $r, string $key, bool $optional): ?array
    {
        return $r->listOrNull($key, $optional) === null ? null : $r->stringList($key);
    }

    /** @param array<string, string> $params */
    private static function runId(Runs $runs, array $params): string
    {
        return self::findRun($runs, $params)->id;
    }

    /** @param array<string, string> $params */
    private static function findRun(Runs $runs, array $params): Run
    {
        $id = "{$params['project']}/{$params['time']}";

        return $runs->get($id) ?? throw HttpError::notFound("No run {$id}");
    }

    /** @param array<string, string> $params */
    private static function findClient(Clients $clients, array $params): Client
    {
        $id = preg_match('/^[1-9]\d{0,17}$/D', $params['id']) === 1 ? (int) $params['id'] : 0;

        return $clients->get($id) ?? throw HttpError::notFound("No client {$params['id']}");
    }

    public static function created(CreatedRun $created): Response
    {
        return Response::json([
            'run' => $created->run->id, 'games' => $created->run->total, 'seeds' => $created->run->seeds,
            'code' => $created->code, 'replaced' => $created->replaced, 'off' => (object) $created->off,
        ]);
    }

    /**
     * @template T
     * @param \Closure(): T $do
     * @return T
     * @throws HttpError 409 with the service's own message
     */
    public static function orRefused(\Closure $do): mixed
    {
        try {
            return $do();
        } catch (RunError | ProjectError | ClientError | BundleException | TriageError $e) {
            throw HttpError::refused($e->getMessage(), $e);
        }
    }
}
