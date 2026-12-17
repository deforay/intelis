<?php

declare(strict_types=1);

namespace App\Http;

use App\Middlewares\CorsMiddleware;
use App\Registries\ContainerRegistry;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\App;
use Slim\Factory\AppFactory;

/**
 * Builds the main web application's routes: /internal first, then every
 * other path to $pages.
 *
 * public/index.php and the /internal endpoint tests both build the app here,
 * so the tests run the wiring that production runs.
 */
final class WebApp
{
    /** @return App<ContainerInterface|null> */
    public static function create(RequestHandlerInterface $pages): App
    {
        // The /internal routes name their handlers by class. Slim builds each
        // one, with its services, from this container.
        AppFactory::setContainer(ContainerRegistry::getContainer());
        $app = AppFactory::create();

        // Before the catch-all, so a path under /internal never reaches a page.
        InternalRoutes::register($app);

        $app->any(
            '/{path:.*}',
            fn(ServerRequestInterface $request): ResponseInterface => $pages->handle($request)
        );

        return $app;
    }

    /**
     * Adds the middleware so they run in the order listed, the first outermost.
     * Slim runs the last one added first, so they are added in reverse.
     *
     * @param App<ContainerInterface|null> $app
     * @param array<int, callable|MiddlewareInterface|string> $stack
     */
    public static function addMiddlewareStack(App $app, array $stack): void
    {
        foreach (array_reverse($stack) as $middleware) {
            $app->add($middleware);
        }
    }

    /**
     * The web app's CORS rule: any origin may call, never with the user's cookies.
     * A signed-in page's answer is never readable by another site.
     */
    public static function corsMiddleware(): CorsMiddleware
    {
        return new CorsMiddleware([
            "origin" => ["*"],
            "methods" => ["GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS"],
            "headers.allow" => ["Content-Type", "Authorization", "Accept"],
            "headers.expose" => ["*"],
            "credentials" => false,
            "cache" => 86400,
        ]);
    }
}
