<?php

namespace App\Middlewares;

use Override;
use Slim\Psr7\Response;
use App\Utilities\RenamedPages;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Sends a request for a renamed page to its new path.
 *
 * 308 keeps the method and the body, so a form opened before the upgrade
 * still saves. The query string is kept as it is.
 */
final class RenamedPageMiddleware implements MiddlewareInterface
{
    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $uri = $request->getUri();
        // Folded the way the front controller folds it for AppRegistry
        $path = preg_replace('/([\\/\\.])\\1+/', '$1', $uri->getPath());
        $newPath = RenamedPages::currentPath((string) $path);
        if ($newPath === null) {
            return $handler->handle($request);
        }
        $query = $uri->getQuery();
        return (new Response(308))->withHeader('Location', $newPath . ($query !== '' ? "?$query" : ''));
    }
}
