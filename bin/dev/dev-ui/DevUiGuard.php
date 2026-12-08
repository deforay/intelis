<?php

declare(strict_types=1);

/**
 * Decides whether one request to the dev UI may go through.
 *
 * The dev UI listens on 127.0.0.1 only. On top of that, every request must:
 * - come from this machine (REMOTE_ADDR);
 * - name this server in its Host header, so a web page on another domain
 *   cannot reach it by pointing its own name at 127.0.0.1;
 * - carry the session cookie, which only the link composer dev-ui printed
 *   can set. The link's token works on the first page only, and the page then
 *   drops it from the address bar.
 * A request that changes something must also be a JSON POST from this
 * server's own page: its Origin is this server and it sends the CSRF token.
 */
final class DevUiGuard
{
    public const CSRF_HEADER = 'HTTP_X_DEVUI_CSRF';

    public function __construct(private string $token, private int $port)
    {
    }

    public function cookieName(): string
    {
        return 'devui_' . $this->port;
    }

    public function csrfToken(): string
    {
        return hash_hmac('sha256', 'csrf', $this->token);
    }

    /**
     * @param array<string, mixed> $server $_SERVER
     * @param array<string, mixed> $query $_GET
     * @param array<string, mixed> $cookies $_COOKIE
     * @return array{action: 'allow'|'login'|'deny', status: int, message: string}
     */
    public function decide(array $server, array $query, array $cookies): array
    {
        if (strlen($this->token) < 32 || $this->port < 1024 || $this->port > 65535) {
            return self::deny(500, 'Start the dev UI with: composer dev-ui');
        }
        if (!in_array($server['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)) {
            return self::deny(403, 'The dev UI answers this computer only.');
        }
        $host = (string) ($server['HTTP_HOST'] ?? '');
        if (!in_array($host, ["127.0.0.1:{$this->port}", "localhost:{$this->port}"], true)) {
            return self::deny(403, 'Open the dev UI at the address composer dev-ui printed.');
        }

        $method = (string) ($server['REQUEST_METHOD'] ?? '');
        $path = (string) parse_url((string) ($server['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        if (isset($query['token'])) {
            if ($method === 'GET' && $path === '/' && is_string($query['token']) && hash_equals($this->token, $query['token'])) {
                return ['action' => 'login', 'status' => 303, 'message' => ''];
            }
            return self::deny(403, 'That link is not for this dev UI. Use the one composer dev-ui printed.');
        }
        $cookie = $cookies[$this->cookieName()] ?? '';
        if (!is_string($cookie) || !hash_equals($this->token, $cookie)) {
            return self::deny(403, 'Open the link composer dev-ui printed.');
        }

        if ($method === 'GET' || $method === 'HEAD') {
            return ['action' => 'allow', 'status' => 200, 'message' => ''];
        }
        if ($method !== 'POST') {
            return self::deny(405, 'Only GET and POST.');
        }
        $origin = (string) ($server['HTTP_ORIGIN'] ?? '');
        $type = strtolower((string) ($server['CONTENT_TYPE'] ?? $server['HTTP_CONTENT_TYPE'] ?? ''));
        $csrf = (string) ($server[self::CSRF_HEADER] ?? '');
        if ($origin !== "http://$host" || !str_starts_with($type, 'application/json') || !hash_equals($this->csrfToken(), $csrf)) {
            return self::deny(403, 'Changes come from the dev UI page only.');
        }
        return ['action' => 'allow', 'status' => 200, 'message' => ''];
    }

    /** Headers for every answer: nothing from elsewhere runs on these pages, and nothing is cached. */
    public static function headers(): array
    {
        return [
            "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; "
                . "img-src 'self' data:; base-uri 'none'; form-action 'none'; frame-ancestors 'none'",
            'X-Content-Type-Options: nosniff',
            'X-Frame-Options: DENY',
            'Referrer-Policy: no-referrer',
            'Cache-Control: no-store',
            'Cross-Origin-Opener-Policy: same-origin',
            'Cross-Origin-Resource-Policy: same-origin',
        ];
    }

    /** @return array{action: 'deny', status: int, message: string} */
    private static function deny(int $status, string $message): array
    {
        return ['action' => 'deny', 'status' => $status, 'message' => $message];
    }
}
