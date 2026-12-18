<?php

declare(strict_types=1);

namespace App\Utilities;

use RuntimeException;

/**
 * Starts the PHP session of a web request, unless the request has no use for one.
 *
 * The API and the /remote endpoints authenticate every call with a token and never
 * read the session. Their clients send no cookie, so each call used to start a new
 * session and leave a session file behind. Those requests get an empty session in
 * memory instead: code that reads or writes $_SESSION during the request still works,
 * and nothing is stored.
 */
final class WebSession
{
    /** Paths whose requests use no session. Not /tasks/remote/: those are signed-in pages. */
    private const array SESSIONLESS_PREFIXES = ['/api/', '/remote/'];

    public static function needsSession(string $requestUri): bool
    {
        $path = (string) (parse_url('http://host' . $requestUri, PHP_URL_PATH) ?: '/');
        // As AppAuthMiddleware reads a path: "//api" and "/./api" are /api.
        $path = (string) preg_replace('~/(?:\./)+~', '/', $path);
        $path = (string) preg_replace('~/{2,}~', '/', $path);

        foreach (self::SESSIONLESS_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix) || $path === rtrim($prefix, '/')) {
                return false;
            }
        }
        return true;
    }

    /**
     * Starts the session for this request, or gives it an empty one in memory.
     *
     * @param array<string, mixed> $server $_SERVER
     * @param ?bool $cli whether this is a command-line run; tests pass false
     */
    public static function start(array $server, ?bool $cli = null): void
    {
        if (($cli ?? PHP_SAPI === 'cli') || session_status() !== PHP_SESSION_NONE) {
            return;
        }
        if (!self::needsSession((string) ($server['REQUEST_URI'] ?? '/'))) {
            $_SESSION = [];
            return;
        }

        session_name(INTELIS_SESSION_NAME);

        // Also works behind proxies
        $isSecure = (!empty($server['HTTPS']) && $server['HTTPS'] !== 'off' && $server['HTTPS'] !== '0')
            || strtolower((string) ($server['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';

        // Secure whenever the request came over HTTPS. Labs on a plain-HTTP network
        // need the cookie without it, or no one there could sign in.
        session_set_cookie_params([ // NOSONAR php:S2092
            'lifetime' => 0,          // Session cookie, expires on browser close
            'path' => '/',            // Available throughout the domain
            'secure' => $isSecure,    // Only send cookie over HTTPS
            'httponly' => true,       // JS cannot access session cookie
            'samesite' => 'Lax',      // Lax is perfect for login forms and redirects
        ]);

        if (!session_start()) {
            throw new RuntimeException('Failed to start session');
        }
    }
}
