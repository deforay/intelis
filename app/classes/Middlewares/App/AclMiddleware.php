<?php

namespace App\Middlewares\App;

use Override;
use Throwable;
use RuntimeException;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\PageAccessRule;
use App\Services\ResultQrCodeService;
use App\Services\UsersService;
use App\Utilities\LoggerUtility;
use App\Utilities\AclObservationLog;
use App\Exceptions\SystemException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

class AclMiddleware implements MiddlewareInterface
{
    private array $excludedUris = [
        '/',
        '/index.php',
        '/api/*',
        '/login/*',
        '/setup/*',
        '/remote/*',
        '/system-admin/*',
        '/includes/captcha.php',
        // The routes this application's own pages call. Each handler checks the
        // privilege it needs, behind InternalRequestGuardMiddleware.
        '/internal/*',
        // download.php authorizes itself: a signed grant from the endpoint that
        // produced the file, or -- for a legacy unsigned request -- the very
        // same Referer check this middleware applies below. Keeping the check
        // inside download.php is what lets a grant stand on its own without the
        // browser having to volunteer a Referer.
        '/download.php',
        '/users/edit-profile-helper.php',
        // Every signed-in user may change their own password, so these have no
        // privilege of their own. The helper authorizes itself: it changes only
        // the session user's password, and only after checking the current one.
        '/users/change-password.php',
        '/users/change-password-helper.php',
        // Every signed-in user may open Recency, also in a session from before this page
        // existed. It names only the session's own user.
        '/users/recency-sign-in.php',
        // A sendBeacon carries no X-Requested-With header, so the AJAX bypass
        // above does not cover the last flush of a page being unloaded. The
        // endpoint authorizes itself: it only updates rows belonging to the
        // calling session's own user.
        '/common/track-page-usage.php',
        // A hub page lists other pages and has no privilege of its own. It
        // authorizes itself: 403 unless the user may open at least one page it
        // lists, and it shows only those (AppMenuService::getHub).
        '/admin/test-settings.php',
        '/health-check',
        '/status'
    ];

    private ?PageAccessRule $accessRule = null;

    public function __construct(private readonly UsersService $usersService)
    {
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        try {
            $currentURI = $this->getCurrentRequestUri();
            $user = $_SESSION['userName'] ?? null;

            // Before the AJAX, excluded-URI and Referer exceptions below: no
            // request reaches the STS manifest pages in Cloud LIS mode.
            if ($this->usersService->isRefusedInCloudLisMode($currentURI)) {
                $this->handleAccessDenied($currentURI, $user, $request);
            }

            if ($this->isAccessAllowed($request, $currentURI, $user)) {
                return $handler->handle($request);
            }

            if (self::refererAccessAllowed($request)) {
                $this->observeBypass($request, $currentURI, 'referer');
                return $handler->handle($request);
            }

            // Access denied - handleAccessDenied always throws, but IDE needs explicit indication
            $this->handleAccessDenied($currentURI, $user, $request);
            throw new RuntimeException('This line is never reached'); // Satisfies static analysis
        } catch (SystemException $e) {
            throw $e;
        } catch (Throwable $e) {
            // Not logged here: the error handler logs it once, with the error ID,
            // unwound to $e and the line it came from.
            throw new SystemException(_translate('Access control error occurred'), 500, $e);
        }
    }

    private function isAccessAllowed(ServerRequestInterface $request, string $currentURI, ?string $user): bool
    {
        // The report that a printed QR code opens needs no sign-in, so no privilege either
        if (ResultQrCodeService::opens($request)) {
            return true;
        }

        if ($this->shouldExcludeFromAclCheck($request)) {
            if (!$this->isCli() && !$this->isExcludedUri($request) && CommonService::isAjaxRequest($request)) {
                $this->observeBypass($request, $currentURI, 'ajax');
            }
            return true;
        }

        // Direct ACL check without caching
        return _isAllowed($currentURI);
    }

    /**
     * Logs a request the AJAX header or the Referer let in when the stricter
     * PageAccessRule would refuse it, or would allow it only by the folder
     * fallback. Changes nothing: the request goes on either way. Its purpose
     * is to show, from real traffic, what enforcing the rule would break.
     */
    private function observeBypass(ServerRequestInterface $request, string $currentURI, string $via): void
    {
        try {
            // The path check alone already allows it: nothing differs
            if (_isAllowed($currentURI)) {
                return;
            }
            $verdict = $this->accessRule()->verdict(
                $currentURI,
                (array) ($_SESSION['privileges'] ?? []),
                (int) ($_SESSION['roleId'] ?? 0)
            );
            if ($verdict === PageAccessRule::DENY || $verdict === PageAccessRule::FOLDER) {
                $referer = (string) parse_url($request->getHeaderLine('Referer'), PHP_URL_PATH);
                AclObservationLog::record(
                    $verdict,
                    (string) strtok($currentURI, '?#'),
                    $referer,
                    (int) ($_SESSION['roleId'] ?? 0),
                    $via
                );
            }
        } catch (Throwable $e) {
            // Once per session, so a broken rule cannot fill the log
            if (empty($_SESSION['aclObservationFailed'])) {
                $_SESSION['aclObservationFailed'] = true;
                LoggerUtility::logWarning('ACL observation skipped: ' . $e->getMessage());
            }
        }
    }

    private function accessRule(): PageAccessRule
    {
        if (!$this->accessRule instanceof PageAccessRule) {
            $callers = require APPLICATION_PATH . '/system/page-callers.php';
            $this->accessRule = new PageAccessRule(
                is_array($callers) ? $callers : [],
                $this->usersService->getPrivilegedPaths()
            );
        }
        return $this->accessRule;
    }

    /** A test replaces this to send a web request from the command line. */
    protected function isCli(): bool
    {
        return CommonService::isCliRequest();
    }

    private function isExcludedUri(ServerRequestInterface $request): bool
    {
        return CommonService::isExcludedUri($request->getUri()->getPath(), $this->excludedUris ?? []);
    }

    /**
     * Legacy fallback: allow a request whose same-origin Referer points at a page
     * the user is allowed to use.
     *
     * Public and static because download.php applies the identical rule to
     * unsigned requests now that it is excluded from the middleware's own check.
     */
    public static function refererAccessAllowed(ServerRequestInterface $request): bool
    {
        $referer = $request->getHeaderLine('Referer');

        if (!self::isValidReferer($referer)) {
            return false;
        }

        $refererPath = self::getRefererPath($referer);

        if (!CommonService::isSameOriginRequest($request) || ($refererPath === '' || $refererPath === '0')) {
            return false;
        }

        // Direct ACL check for referer without caching
        return _isAllowed($refererPath);
    }

    private static function isValidReferer(string $referer): bool
    {
        if ($referer === '' || $referer === '0' || strlen($referer) > 2048) {
            return false;
        }

        if (!filter_var($referer, FILTER_VALIDATE_URL)) {
            return false;
        }

        $suspiciousPatterns = [
            '/javascript:/i',
            '/data:/i',
            '/vbscript:/i',
            '/file:/i'
        ];

        foreach ($suspiciousPatterns as $pattern) {
            if (preg_match($pattern, $referer)) {
                return false;
            }
        }

        return true;
    }

    private static function getRefererPath(string $referer): string
    {
        $parsedUrl = parse_url($referer);

        if ($parsedUrl === false) {
            return '';
        }

        $path = $parsedUrl['path'] ?? '/';
        $query = isset($parsedUrl['query']) ? '?' . $parsedUrl['query'] : '';

        return self::sanitizePath($path) . $query;
    }

    private static function sanitizePath(string $path): string
    {
        $path = preg_replace('/\/+/', '/', $path);
        $path = str_replace(['../', '..\\'], '', $path);

        if (!str_starts_with($path, '/')) {
            $path = "/$path";
        }

        return $path;
    }

    private function shouldExcludeFromAclCheck(ServerRequestInterface $request): bool
    {
        if ($this->isCli()) {
            return true;
        }

        if (CommonService::isAjaxRequest($request)) {
            return true;
        }

        return $this->isExcludedUri($request);
    }

    private function getCurrentRequestUri(): string
    {
        $uri = AppRegistry::get('currentRequestURI');
        if (empty($uri)) {
            throw new RuntimeException('Current request URI not found in AppRegistry');
        }
        return $uri;
    }

    private function handleAccessDenied(string $uri, ?string $user, ServerRequestInterface $request): never
    {
        LoggerUtility::logWarning('Access denied', [
            'code' => 403,
            'user' => $user,
            'uri' => $uri,
            'method' => $request->getMethod(),
            'referer' => $request->getHeaderLine('Referer'),
            'userAgent' => $request->getHeaderLine('User-Agent'),
            'ip' => CommonService::getClientIpAddress($request),
            'timestamp' => date('Y-m-d H:i:s')
        ]);

        $userName = $user ?? _translate('Guest');
        throw new SystemException(
            _translate("Sorry") . " {$userName}. " .
            _translate('You do not have permission to access this page or resource.'),
            403
        );
    }
}
