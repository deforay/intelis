<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\WebSession;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Every web request started a session, the API's and /remote's too, whose clients
 * send no cookie: each call left a new session file. Those get one in memory only.
 */
final class WebSessionTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function sessionlessRequests(): array
    {
        return [
            'an API call' => ['/api/v1.1/vl/save-request.php'],
            'an API call with a query' => ['/api/v1.1/health?x=1'],
            'the API root' => ['/api'],
            'an STS call from a lab' => ['/remote/v2/requests.php'],
            'a doubled slash' => ['//api/v1.1/vl/save-request.php'],
            'a dot segment' => ['/./remote/v2/requests.php'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function signedInRequests(): array
    {
        return [
            'a page' => ['/vl/requests/vl-requests.php'],
            'a lab sync job run from the browser' => ['/tasks/remote/results-sender.php?sampleCode=1'],
            'the login' => ['/login/login.php'],
            'the root' => ['/'],
            'a page named like the API' => ['/apidocs.php'],
            'a folder named like remote' => ['/remote-tools/x.php'],
            'system admin' => ['/system-admin/edit-config/index.php'],
        ];
    }

    #[DataProvider('sessionlessRequests')]
    public function testTokenCallsNeedNoSession(string $uri): void
    {
        self::assertFalse(WebSession::needsSession($uri));
    }

    #[DataProvider('signedInRequests')]
    public function testOtherRequestsNeedTheSession(string $uri): void
    {
        self::assertTrue(WebSession::needsSession($uri));
    }

    /** A token call gets an empty session in memory: nothing is started or stored. */
    #[RunInSeparateProcess]
    public function testATokenCallGetsAnEmptySessionInMemory(): void
    {
        $_SESSION = ['left' => 'over'];

        WebSession::start(['REQUEST_URI' => '/api/v1.1/vl/save-request.php'], cli: false);

        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], $_SESSION);
    }

    /** @return array<string, array{array<string, string>, bool}> */
    public static function connections(): array
    {
        return [
            'HTTPS' => [['HTTPS' => 'on'], true],
            'HTTPS behind a proxy' => [['HTTP_X_FORWARDED_PROTO' => 'https'], true],
            'plain HTTP' => [[], false],
            'HTTPS off' => [['HTTPS' => 'off'], false],
        ];
    }

    /**
     * A page's request starts the session, with the app's cookie name, a cookie
     * scripts cannot read, not sent by other sites' forms, and secure over HTTPS.
     *
     * @param array<string, string> $server
     */
    #[RunInSeparateProcess]
    #[DataProvider('connections')]
    public function testAPageStartsTheSession(array $server, bool $secure): void
    {
        defined('INTELIS_SESSION_NAME') || define('INTELIS_SESSION_NAME', 'appSessionv2');
        ini_set('session.save_path', sys_get_temp_dir());

        WebSession::start(['REQUEST_URI' => '/vl/requests/vl-requests.php'] + $server, cli: false);

        self::assertSame(PHP_SESSION_ACTIVE, session_status());
        self::assertSame('appSessionv2', session_name());
        $cookie = session_get_cookie_params();
        self::assertSame(
            ['lifetime' => 0, 'path' => '/', 'secure' => $secure, 'httponly' => true, 'samesite' => 'Lax'],
            array_intersect_key($cookie, array_flip(['lifetime', 'path', 'secure', 'httponly', 'samesite']))
        );
        session_destroy();
    }
}
