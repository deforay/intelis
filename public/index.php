<?php

declare(strict_types=1);

// Upgrade-in-progress bounce. Must run before any require so a half-replaced
// codebase cannot be loaded. Marker files are dropped/removed by scripts/upgrade.sh
// when invoked with --maintenance.
if (is_file(__DIR__ . '/.maintenance')) {
    http_response_code(503);
    header('Retry-After: 120');
    header('Cache-Control: no-store');
    header('Content-Type: text/html; charset=utf-8');
    $__maintPage = __DIR__ . '/.intelis-maintenance.html';
    if (is_file($__maintPage)) {
        readfile($__maintPage);
    } else {
        echo '<!doctype html><html><head><meta charset="utf-8">'
            . '<title>Upgrade in progress</title>'
            . '<meta http-equiv="refresh" content="15"></head>'
            . '<body style="font-family:sans-serif;max-width:640px;margin:3em auto;padding:1em;">'
            . '<h1>Upgrade in progress</h1>'
            . '<p>This Intelis instance is being updated. Please retry in a moment.</p>'
            . '</body></html>';
    }
    exit;
}

use Slim\Factory\AppFactory;
use Slim\Factory\ServerRequestCreatorFactory;
use Slim\ResponseEmitter;

use Psr\Http\Message\ServerRequestInterface as ServerRequestInterface;
use Psr\Http\Message\ResponseInterface as ResponseInterface;
use Psr\Http\Server\RequestHandlerInterface;

use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Middlewares\CorsMiddleware;
use App\Middlewares\RenamedPageMiddleware;
use App\Middlewares\App\AclMiddleware;
use App\Middlewares\App\CSRFMiddleware;
use App\Middlewares\App\AppAuthMiddleware;
use App\Http\InternalRoutes;
use App\Middlewares\SystemAdminAuthMiddleware;
use App\Middlewares\ErrorHandlerMiddleware;
use App\HttpHandlers\LegacyRequestHandler;

require_once dirname(__DIR__) . DIRECTORY_SEPARATOR . 'bootstrap.php';

/**
 * Helper: add middleware in FIFO order while respecting Slim's LIFO execution.
 *
 * @param \Slim\App $app
 * @param array<int, callable|object|string> $stack
 */
function addMiddlewareStack(\Slim\App $app, array $stack): void
{
    // Slim executes last added first → reverse for registration
    foreach (array_reverse($stack) as $middleware) {
        $app->add($middleware);
    }
}

/** @var CommonService $general */
$general = ContainerRegistry::get(CommonService::class);

// ---------------------------------------------------------------------
// Create ServerRequest from globals
// ---------------------------------------------------------------------

$serverRequestCreator = ServerRequestCreatorFactory::create();
/** @var ServerRequestInterface $request */
$request = $serverRequestCreator->createServerRequestFromGlobals();

// ---------------------------------------------------------------------
// Build CSP header
// ---------------------------------------------------------------------

$uriPath = $request->getUri()->getPath();

$allowedDomains = [];
if (!isset($_SESSION['allowedDomains'])) {

    $host = rtrim($request->getUri()->getScheme() . "://" . $request->getUri()->getHost(), '/');
    $allowedDomains = ["$host:*"];

    $remoteURL = $general->getRemoteURL();
    if (!empty($remoteURL)) {
        $allowedDomains[] = "$remoteURL:*";
    }

    // Wildcard to allow all ports on 127.0.0.1 and localhost
    $allowedDomains[] = "http://127.0.0.1:*";
    $allowedDomains[] = "http://localhost:*";
    $allowedDomains[] = "https://127.0.0.1:*";
    $allowedDomains[] = "https://localhost:*";

    $_SESSION['allowedDomains'] = $allowedDomains;
} else {
    $allowedDomains = $_SESSION['allowedDomains'];
}

$allowedDomainsString = implode(" ", $allowedDomains);

// Raster map-tile servers for the Sample Referral Network map. These serve only
// tile images, so they are whitelisted in img-src only. Swap/extend this list if
// you point the map at a self-hosted or offline tile server.
$mapTileSources = "https://*.tile.openstreetmap.org https://tile.openstreetmap.org";

$csp = "default-src 'self'; "
    . "script-src 'self' 'unsafe-inline'; "
    . "style-src 'self' 'unsafe-inline'; "
    . "connect-src 'self' $allowedDomainsString $mapTileSources; "
    . "img-src 'self' data: blob: $allowedDomainsString $mapTileSources; "
    . "font-src 'self'; "
    . "object-src 'none'; "
    . "frame-src 'self'; "
    . "base-uri 'self'; "
    . "form-action 'self'; "
    . "frame-ancestors 'self';";

// ---------------------------------------------------------------------
// Create Slim App
// ---------------------------------------------------------------------

AppFactory::setContainer(ContainerRegistry::getContainer());
$app = AppFactory::create();

// ---------------------------------------------------------------------
// Routes: /internal, the endpoints this application's own pages call.
// Before the catch-all, so a path under /internal never reaches a file.
// ---------------------------------------------------------------------

InternalRoutes::register($app);

// ---------------------------------------------------------------------
// Routes: catch-all that delegates to LegacyRequestHandler
// ---------------------------------------------------------------------

$legacyHandler = ContainerRegistry::get(LegacyRequestHandler::class);

$app->any('/{path:.*}', function (ServerRequestInterface $request, ResponseInterface $response, array $args) use ($legacyHandler): ResponseInterface {
    // Let the handler decide based on URI
    return $legacyHandler->handle($request);
});

// ---------------------------------------------------------------------
// Middleware stack in FIFO (conceptual) order
// ---------------------------------------------------------------------

$systemAdminAuth = ContainerRegistry::get(SystemAdminAuthMiddleware::class);
$appAuth = ContainerRegistry::get(AppAuthMiddleware::class);

$middlewareStack = [

    // 0) Error Handler Middleware (should wrap everything)
    ContainerRegistry::get(ErrorHandlerMiddleware::class),

    // 1) CSP + security headers
    function (ServerRequestInterface $request, RequestHandlerInterface $handler) use ($csp): ResponseInterface {
        $response = $handler->handle($request);
        $response = $response->withAddedHeader('Content-Security-Policy', $csp);
        $response = $response->withAddedHeader('X-Frame-Options', 'SAMEORIGIN');
        return $response->withAddedHeader('X-Content-Type-Options', 'nosniff');
    },

    // 2) CORS Middleware
    new CorsMiddleware([
        "origin" => ["*"],
        "methods" => ["GET", "POST", "PUT", "PATCH", "DELETE", "OPTIONS"],
        "headers.allow" => ["Content-Type", "Authorization", "Accept"],
        "headers.expose" => ["*"],
        "credentials" => false,
        "cache" => 86400,
    ]),

    // 2b) A renamed page: send the request to its new path, before sign-in
    // and access checks, so a bookmark to the old path still works.
    new RenamedPageMiddleware(),

    // 3) Custom middleware to set current request in AppRegistry
    function (ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface {
        $uri = $request->getUri();
        $path = $uri->getPath();
        $queryString = $uri->getQuery();

        // Clean up the URI Path for double slashes or dots
        $path = preg_replace('/([\\/\\.])\\1+/', '$1', (string) $path);
        $currentURI = $path . ($queryString ? "?$queryString" : '');

        AppRegistry::set('currentRequestBaseName', basename($path));
        AppRegistry::set('currentRequestURI', $currentURI);
        AppRegistry::set('request', $request);

        return $handler->handle($request);
    },

    // 4) Auth Middleware (System Admin vs App)
    function (ServerRequestInterface $request, RequestHandlerInterface $handler) use ($systemAdminAuth, $appAuth): ResponseInterface {
        $uri = $request->getUri()->getPath();

        if (fnmatch('/system-admin*', $uri)) {
            return $systemAdminAuth->process($request, $handler);
        }

        return $appAuth->process($request, $handler);
    },

    // 5) CSRF Middleware
    ContainerRegistry::get(CSRFMiddleware::class),

    // 6) ACL Middleware
    ContainerRegistry::get(AclMiddleware::class),
];

// Register with Slim in reverse so execution matches FIFO above
addMiddlewareStack($app, $middlewareStack);

// ---------------------------------------------------------------------
// Handle the request and emit the response
// ---------------------------------------------------------------------

$response = $app->handle($request);

$emitter = new ResponseEmitter();
$emitter->emit($response);
