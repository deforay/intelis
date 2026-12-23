<?php

declare(strict_types=1);

namespace Tests\Unit\Utilities;

use App\Utilities\ListTotal;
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

    /** While slow work runs, another request of the user gets the session, and both keep what they store. */
    #[RunInSeparateProcess]
    public function testReleasedWorkLetsAnotherRequestUseTheSession(): void
    {
        $file = $this->startStoredSession();

        $answer = WebSession::released(static function () use ($file): string {
            self::assertTrue(self::isFree($file), 'the session is free during the work');
            file_put_contents($file, file_get_contents($file) . 'other|s:5:"added";');
            return 'rows';
        });

        self::assertSame('rows', $answer);
        self::assertFalse(self::isFree($file), 'the session is held again after the work');
        self::assertSame(['userId' => 'u1', 'other' => 'added'], $_SESSION);
        $_SESSION['count'] = 5;
        session_write_close();
        self::assertStringContainsString('count|i:5;', (string) file_get_contents($file));
        unlink($file);
    }

    /** Failed work gives the session back too. */
    #[RunInSeparateProcess]
    public function testTheSessionComesBackAfterAFailure(): void
    {
        $file = $this->startStoredSession();
        try {
            WebSession::released(static fn() => throw new \LogicException('slow query failed'));
            self::fail('the failure reaches the caller');
        } catch (\LogicException) {
            self::assertSame(PHP_SESSION_ACTIVE, session_status());
            self::assertSame(['userId' => 'u1'], $_SESSION);
        }
        session_destroy();
        self::assertFileDoesNotExist($file);
    }

    /** A sign-out during the work stands: the request finishes, and stores no session. */
    #[RunInSeparateProcess]
    public function testASignOutDuringTheWorkStands(): void
    {
        $file = $this->startStoredSession();

        WebSession::released(static fn(): bool => unlink($file));

        self::assertSame(['userId' => 'u1'], $_SESSION);
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertSame([], glob(dirname($file) . '/sess_*'));
    }

    #[RunInSeparateProcess]
    public function testATotalThatComesLaterIsNotKeptAsZero(): void
    {
        $_SESSION = ['list' => 'SELECT 1', 'other' => 'SELECT 2'];
        WebSession::keepCount('list', 'SELECT 1 LIMIT 0,10', 0);
        WebSession::keepCount('other', 'SELECT 2 LIMIT 0,10', 7);
        ListTotal::announce();
        WebSession::keepCount('list', 'SELECT 1 LIMIT 0,10', 0);
        WebSession::keepCount('other', 'SELECT 3 LIMIT 0,10', 0);
        self::assertArrayNotHasKey('listCount', $_SESSION, 'nor the total of the same search before');
        self::assertSame(7, $_SESSION['otherCount'], 'a newer search keeps its own');
    }

    /** A list that a newer search overtook leaves the newer search's count alone. */
    public function testACountIsKeptOnlyForTheSavedQuery(): void
    {
        $_SESSION = ['list' => 'SELECT 1 WHERE a = 1'];
        WebSession::keepCount('list', 'SELECT 1 WHERE a = 1 LIMIT 0,10', 5);
        self::assertSame(5, $_SESSION['listCount']);
        WebSession::keepCount('list', 'SELECT 1 WHERE a = 1 ORDER BY b LIMIT 0,10', 6);
        self::assertSame(6, $_SESSION['listCount']);

        WebSession::keepCount('list', 'SELECT 1 WHERE a = 2 LIMIT 0,10', 0);
        WebSession::keepCount('list', 'SELECT 1 WHERE a = 12 LIMIT 0,10', 0);
        WebSession::keepCount('list', 'SELECT 1 WHERE a = 1 AND b = 2 LIMIT 0,10', 0);
        self::assertSame(6, $_SESSION['listCount']);

        WebSession::dropOldCount('list');
        self::assertSame(6, $_SESSION['listCount'], 'the count belongs to the saved query');
        $_SESSION['list'] = 'SELECT 1 WHERE a = 2';
        WebSession::dropOldCount('list');
        self::assertArrayNotHasKey('listCount', $_SESSION, 'the new query is not counted yet');
        $_SESSION = [];
    }

    public function testWorkRunsWithNoSessionOpen(): void
    {
        self::assertSame(7, WebSession::released(static fn(): int => 7));
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    private function startStoredSession(): string
    {
        $dir = sys_get_temp_dir() . '/web-session-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700);
        register_shutdown_function(static function () use ($dir): void {
            array_map(unlink(...), glob("$dir/*") ?: []);
            rmdir($dir);
        });
        ini_set('session.save_path', $dir);
        ini_set('session.use_strict_mode', '1');
        session_start();
        $_SESSION = ['userId' => 'u1'];
        return $dir . '/sess_' . session_id();
    }

    private static function isFree(string $file): bool
    {
        $handle = fopen($file, 'r');
        $free = flock($handle, LOCK_EX | LOCK_NB);
        fclose($handle);
        return $free;
    }
}
