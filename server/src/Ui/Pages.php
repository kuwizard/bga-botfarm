<?php

declare(strict_types=1);

namespace Botfarm\Server\Ui;

use Botfarm\Server\Http\Access;
use Botfarm\Server\Http\Request;
use Botfarm\Server\Http\Response;
use Botfarm\Server\Http\Router;

/**
 * The dashboard's pages (§8): shells only. `server/assets/*.js` fills them from the UI API.
 *
 * `botfarm-server status` probes `/`. The overview links to pages of later commits, which are
 * placeholders until then.
 */
final class Pages
{
    /** Path → what is there one day, and the commit that builds it. */
    private const array LATER = [
        '/clusters/{id}' => ['Failure cluster', 'G3'],
        '/failures/{id}' => ['Failure', 'G3'],
    ];

    public static function register(Router $router): void
    {
        $router->get('/', Access::Ui, static fn(): Response => Response::html(Template::page('overview', 'Botfarm', script: 'app.js')));
        // Whether there is such a run is for the API to say: the script shows its answer
        $router->get('/runs/{project}/{time}', Access::Ui, static function (Request $r, array $params): Response {
            $id = "{$params['project']}/{$params['time']}";

            return Response::html(Template::page('run', "{$id}, Botfarm", ['id' => $id], 'run.js'));
        });
        $router->get('/clients/{id}', Access::Ui, static fn(Request $r, array $params): Response => Response::html(
            Template::page('client', "Client {$params['id']}, Botfarm", ['id' => $params['id']], 'client.js'),
        ));
        foreach (self::LATER as $path => [$what, $commit]) {
            $router->get($path, Access::Ui, static function (Request $r, array $params) use ($what, $commit): Response {
                $name = "{$what} " . implode('/', $params);

                return Response::html(Template::page('later', "{$name}, Botfarm", ['name' => $name, 'commit' => $commit]));
            });
        }
    }
}
