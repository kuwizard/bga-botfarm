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
 * `botfarm-server status` probes `/`.
 */
final class Pages
{
    public static function register(Router $router): void
    {
        $router->get('/', Access::Ui, static fn(): Response => Response::html(Template::page('overview', 'Botfarm', script: 'app.js')));
        // Whether there is such a run is for the API to say: the script shows its answer
        $router->get('/runs/{project}/{time}', Access::Ui, static function (Request $r, array $params): Response {
            $id = "{$params['project']}/{$params['time']}";

            return Response::html(Template::page('run', "{$id}, Botfarm", ['id' => $id], 'run.js'));
        });
        $router->get('/failures', Access::Ui, static fn(): Response => Response::html(Template::page('failures', 'Failures, Botfarm', script: 'failures.js')));
        foreach (['clients' => ['client', 'Client'], 'clusters' => ['cluster', 'Cluster'], 'failures' => ['failure', 'Failure']] as $path => [$name, $title]) {
            $router->get("/{$path}/{id}", Access::Ui, static fn(Request $r, array $params): Response => Response::html(
                Template::page($name, "{$title} {$params['id']}, Botfarm", ['id' => $params['id']], "{$name}.js"),
            ));
        }
    }
}
