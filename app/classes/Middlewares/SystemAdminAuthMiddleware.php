<?php

namespace App\Middlewares;

use Override;
use Slim\Psr7\Response;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Middlewares\App\AppAuthMiddleware;
use App\Exceptions\SystemException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class SystemAdminAuthMiddleware implements MiddlewareInterface
{
    protected array $excludedUris = [
        '/system-admin/login/login.php',
        '/system-admin/login/admin-login-process.php',
        '/system-admin/setup/index.php',
        '/system-admin/setup/register-process.php',
        // Add other routes to exclude from the authentication check here
    ];
    private readonly bool $cli;

    /** @param ?bool $cli whether this is a command-line run; tests pass false */
    public function __construct(?bool $cli = null)
    {
        $this->cli = $cli ?? CommonService::isCliRequest();
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        // Get the requested URI
        $uri = $request->getUri()->getPath();

        // Clean up the URI
        $uri = preg_replace('/([\/.])\1+/', '$1', $uri);

        if (
            !isset($_SESSION['userId']) && !isset($_SESSION['requestedURI']) &&
            strtolower($request->getHeaderLine('X-Requested-With')) !== 'xmlhttprequest'
        ) {
            $_SESSION['_systemAdmin']['requestedURI'] = AppRegistry::get('currentRequestURI');
        }

        $redirect = null;
        if ($this->shouldExcludeFromAuthCheck($request)) {

            // Skip the authentication check if the request is an AJAX request,
            // a CLI request, or if the requested URI is excluded from the
            // authentication check
            return $handler->handle($request);
        } elseif (empty($_SESSION['_systemAdmin']['userId'])) {
            if (CommonService::isAjaxRequest($request)) {
                $response = new Response(401);
                $response->getBody()->write(json_encode(['error' => 'session_expired'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
                return $response->withHeader('Content-Type', 'application/json');
            }
            // Redirect to the login page if the system user is not logged in
            $redirect = $this->redirect('/system-admin/login/login.php');
        } else {
            // The main app and system-admin share one PHP session; refresh the
            // app-side idle timer so cross-app calls made from system-admin pages
            // (e.g. /includes/generate-password.php) do not hit a stale
            // last_activity in AppAuthMiddleware and expire the shared session.
            // At most once a minute, as AppAuthMiddleware does.
            $_SESSION['last_activity'] = AppAuthMiddleware::activityToStore($_SESSION['last_activity'] ?? null, time());
        }

        if ($redirect instanceof ResponseInterface) {
            return $redirect;
        } else {
            return $handler->handle($request);
        }
    }

    private function shouldExcludeFromAuthCheck(ServerRequestInterface $request): bool
    {
        $uri = $request->getUri()->getPath();
        if ($this->cli) {
            return true;
        }

        if (CommonService::isAjaxRequest($request) && CommonService::isSameOriginRequest($request) === false) {
            throw new SystemException(_translate('Invalid request origin.'), 403);
        }
        return CommonService::isExcludedUri($uri, $this->excludedUris ?? []);
    }

    private function redirect(string $location, int $status = 302): ResponseInterface
    {
        $response = new Response($status);
        return $response->withHeader('Location', $location);
    }
}
