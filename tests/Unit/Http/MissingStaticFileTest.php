<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A missing stylesheet, script, image or font gets a plain 404 from
 * public/index.php before the app starts. Served by PHP's built-in server with
 * the smoke-check router, which follows public/.htaccess.
 */
final class MissingStaticFileTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;

    public static function setUpBeforeClass(): void
    {
        $root = dirname(__DIR__, 3);
        for ($try = 0; $try < 5 && self::$server === null; $try++) {
            $port = random_int(20000, 60000);
            $process = proc_open(
                [PHP_BINARY, '-S', "127.0.0.1:$port", '-t', "$root/public", "$root/tests/Smoke/router.php"],
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes
            );
            for ($wait = 0; $wait < 50; $wait++) {
                $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
                if ($socket !== false) {
                    fclose($socket);
                    self::$server = $process;
                    self::$port = $port;
                    break;
                }
                if (!(proc_get_status($process)['running'] ?? false)) {
                    break;
                }
                usleep(100_000);
            }
            if (self::$server === null) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        if (self::$server === null) {
            self::fail('PHP\'s built-in server did not start');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    /** @return array{int, array<string, string>, string} status, headers (lower-case names), body */
    private static function get(string $path): array
    {
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
        $body = (string) @file_get_contents('http://127.0.0.1:' . self::$port . $path, false, $context);
        $lines = function_exists('http_get_last_response_headers') ? (http_get_last_response_headers() ?? []) : [];
        $status = preg_match('/^HTTP\/\S+ (\d{3})/', $lines[0] ?? '', $m) === 1 ? (int) $m[1] : 0;
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $headers[strtolower(trim($name))] = trim($value);
        }
        return [$status, $headers, $body];
    }

    /** @return array<string, array{string}> */
    public static function missingStaticFiles(): array
    {
        return [
            'a stylesheet' => ['/assets/css/no-such-file.css'],
            'a script with a version' => ['/assets/js/no-such-file.js?v=5.9.23'],
            'an image in capitals' => ['/assets/img/NO-SUCH-FILE.PNG'],
            'a font' => ['/assets/fonts/no-such-font.woff2'],
            'an icon manifest' => ['/assets/vlsm-icons/no-such.webmanifest'],
            'a barcode script not uploaded' => ['/uploads/barcode-formats/no-such-format.js'],
        ];
    }

    #[DataProvider('missingStaticFiles')]
    public function testAMissingStaticFileIsAPlain404(string $path): void
    {
        [$status, $headers, $body] = self::get($path);

        self::assertSame(404, $status);
        self::assertSame('', $body);
        self::assertStringStartsWith('text/plain', $headers['content-type'] ?? '');
        self::assertSame('nosniff', $headers['x-content-type-options'] ?? '');
        self::assertArrayNotHasKey('set-cookie', $headers, 'the app, and its session, never started');
    }

    /** @return array<string, array{string, string}> */
    public static function existingStaticFiles(): array
    {
        return [
            'a stylesheet' => ['/assets/css/bootstrap.css', 'text/css'],
            'an icon' => ['/favicon.ico', 'image/'],
        ];
    }

    #[DataProvider('existingStaticFiles')]
    public function testAStaticFileThatExistsIsServed(string $path, string $type): void
    {
        [$status, $headers, $body] = self::get($path);

        self::assertSame(200, $status);
        self::assertStringStartsWith($type, $headers['content-type'] ?? '');
        self::assertSame(file_get_contents(dirname(__DIR__, 3) . "/public$path"), $body);
    }

    /** @return array<string, array{string}> */
    public static function pages(): array
    {
        return [
            'a page' => ['/no-such-folder/no-such-page.php'],
            'a page named like a file type' => ['/no-such-folder/css'],
            'a page with a file type inside its name' => ['/no-such-folder/print.css.php'],
            'a page asked for with a file name' => ['/no-such-folder/no-such-page.php?file=logo.png'],
        ];
    }

    #[DataProvider('pages')]
    public function testAPageStillGoesToTheApp(string $path): void
    {
        [$status, $headers, $body] = self::get($path);

        // The app answers: a sign-in redirect here, an error page on a machine
        // with no config. Either way it has started its session, and the early
        // 404 never does.
        self::assertGreaterThanOrEqual(200, $status, 'the server answered');
        self::assertStringStartsWith('appSessionv2=', $headers['set-cookie'] ?? '', 'the app started');
        self::assertTrue(
            isset($headers['location']) || trim($body) !== '',
            "the app answered $status with neither a redirect nor a page"
        );
    }
}
