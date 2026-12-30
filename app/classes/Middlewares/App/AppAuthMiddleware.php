<?php

namespace App\Middlewares\App;

use Closure;
use Throwable;
use Override;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;
use App\Services\ResultQrCodeService;
use App\Utilities\LoggerUtility;

class AppAuthMiddleware implements MiddlewareInterface
{
    /**
     * URIs that are always public (no auth, no token)
     * We need to keep this list tight.
     */
    private array $publicUris = [
        '/includes/captcha.php',
        '/login/*',
    ];

    /**
     * The setup pages are open without a session while setup is: until the first
     * administrator exists. After that only these stay, and each sends the visitor
     * to the login page. The rest would let anyone make the server fetch a URL
     * (check-sts-url.php) or list the labs (get-testing-lab-options.php).
     */
    private const array SETUP_PAGES_AFTER_SETUP = ['/setup', '/setup/index.php', '/setup/register-process.php'];

    /**
     * URIs intended for machine-to-machine (m2m) access.
     * Treat as public for now; when token support is ready this branch can enforce it.
     *
     * /tasks/remote/* is not here: those are the lab's own sync jobs, which cron
     * and bin run from the command line. Over the web they need a signed-in user,
     * as the Force Sync button on the request lists has.
     */
    private array $m2mUris = [
        '/remote/*',
    ];

    /**
     * Never served over the web, signed in or not: pending-commands.php includes
     * these with the STS's command parameters, from the command line.
     */
    private array $cliOnlyUris = [
        '/tasks/remote/command-handlers/*',
    ];

    /**
     * The setup page downloads the STS metadata through this before anyone can
     * sign in, so it is open without a session until the first administrator exists.
     */
    private const string SETUP_METADATA_URI = '/tasks/remote/sts-metadata-receiver.php';

    // Inactivity window (seconds). Sliding: every authenticated request extends
    // it. Overridable per instance via $systemConfig['security']['session_idle_timeout']
    // and capped at session.gc_maxlifetime, since PHP's session GC deletes the
    // session file at that age no matter what this timer says.
    private const DEFAULT_MAX_IDLE = 14400; // 4 hours
    private const MIN_MAX_IDLE = 300;       // 5 minutes

    /** How stale last_activity may get before a request moves it on; well below MIN_MAX_IDLE. */
    public const int ACTIVITY_REFRESH_SECONDS = 60;

    /** The last_activity to keep: the stored one, unless it is a minute old or more. */
    public static function activityToStore(mixed $stored, int $now): int
    {
        return is_int($stored) && $now - $stored < self::ACTIVITY_REFRESH_SECONDS && $stored <= $now
            ? $stored
            : $now;
    }

    // Session ID regeneration interval (seconds) - prevents session fixation.
    private int $regenInterval = 1800; // 30 minutes

    /** A command-line run has no browser session, so nothing is checked. */
    private readonly bool $cli;

    /** @var Closure(): bool whether setup is still open: no administrator yet */
    private readonly Closure $setupOpen;

    /** @var Closure(string): bool whether the user with this ID is active */
    private readonly Closure $userActive;

    /**
     * @param ?bool $cli whether this is a command-line run; tests pass false
     * @param ?callable(): bool $setupOpen tests pass one; by default the database is asked
     * @param ?callable(string): bool $userActive likewise
     */
    public function __construct(?bool $cli = null, ?callable $setupOpen = null, ?callable $userActive = null)
    {
        $this->cli = $cli ?? CommonService::isCliRequest();
        $this->setupOpen = $setupOpen !== null
            ? Closure::fromCallable($setupOpen)
            : static function (): bool {
                // As app/setup/index.php decides it: setup closes once an administrator exists.
                // If the database cannot say, setup is treated as closed.
                try {
                    $db = ContainerRegistry::get(DatabaseService::class);
                    return $db->rawQueryValue('SELECT 1 FROM user_details WHERE role_id = 1 LIMIT 1') === null;
                } catch (Throwable) {
                    return false;
                }
            };
        $this->userActive = $userActive !== null
            ? Closure::fromCallable($userActive)
            : static function (string $userId): bool {
                // If the database cannot say, nobody is signed out for it: the next check will.
                try {
                    return !empty(ContainerRegistry::get(DatabaseService::class)->rawQueryOne(
                        "SELECT user_id FROM user_details WHERE user_id = ? AND status = 'active'",
                        [$userId]
                    ));
                } catch (Throwable $e) {
                    LoggerUtility::logError('Could not check that a signed-in user is active', ['error' => $e->getMessage()]);
                    return true;
                }
            };
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        $path = $this->normalizePath($request->getUri()->getPath());
        $isAjax = $this->isAjax($request);

        if ($path === '/__forbidden__') {
            return $this->forbiddenJsonOrRedirect($isAjax);
        }

        if ($this->cli) {
            return $handler->handle($request);
        }

        if (CommonService::isExcludedUri($path, $this->cliOnlyUris)) {
            return $this->notFound();
        }

        if ($this->isPublic($path)) {
            return $handler->handle($request);
        }

        if ($path === '/setup' || str_starts_with($path, '/setup/')) {
            if (in_array($path, self::SETUP_PAGES_AFTER_SETUP, true) || ($this->setupOpen)()) {
                return $handler->handle($request);
            }
            return $this->notFound();
        }

        if (
            $path === self::SETUP_METADATA_URI
            && empty($_SESSION['userId'])
            && ($this->setupOpen)()
        ) {
            return $handler->handle($request);
        }

        if ($this->isM2M($path)) {
            // TODO: enforce token validation once the endpoints switch to auth tokens.
            return $handler->handle($request);
        }

        // The report that a printed QR code opens. The code itself is the key to it.
        if (ResultQrCodeService::opens($request)) {
            return $handler->handle($request);
        }

        if (empty($_SESSION['userId']) && empty($_SESSION['_systemAdmin']['userId'])) {
            if ($method === 'GET' && !$isAjax) {
                $_SESSION['requestedURI'] ??= $this->safeRequestedUri($request, $path);
                return $this->redirect('/login/login.php');
            }
            return $this->jsonExpired();
        }

        // A user made inactive, or deleted, is signed out here: sign-in is the only
        // other place that reads the status. Not timed by last_activity, which the
        // system-admin pages move on in the same session.
        if (!empty($_SESSION['userId'])) {
            $checked = self::activityToStore($_SESSION['user_checked_at'] ?? null, time());
            if ($checked !== ($_SESSION['user_checked_at'] ?? null)) {
                if (!($this->userActive)((string) $_SESSION['userId'])) {
                    $this->expireSession();
                    return $isAjax ? $this->jsonExpired() : $this->redirect('/login/login.php');
                }
                $_SESSION['user_checked_at'] = $checked;
            }
        }

        // The page notices tell the user why: no alert() on every page load.
        if (!empty($_SESSION['forcePasswordReset']) && (int) $_SESSION['forcePasswordReset'] === 1) {
            if (!self::allowedDuringPasswordReset($path)) {
                return $this->redirect('/users/edit-profile.php');
            }
        }

        $now = time();
        $last = $_SESSION['last_activity'] ?? $now;
        // last_activity moves on once a minute, so the last request may have come up
        // to a minute after it: timed out a minute late at most, never early.
        if (($now - $last) > $this->maxIdle() + self::ACTIVITY_REFRESH_SECONDS) {
            $this->expireSession();
            return $isAjax
                ? $this->jsonExpired()
                : $this->redirect('/login/login.php?e=timeout');
        }

        // Sliding session: any authenticated request extends the session. Moved on
        // at most once a minute: a new second on every request would make PHP write
        // the whole session every time, where unchanged it writes nothing.
        $_SESSION['last_activity'] = self::activityToStore($_SESSION['last_activity'] ?? null, $now);

        // Periodic session ID regeneration to prevent session fixation
        // Using false to keep old session briefly (avoids race condition with multiple tabs)
        $lastRegen = $_SESSION['_session_regenerated'] ?? 0;
        if ($now - $lastRegen > $this->regenInterval) {
            session_regenerate_id(false);
            $_SESSION['_session_regenerated'] = $now;
        }

        // No CORS headers: the app's own pages are same-origin and need none. It used
        // to echo back any Origin with credentials allowed, which let another site
        // read a signed-in user's pages. Integrations use /api with a token.
        return $handler->handle($request);
    }

    /**
     * Idle window in seconds. Config wins, but never below MIN_MAX_IDLE and never
     * above session.gc_maxlifetime - past that point PHP (or Debian's
     * phpsessionclean timer) removes the session file anyway, so a larger number
     * here would only promise a timeout the storage layer will not honour.
     */
    private function maxIdle(): int
    {
        $configured = (defined('SYSTEM_CONFIG') && isset(SYSTEM_CONFIG['security']['session_idle_timeout']))
            ? (int) SYSTEM_CONFIG['security']['session_idle_timeout']
            : self::DEFAULT_MAX_IDLE;

        $maxIdle = max(self::MIN_MAX_IDLE, $configured);

        $gcMaxLifetime = (int) ini_get('session.gc_maxlifetime');
        if ($gcMaxLifetime > 0) {
            $maxIdle = min($maxIdle, $gcMaxLifetime);
        }

        return $maxIdle;
    }

    private function safeRequestedUri(ServerRequestInterface $req, string $path): string
    {
        $host = strtolower($req->getHeaderLine('Host'));
        $ref = $req->getHeaderLine('Referer') ?: $req->getHeaderLine('Origin');

        if ($ref !== '' && $ref !== '0') {
            $parts = parse_url($ref);
            if (isset($parts['host']) && ($parts['host'] !== '' && $parts['host'] !== '0') && strtolower($parts['host']) !== $host) {
                return $path;
            }
        }

        if (!str_starts_with($path, '/')) {
            return '/';
        }

        foreach (['/remote/', '/tasks/'] as $deny) {
            if (str_starts_with($path, $deny)) {
                return '/';
            }
        }

        return $path;
    }

    private function normalizePath(string $p): string
    {
        $p = urldecode($p);
        if (str_contains($p, '..')) {
            return '/__forbidden__';
        }
        $p = preg_replace('#/{2,}#', '/', $p);
        // The file lookup resolves /./ with realpath(), so the checks must too.
        $p = preg_replace('#/\.(?=/|$)#', '', (string) $p);
        return rtrim((string) $p, '/') ?: '/';
    }

    /**
     * What a user who has to change their password may still open. Everything else
     * goes back to edit-profile, AJAX or not; these are what that page itself needs:
     * its save, the password generator and the value-in-use check. Without them the new
     * password cannot be saved and those buttons silently fail.
     */
    public static function allowedDuringPasswordReset(string $path): bool
    {
        return $path === '/internal/value-in-use' || in_array(
            basename($path),
            ['edit-profile.php', 'edit-profile-helper.php', 'generate-password.php'],
            true
        );
    }

    private function isPublic(string $path): bool
    {
        return CommonService::isExcludedUri($path, $this->publicUris);
    }

    private function isM2M(string $path): bool
    {
        return CommonService::isExcludedUri($path, $this->m2mUris);
    }

    private function isAjax(ServerRequestInterface $request): bool
    {
        $xrq = strtolower($request->getHeaderLine('X-Requested-With'));
        if ($xrq === 'xmlhttprequest') {
            return true;
        }

        $accept = strtolower($request->getHeaderLine('Accept'));
        if ($accept !== '') {
            $hasJson = str_contains($accept, 'application/json') || str_contains($accept, 'text/json');
            $hasHtml = str_contains($accept, 'text/html');
            if ($hasJson && !$hasHtml) {
                return true;
            }
        }

        return (bool) CommonService::isAjaxRequest($request);
    }

    private function jsonExpired(): ResponseInterface
    {
        $response = new Response(401);
        $payload = [
            'error' => 'session_expired',
            'redirect' => '/login/login.php',
        ];

        $response->getBody()->write(json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store, no-cache, must-revalidate');
    }

    private function notFound(): ResponseInterface
    {
        return new Response(404);
    }

    private function forbiddenJsonOrRedirect(bool $ajax): ResponseInterface
    {
        if ($ajax) {
            $response = new Response(403);
            $response->getBody()->write(json_encode(['error' => 'forbidden'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
            return $response->withHeader('Content-Type', 'application/json');
        }
        return $this->redirect('/login/login.php?e=forbidden');
    }

    private function redirect(string $location, int $status = 302): ResponseInterface
    {
        $response = new Response($status);
        return $response->withHeader('Location', $location);
    }

    private function expireSession(): void
    {
        if (CommonService::isSessionActive()) {
            // The main app and system-admin share one PHP session; an idle app
            // session must not evict a live system-admin login.
            $systemAdmin = $_SESSION['_systemAdmin'] ?? null;
            if (!empty($systemAdmin['userId'])) {
                $_SESSION = ['_systemAdmin' => $systemAdmin];
                session_regenerate_id(true);
                $_SESSION['_session_regenerated'] = time();
                return;
            }
            $_SESSION = [];
            if (ini_get('session.use_cookies')) {
                $params = session_get_cookie_params();
                setcookie(
                    session_name(),
                    '',
                    ['expires' => time() - 42000, 'path' => $params['path'], 'domain' => $params['domain'], 'secure' => (bool) $params['secure'], 'httponly' => (bool) $params['httponly']]
                );
            }
            @session_unset();
            @session_destroy();
        }
    }
}
