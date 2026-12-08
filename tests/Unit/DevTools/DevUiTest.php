<?php

declare(strict_types=1);

namespace Tests\Unit\DevTools;

use DevUiGuard;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * composer dev-ui: who gets in, and when it refuses to start.
 *
 * The server tests run the real router under PHP's built-in server. Every
 * request they make is turned away before the app loads, so they need no
 * database.
 */
final class DevUiTest extends TestCase
{
    private const TOKEN = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const PORT = 8765;

    /** @var resource|null */
    private static $server = null;
    private static int $serverPort = 0;

    public static function setUpBeforeClass(): void
    {
        require_once dirname(__DIR__, 3) . '/bin/dev/dev-ui/DevUiGuard.php';
    }

    private static function request(array $server = [], array $query = [], array $cookies = []): array
    {
        $guard = new DevUiGuard(self::TOKEN, self::PORT);
        return $guard->decide($server + [
            'REMOTE_ADDR' => '127.0.0.1',
            'HTTP_HOST' => '127.0.0.1:' . self::PORT,
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
        ], $query, $cookies);
    }

    private static function signedIn(array $server = []): array
    {
        return self::request($server, [], ['devui_' . self::PORT => self::TOKEN]);
    }

    private static function post(array $server = []): array
    {
        $guard = new DevUiGuard(self::TOKEN, self::PORT);
        return self::signedIn($server + [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => '/api/parents',
            'HTTP_ORIGIN' => 'http://127.0.0.1:' . self::PORT,
            'CONTENT_TYPE' => 'application/json',
            DevUiGuard::CSRF_HEADER => $guard->csrfToken(),
        ]);
    }

    public function testTheLinkSignsInAndTheCookieKeepsYouIn(): void
    {
        self::assertSame('login', self::request([], ['token' => self::TOKEN])['action']);
        self::assertSame('allow', self::signedIn()['action']);
        self::assertSame('allow', self::post()['action']);
    }

    public function testWithoutTheLinkOrCookieNothingIsServed(): void
    {
        self::assertSame(403, self::request()['status']);
        self::assertSame(403, self::request([], ['token' => 'wrong'])['status']);
        self::assertSame(403, self::request([], [], ['devui_' . self::PORT => 'wrong'])['status']);
        // The token signs in on the first page only, never on the API.
        self::assertSame(403, self::request(['REQUEST_URI' => '/api/privileges'], ['token' => self::TOKEN])['status']);
    }

    public function testOtherComputersAndOtherHostNamesAreTurnedAway(): void
    {
        self::assertSame(403, self::signedIn(['REMOTE_ADDR' => '192.168.1.20'])['status']);
        // A page on another domain that points its name at 127.0.0.1.
        self::assertSame(403, self::signedIn(['HTTP_HOST' => 'evil.example:' . self::PORT])['status']);
        self::assertSame(403, self::signedIn(['HTTP_HOST' => '127.0.0.1:9999'])['status']);
        $local = self::signedIn(['REMOTE_ADDR' => '::1', 'HTTP_HOST' => 'localhost:' . self::PORT]);
        self::assertSame('allow', $local['action']);
    }

    public function testChangesComeFromTheDevUiPageOnly(): void
    {
        self::assertSame(403, self::post(['HTTP_ORIGIN' => 'http://evil.example'])['status']);
        self::assertSame(403, self::post(['HTTP_ORIGIN' => ''])['status']);
        self::assertSame(403, self::post(['CONTENT_TYPE' => 'application/x-www-form-urlencoded'])['status']);
        self::assertSame(403, self::post([DevUiGuard::CSRF_HEADER => 'wrong'])['status']);
        self::assertSame(405, self::post(['REQUEST_METHOD' => 'DELETE'])['status']);
    }

    public function testWithoutAProperTokenEverythingIsRefused(): void
    {
        $guard = new DevUiGuard('', self::PORT);
        $server = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_HOST' => '127.0.0.1:8765'];
        $verdict = $guard->decide($server, [], ['devui_8765' => '']);
        self::assertSame('deny', $verdict['action']);
    }

    #[Group('slow')]
    public function testTheRealServerTurnsAwayEveryoneWithoutTheLink(): void
    {
        $base = $this->startServer();

        self::assertSame(403, $this->fetch("$base/")['status']);
        self::assertSame(403, $this->fetch("$base/", ['Host: evil.example:' . self::$serverPort])['status']);
        // The router never serves its own files as static files.
        self::assertSame(403, $this->fetch("$base/router.php")['status']);

        $login = $this->fetch("$base/?token=" . self::TOKEN);
        self::assertSame(303, $login['status']);
        $cookieLine = '/^set-cookie: devui_\d+=' . self::TOKEN . '; path=\/; HttpOnly; SameSite=Strict$/mi';
        self::assertMatchesRegularExpression($cookieLine, $login['headers']);

        $cookie = 'Cookie: devui_' . self::$serverPort . '=' . self::TOKEN;
        $page = $this->fetch("$base/", [$cookie]);
        self::assertSame(200, $page['status']);
        self::assertStringContainsString("script-src 'self'", $page['headers']);
        self::assertStringContainsString('Referrer-Policy: no-referrer', $page['headers']);
        self::assertSame(404, $this->fetch("$base/DevUiGuard.php", [$cookie])['status']);
        $foreign = [$cookie, 'Content-Type: application/json', 'Origin: http://evil.example'];
        self::assertSame(403, $this->fetch("$base/api/parents", $foreign, '{}')['status']);
    }

    public function testTheLauncherRefusesWhenTheEnvironmentIsProduction(): void
    {
        $out = $this->launch(['--port=8790'], ['APPLICATION_ENV' => 'production']);
        self::assertSame(1, $out['code']);
        self::assertStringContainsString('APPLICATION_ENV is production', $out['stderr']);
        $out = $this->launch(['--port=80']);
        self::assertSame(1, $out['code']);
        self::assertStringContainsString('Unknown option', $out['stderr']);
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
    }

    private function startServer(): string
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($probe, false);
        self::$serverPort = (int) substr($name, strrpos($name, ':') + 1);
        fclose($probe);
        $dir = dirname(__DIR__, 3) . '/bin/dev/dev-ui';
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$serverPort, '-t', $dir, "$dir/router.php"],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            [
                'DEVUI_TOKEN' => self::TOKEN,
                'DEVUI_PORT' => (string) self::$serverPort,
                'PATH' => (string) getenv('PATH'),
            ]
        );
        $base = 'http://127.0.0.1:' . self::$serverPort;
        for ($i = 0; $i < 50; $i++) {
            if (@fsockopen('127.0.0.1', self::$serverPort)) {
                return $base;
            }
            usleep(100000);
        }
        self::fail('The dev UI server did not start.');
    }

    /** @return array{status: int, headers: string} */
    private function fetch(string $url, array $headers = [], ?string $body = null): array
    {
        $context = stream_context_create(['http' => [
            'method' => $body === null ? 'GET' : 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body ?? '',
            'ignore_errors' => true,
            'follow_location' => 0,
            'timeout' => 5,
        ]]);
        @file_get_contents($url, false, $context);
        $lines = $http_response_header ?? [];
        preg_match('/\s(\d{3})\s/', $lines[0] ?? '', $m);
        return ['status' => (int) ($m[1] ?? 0), 'headers' => implode("\n", $lines)];
    }

    /** @return array{code: int, stderr: string} */
    private function launch(array $args, array $env = []): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 3) . '/bin/dev/dev-ui/serve.php', ...$args],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env + ['PATH' => (string) getenv('PATH')]
        );
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        return ['code' => proc_close($process), 'stderr' => $stderr];
    }
}
