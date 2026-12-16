<?php

declare(strict_types=1);

namespace App\Http;

use Slim\App;
use Psr\Http\Message\ResponseInterface;
use Slim\Routing\RouteCollectorProxy;
use App\HttpHandlers\Internal\SampleTypesHandler;
use App\HttpHandlers\Internal\SiteOptionsHandler;
use App\HttpHandlers\Internal\TestingPointsHandler;
use App\HttpHandlers\Internal\ValueInUseHandler;
use App\Middlewares\App\InternalRequestGuardMiddleware;

/**
 * /internal: the endpoints this application's own pages call, and nothing
 * else does.
 *
 * Register these before the catch-all page route, so a path under /internal
 * never reaches a file. InternalRequestGuardMiddleware admits only a
 * signed-in, same-origin request carrying the CSRF token. The ACL
 * middleware leaves /internal alone, so each handler checks the privilege
 * it needs.
 */
final class InternalRoutes
{
    public const PREFIX = '/internal';

    /** @param App<\Psr\Container\ContainerInterface|null> $app */
    public static function register(App $app): void
    {
        $app->group(self::PREFIX, function (RouteCollectorProxy $group): void {
            $group->post('/value-in-use', ValueInUseHandler::class);
            $group->post('/site-options', SiteOptionsHandler::class);
            $group->post('/sample-types', SampleTypesHandler::class);
            $group->post('/testing-points', TestingPointsHandler::class);

            // Anything else under /internal is not found. It must never fall
            // through to the catch-all: the ACL middleware skips /internal.
            // Not static: Slim binds a route closure to its container.
            $group->any('[/{rest:.*}]', fn(): ResponseInterface => ApiV2Response::error(
                'not_found',
                _translate('Not found.'),
                404
            ));
        })->add(new InternalRequestGuardMiddleware());
    }
}
