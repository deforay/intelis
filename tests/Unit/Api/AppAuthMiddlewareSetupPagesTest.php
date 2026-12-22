<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Middlewares\App\AppAuthMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * The setup pages were public for good. check-sts-url.php made the server fetch
 * any URL it was given, and get-testing-lab-options.php listed the labs, to anyone
 * who could reach the instance. They are now open only until the first
 * administrator exists.
 */
final class AppAuthMiddlewareSetupPagesTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
    }

    /** @return array{reached: bool, status: int} */
    private static function post(string $path, bool $setupOpen): array
    {
        $handler = new class implements RequestHandlerInterface {
            public bool $reached = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('POST', $path)
            ->withHeader('X-Requested-With', 'XMLHttpRequest');

        $middleware = new AppAuthMiddleware(cli: false, setupOpen: static fn(): bool => $setupOpen);
        $response = $middleware->process($request, $handler);

        return ['reached' => $handler->reached, 'status' => $response->getStatusCode()];
    }

    /** @return list<string> */
    private static function setupCalls(): array
    {
        return [
            '/setup/check-sts-url.php',
            '/setup/get-testing-lab-options.php',
            '/setup/check-database.php',
            '/setup/connect-sts.php',
            '/setup/index.php',
            '/setup/register-process.php',
        ];
    }

    public function testEverySetupPageIsOpenWhileSetupIs(): void
    {
        foreach (self::setupCalls() as $path) {
            $this->assertTrue(self::post($path, setupOpen: true)['reached'], $path);
        }
    }

    public function testTheSetupCallsCloseOnceAnAdministratorExists(): void
    {
        foreach (
            [
                '/setup/check-sts-url.php',
                '/setup/get-testing-lab-options.php',
                '/setup/check-database.php',
                '/setup/connect-sts.php',
                '/setup//check-sts-url.php',
                '/setup/./get-testing-lab-options.php',
            ] as $path
        ) {
            $result = self::post($path, setupOpen: false);
            $this->assertFalse($result['reached'], $path);
            $this->assertSame(404, $result['status'], $path);
        }
    }

    /** Each of these sends the visitor to the login page itself. */
    public function testTheSetupPageAndItsFormStillAnswerAfterSetup(): void
    {
        foreach (['/setup', '/setup/', '/setup/index.php', '/setup/register-process.php'] as $path) {
            $this->assertTrue(self::post($path, setupOpen: false)['reached'], $path);
        }
    }

    /** The login pages never depended on setup. */
    public function testTheLoginPagesStayOpen(): void
    {
        $this->assertTrue(self::post('/login/login-process.php', setupOpen: false)['reached']);
    }
}
