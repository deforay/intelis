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

    /** @var array<string, mixed> */
    private static array $searches = [];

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

    /**
     * Runs slow work without holding the session, then opens the session again.
     *
     * PHP gives a session to one request at a time. A list that kept it during a slow
     * query made every other request of that user wait, a finished PDF too.
     *
     * @template T
     * @param callable(): T $work must not use $_SESSION for writing
     * @return T
     */
    public static function released(callable $work): mixed
    {
        // Once output has started, PHP cannot open the session again.
        if (session_status() !== PHP_SESSION_ACTIVE || headers_sent()) {
            return $work();
        }
        $id = session_id();
        $before = $_SESSION;
        session_write_close();
        try {
            return $work();
        } finally {
            self::reopen((string) $id, $before);
        }
    }

    /**
     * Keeps a list's row count for its export, under the name of its saved query plus "Count".
     *
     * The session is free while the rows are counted, so a newer search may have saved its
     * own query by now. That one keeps its own count. A total that comes later is kept by the
     * request that counts it.
     */
    public static function keepCount(string $queryKey, string $query, int $count): void
    {
        $saved = (string) ($_SESSION[$queryKey] ?? '');
        // The list runs the saved query with the page's LIMIT added, or its sort too.
        $added = str_starts_with($query, $saved) ? substr($query, strlen($saved)) : null;
        if ($added !== null && preg_match('/\A\s*(\z|ORDER\s+BY\s|LIMIT\s)/i', $added) === 1) {
            if (ListTotal::pending()) {
                // Not the total from before either: the list may have grown since.
                unset($_SESSION[$queryKey . 'Count'], $_SESSION[$queryKey . 'Counted']);
                return;
            }
            $_SESSION[$queryKey . 'Count'] = $count;
            $_SESSION[$queryKey . 'Counted'] = hash('sha256', $saved);
        }
    }

    /** Remembers the searches saved in the session, before the page saves its own. */
    public static function rememberSearches(): void
    {
        // A list saves its whole query, or its filters and order as "eidTatData" does.
        self::$searches = array_filter(
            $_SESSION ?? [],
            static fn(mixed $saved, int|string $key): bool => is_string($saved)
                ? preg_match('/\A\s*(SELECT|WITH)\s/i', $saved) === 1
                : preg_match('/(Tat|Request)Data\z/', (string) $key) === 1,
            ARRAY_FILTER_USE_BOTH
        );
    }

    /**
     * Puts back the searches the page has just replaced. A request that only counts repeats
     * an earlier search, and another tab may have saved a newer one for its export since.
     */
    public static function restoreSearches(): void
    {
        foreach (self::$searches as $key => $search) {
            $_SESSION[$key] = $search;
        }
    }

    /** Drops a row count that belongs to an earlier query: the newer list is still being counted. */
    public static function dropOldCount(string $queryKey): void
    {
        $counted = $_SESSION[$queryKey . 'Counted'] ?? null;
        if ($counted !== null && $counted !== hash('sha256', (string) ($_SESSION[$queryKey] ?? ''))) {
            unset($_SESSION[$queryKey . 'Count'], $_SESSION[$queryKey . 'Counted']);
        }
    }

    /** @param array<string, mixed> $before the session when it was released */
    private static function reopen(string $id, array $before): void
    {
        // No cookie: the browser may hold a newer one by now.
        $opened = session_start(['use_cookies' => 0, 'cache_limiter' => '']);
        if ($opened && session_id() === $id) {
            return;
        }
        // The user signed out meanwhile. Finish this request with what it had, and
        // store nothing.
        if ($opened) {
            session_destroy();
        }
        $_SESSION = $before;
    }
}
