<?php

declare(strict_types=1);

namespace Botfarm\Server\Api;

use Botfarm\Common\Clock;
use Botfarm\Common\Protocol\Reader;
use Botfarm\Server\Failures\History;
use Botfarm\Server\Failures\Replays;
use Botfarm\Server\Failures\Triage;
use Botfarm\Server\Failures\TriageError;
use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\HttpError;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;
use Botfarm\Server\Runs\CreatedRun;
use Botfarm\Server\Store\Clusters;
use Botfarm\Server\Store\ClusterStatus;
use Botfarm\Server\Store\Failures;
use Botfarm\Server\Store\LinkKind;
use Botfarm\Server\Store\NoteAuthor;
use Botfarm\Server\Store\Record\Cluster;
use Botfarm\Server\Store\Store;
use Botfarm\Server\Ui\FailurePages;

/**
 * The failure pages' part of the UI API (G3): what they poll, and the triage, which goes through {@see Triage} as
 * the CLI's does. Errors are as in {@see UiApi}: 400 for a bad field, 404 for no such cluster, 409 with the CLI's
 * message for what can't be done. A note written here is Pavel's; Claude uses the CLI.
 */
final class TriageApi
{
    private const string CLUSTER = '/api/ui/clusters/{id}';

    private const int MEMBERS = 200;
    private const int MAX_MEMBERS = 10_000;

    public static function register(Router $router, Store $store, Clock $clock, History $history): void
    {
        $pages = new FailurePages($store, $clock);
        $clusters = new Clusters($store);
        $failures = new Failures($store);

        $router->get('/api/ui/failures', Access::Ui, static fn(Request $r): Response => UiApi::unlessKnown($r, $pages->listEtag(), $pages->list(...)));
        $router->get(self::CLUSTER, Access::Ui, static function (Request $r, array $params) use ($pages, $clusters): Response {
            $cluster = self::findCluster($clusters, $params);
            $members = self::members($r);

            return UiApi::unlessKnown($r, $pages->clusterEtag($cluster, $members), static fn(): array => $pages->cluster($cluster, $members));
        });
        $router->get('/api/ui/failures/{id}', Access::Ui, static function (Request $r, array $params) use ($pages, $failures): Response {
            $failure = $failures->get(self::id($params)) ?? throw HttpError::notFound("No failure {$params['id']}");

            return UiApi::unlessKnown($r, $pages->failureEtag($failure), static fn(): array => $pages->failure($failure));
        });
        self::actions($router, $clusters, new Triage($store, $clock, $history));
    }

    /** The replay (G4) makes a run, so its reply is that of `POST /api/ui/runs`. */
    public static function registerReplay(Router $router, Store $store, Replays $replays): void
    {
        $clusters = new Clusters($store);
        $router->post(self::CLUSTER . '/replay', Access::Ui, static function (Request $r, array $params) use ($clusters, $replays): Response {
            $id = self::findCluster($clusters, $params)->id;
            $body = Reader::of($r->json(), 'replay', ['failures', 'code', 'clients'], strict: true);
            $failures = $body->listOrNull('failures', optional: true) === null ? null : $body->intList('failures', 1);
            $code = $body->stringOrNull('code', optional: true);
            $names = UiApi::names($body, 'clients', optional: true);

            return UiApi::created(UiApi::orRefused(static fn(): CreatedRun => $replays->create($id, $failures, $code, $names)));
        });
    }

    private static function actions(Router $router, Clusters $clusters, Triage $triage): void
    {
        self::action($router, $clusters, 'status', ['status', 'fixed_in'], static fn(int $id, Reader $b): Cluster => $triage->setStatus(
            $id,
            $b->enum('status', ClusterStatus::class),
            $b->stringOrNull('fixed_in', optional: true),
        ));
        self::action($router, $clusters, 'note', ['body'], static fn(int $id, Reader $b): Cluster => $triage->note($id, NoteAuthor::Pavel, $b->string('body')));
        self::action($router, $clusters, 'delete-note', ['note'], static fn(int $id, Reader $b): Cluster => $triage->deleteNote($id, $b->int('note', 1)));
        self::action($router, $clusters, 'link', ['kind', 'ref'], static fn(int $id, Reader $b): Cluster => $triage->link($id, $b->enum('kind', LinkKind::class), $b->string('ref')));
        self::action($router, $clusters, 'unlink', ['kind', 'ref'], static fn(int $id, Reader $b): Cluster => $triage->unlink($id, $b->enum('kind', LinkKind::class), $b->string('ref')));
        self::action($router, $clusters, 'merge', ['into'], static fn(int $id, Reader $b): Cluster => $triage->merge($id, $b->int('into', 1)));
        self::action($router, $clusters, 'split', ['failures'], static fn(int $id, Reader $b): Cluster => $triage->split($id, $b->intList('failures', 1)));
    }

    /**
     * @param list<string> $fields what the body may have
     * @param \Closure(int, Reader): Cluster $do
     */
    private static function action(Router $router, Clusters $clusters, string $name, array $fields, \Closure $do): void
    {
        $router->post(self::CLUSTER . "/{$name}", Access::Ui, static function (Request $r, array $params) use ($name, $fields, $do, $clusters): Response {
            $id = self::findCluster($clusters, $params)->id;
            $body = Reader::of($r->json(), $name, $fields, strict: true);
            try {
                $cluster = $do($id, $body);
            } catch (TriageError $e) {
                throw HttpError::refused($e->getMessage(), $e);
            }

            return Response::json(['cluster' => $cluster->id, 'status' => $cluster->status->value, 'count' => $cluster->count]);
        });
    }

    /** `?members=`: how many failures to list. */
    private static function members(Request $r): int
    {
        $asked = $r->queryString('members');
        if ($asked === null) {
            return self::MEMBERS;
        }
        if (preg_match('/^[1-9]\d{0,4}$/D', $asked) !== 1 || (int) $asked > self::MAX_MEMBERS) {
            throw HttpError::badRequest('members: expected 1 to ' . self::MAX_MEMBERS . ", got \"{$asked}\"");
        }

        return (int) $asked;
    }

    /** @param array<string, string> $params */
    private static function findCluster(Clusters $clusters, array $params): Cluster
    {
        return $clusters->get(self::id($params)) ?? throw HttpError::notFound("No cluster {$params['id']}");
    }

    /**
     * @param array<string, string> $params
     * @return int 0, which no row has, for what isn't an id
     */
    private static function id(array $params): int
    {
        return preg_match('/^[1-9]\d{0,17}$/D', $params['id']) === 1 ? (int) $params['id'] : 0;
    }
}
