<?php

declare(strict_types=1);

namespace Tests\Unit\Middlewares;

use App\Services\SecurityService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The CSRF check skipped every /system-admin/* page, and those change the system
 * configuration and the administrator's password. They are checked as the app's are.
 *
 * A refused token ends the request with exit, so each request runs in a child PHP.
 */
final class CsrfMiddlewareSystemAdminTest extends TestCase
{
    private const string CHILD = <<<'PHP'
        <?php
        // CLI PHP keeps no headers: SecurityService's header() calls come here instead.
        namespace App\Services {
            function header(string $header): void
            {
                $GLOBALS['sentHeaders'][] = $header;
            }
        }

        namespace {
        // A log of its own, so what one request logs is not read by another.
        define('LOG_PATH', $argv[5]);
        // Read after the bootstrap, whose own variables would overwrite these.
        require $argv[1] . '/tests/bootstrap.php';
        [, , $postPath, $postToken, $enforce, , $session] = $argv;
        $GLOBALS['postPath'] = $postPath;
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['security' => ['csrf_enforce' => $enforce === 'on']]);
        }
        $_SESSION = $session === 'fresh' ? [] : ['csrf_token' => 'the-token'];
        register_shutdown_function(static function (): void {
            echo match (true) {
                isset($_SESSION['_systemAdmin']['alertMsg']) => 'refused, told on the system-admin login',
                isset($_SESSION['alertMsg']) => 'refused, told on the app login',
                default => '',
            };
            echo implode('', array_map(static fn(string $h): string => " | $h", $GLOBALS['sentHeaders'] ?? []));
            // Whether the csrf log has this request.
            $logs = glob(LOG_PATH . '/*csrf*') ?: [];
            foreach ($logs as $log) {
                $line = 'CSRF token missing on state-changing request';
                $text = (string) file_get_contents($log);
                if (str_contains($text, $line) && str_contains($text, $GLOBALS['postPath'])) {
                    echo ' | logged';
                }
            }
        });
        $request = (new \Slim\Psr7\Factory\ServerRequestFactory())->createServerRequest('POST', $postPath)
            ->withParsedBody($postToken === '' ? [] : ['csrf_token' => $postToken]);
        (new \App\Middlewares\App\CSRFMiddleware(false))->process(
            $request,
            new class implements \Psr\Http\Server\RequestHandlerInterface {
                public function handle(
                    \Psr\Http\Message\ServerRequestInterface $request
                ): \Psr\Http\Message\ResponseInterface {
                    echo 'handled';
                    return new \Slim\Psr7\Response();
                }
            }
        );
        }
        PHP;

    /**
     * @param string $token '' sends none
     * @param bool $freshSession a session with no token yet, as a forged post's first request has
     */
    private static function post(string $path, string $token, bool $enforce = false, bool $freshSession = false): string
    {
        $script = VAR_PATH . '/csrf-child-' . bin2hex(random_bytes(6));
        file_put_contents("$script.php", self::CHILD);
        try {
            $command = [
                PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0',
                "$script.php", ROOT_PATH, $path, $token, $enforce ? 'on' : 'off', "$script-logs",
                $freshSession ? 'fresh' : 'signed-in',
            ];
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $output = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            proc_close($process);
            self::assertSame('', $errors);
            return $output;
        } finally {
            unlink("$script.php");
            array_map(unlink(...), glob("$script-logs/*") ?: []);
            if (is_dir("$script-logs")) {
                rmdir("$script-logs");
            }
        }
    }

    /** @return array<string, array{string}> */
    public static function systemAdminPages(): array
    {
        return [
            'configuration' => ['/system-admin/edit-config/system-config-helper.php'],
            'password' => ['/system-admin/reset-password/reset-password-process.php'],
            'sign-in' => ['/system-admin/login/admin-login-process.php'],
        ];
    }

    #[DataProvider('systemAdminPages')]
    public function testASystemAdminPostWithAWrongTokenIsRefused(string $path): void
    {
        self::assertSame(
            'refused, told on the system-admin login | Location: /system-admin/login/login.php',
            self::post($path, 'not-the-token')
        );
    }

    #[DataProvider('systemAdminPages')]
    public function testASystemAdminPostWithoutATokenIsRefusedWhenEnforced(string $path): void
    {
        self::assertSame(
            'refused, told on the system-admin login | Location: /system-admin/login/login.php | logged',
            self::post($path, '', enforce: true)
        );
    }

    /** A session with no token yet gets one first: a post without one is still refused. */
    public function testASystemAdminPostInASessionWithNoTokenYetIsRefusedWhenEnforced(): void
    {
        self::assertSame(
            'refused, told on the system-admin login | Location: /system-admin/login/login.php | logged',
            self::post('/system-admin/edit-config/system-config-helper.php', '', enforce: true, freshSession: true)
        );
    }

    /** Until enforcement is on, a missing token is only logged, as for every page. */
    public function testASystemAdminPostWithoutATokenGoesThroughWhileOnlyLogged(): void
    {
        self::assertSame('handled | logged', self::post('/system-admin/edit-config/system-config-helper.php', ''));
    }

    #[DataProvider('systemAdminPages')]
    public function testASystemAdminPostWithTheTokenGoesThrough(string $path): void
    {
        self::assertSame('handled', self::post($path, 'the-token', enforce: true));
    }

    /** An app page refused tells the app's login, as before. */
    public function testAnAppPostWithAWrongTokenIsToldOnTheAppLogin(): void
    {
        self::assertSame(
            'refused, told on the app login | Location: /login/login.php',
            self::post('/vl/requests/add-request.php', 'wrong')
        );
    }

    public function testARefusedSystemAdminPageGoesBackToTheSystemAdminLogin(): void
    {
        self::assertSame(
            '/system-admin/login/login.php',
            SecurityService::csrfRejectedLocation('/system-admin/edit-config/system-config-helper.php')
        );
        self::assertSame('/system-admin/login/login.php', SecurityService::csrfRejectedLocation('/system-admin'));
        self::assertSame('/login/login.php', SecurityService::csrfRejectedLocation('/vl/requests/add-request.php'));
        self::assertSame('/login/login.php', SecurityService::csrfRejectedLocation('/system-administrator'));
    }
}
