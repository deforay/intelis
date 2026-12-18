<?php

namespace App\Services;

use App\Utilities\MiscUtility;
use App\Utilities\LoggerUtility;
use App\Exceptions\SystemException;
use Psr\Http\Message\ServerRequestInterface;

final class SecurityService
{
    //public static $expiryTime = 3600; // 60 minutes
    public function __construct()
    {
    }

    public static function resetSession(): void
    {
        // Clear all session variables
        $_SESSION = [];

        // Remove session cookie if present
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                ['expires' => time() - 42000, 'path' => $params["path"], 'domain' => $params["domain"], 'secure' => $params["secure"], 'httponly' => $params["httponly"]]
            );
        }

        // Destroy session
        session_destroy();
    }

    public static function restartSession(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {

            session_name(INTELIS_SESSION_NAME);

            $isSecure = (
                (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' && $_SERVER['HTTPS'] !== '0')
                || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string) $_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
            );

            session_set_cookie_params([
                'lifetime' => 0,
                'path' => '/',
                'secure' => $isSecure,
                'httponly' => true,
                'samesite' => 'Lax'
            ]);

            session_start();
        }
    }

    public static function checkContentLength(ServerRequestInterface $request): void
    {
        // Only check Content-Length for POST, PUT, and PATCH requests
        $method = strtoupper($request->getMethod());
        if (!in_array($method, ['POST', 'PUT', 'PATCH'])) {
            return;
        }

        $contentLength = $request->getHeaderLine('Content-Length');

        // Check for multipart/form-data specifically
        $contentType = strtolower($request->getHeaderLine('Content-Type'));
        // For non-multipart forms, compare the length of the body
        $body = $request->getBody();
        $bodyContents = $body->getContents();
        $body->rewind(); // Rewind after reading

        if (
            !str_contains($contentType, 'multipart/form-data') &&
            $contentLength &&
            strlen($bodyContents) !== (int) $contentLength
        ) {
            throw new SystemException(_translate('Invalid Request. Please try again.'));
        }
    }

    public static function checkCSRF(ServerRequestInterface $request): void
    {
        // Retrieve CSRF token from header or body
        $csrfToken = $request->getHeaderLine('X-CSRF-Token')
            ?: ($request->getParsedBody()['csrf_token'] ?? null);

        // Enforcement is gated by a config flag so it can be toggled without a
        // code change. When enforcement is OFF, behaviour matches the legacy
        // fail-open mode: a present-but-wrong token is still rejected, but a
        // missing token is allowed through (kill switch / safe rollback).
        $securityConfig = (defined('SYSTEM_CONFIG') && isset(SYSTEM_CONFIG['security']))
            ? SYSTEM_CONFIG['security']
            : [];
        $enforce = (bool) ($securityConfig['csrf_enforce'] ?? false);

        $hasToken = !empty($csrfToken);
        $tokenMatches = $hasToken
            && isset($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], (string) $csrfToken);

        // Monitor mode: log every state-changing request that arrives without a
        // token so token-less forms/endpoints can be found (via the Referer)
        // and fixed before enforcement is switched on.
        if (!$hasToken) {
            LoggerUtility::logToChannel('csrf', 'warning', 'CSRF token missing on state-changing request', [
                'enforced' => $enforce,
                'method'   => $request->getMethod(),
                'path'     => $request->getUri()->getPath(),
                'referer'  => $request->getHeaderLine('Referer'),
                'ajax'     => CommonService::isAjaxRequest($request),
            ]);
        }

        // Reject a present-but-invalid token always; reject a missing token
        // only when enforcement is enabled.
        $reject = ($hasToken && !$tokenMatches) || (!$hasToken && $enforce);

        if ($reject) {
            if (CommonService::isAjaxRequest($request) === false) {
                $path = $request->getUri()->getPath();
                $message = _translate('Your session has expired or is invalid. Please try again.');
                // Each side's login shows the message it keeps: system-admin keeps its own.
                if (self::csrfRejectedLocation($path) === '/system-admin/login/login.php') {
                    $_SESSION['_systemAdmin']['alertMsg'] = $message;
                } else {
                    $_SESSION['alertMsg'] = $message;
                }
                header('Location: ' . self::csrfRejectedLocation($path));
            } else {
                http_response_code(403);
            }
            exit;
        }
    }

    /** Where a page whose token was refused sends the browser: the login of its own side. */
    public static function csrfRejectedLocation(string $path): string
    {
        return $path === '/system-admin' || str_starts_with($path, '/system-admin/')
            ? '/system-admin/login/login.php'
            : '/login/login.php';
    }

    public static function generateCSRF(): void
    {
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = MiscUtility::generateRandomString();
            $_SESSION['csrf_token_time'] = time();
        }
    }

    public static function redirect(string $url): void
    {
        if (str_contains(strtolower($url), 'location:')) {
            header($url);
        } else {
            header("Location: $url");
        }
        exit;
    }

    public static function checkLoginAttempts($ipAddress): void
    {
        // No request has no address: '' is the key PHP used for null.
        $ipAddress = (string) $ipAddress;
        $lockoutPeriod = 15 * 60; // Lockout period in seconds (15 minutes)

        if (session_status() !== PHP_SESSION_NONE) {
            $_SESSION[$ipAddress] ??= [
                'failedAttempts' => 0,
                'lastFailedLogin' => null
            ];
            // Check if the user is locked out
            if ($_SESSION[$ipAddress]['failedAttempts'] >= 10) {
                $lastFailedLoginTimestamp = strtotime((string) $_SESSION[$ipAddress]['lastFailedLogin']);
                $timeSinceLastFail = time() - $lastFailedLoginTimestamp;

                if ($timeSinceLastFail < $lockoutPeriod) {
                    // User is still within the lockout period
                    throw new SystemException(
                        "Too many failed login attempts. Please try again after " .
                        ceil(($lockoutPeriod - $timeSinceLastFail) / 60) . " minutes.",
                        403
                    );
                } else {
                    // Lockout period has expired; reset failed attempts
                    $_SESSION[$ipAddress] = [
                        'failedAttempts' => 0,
                        'lastFailedLogin' => null
                    ];
                }
            }
        }
    }
}
