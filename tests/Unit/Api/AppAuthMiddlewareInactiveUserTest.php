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
 * A user made inactive kept the session they had open, for as long as they used it.
 * The session now ends within a minute.
 */
final class AppAuthMiddlewareInactiveUserTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedSession = [];

    private int $checks = 0;

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
    }

    /**
     * @param array<string, mixed> $session
     * @return array{reached: bool, response: ResponseInterface}
     */
    private function request(array $session, bool $active, bool $ajax = false): array
    {
        $_SESSION = $session + ['last_activity' => time(), '_session_regenerated' => time()];
        $handler = new class implements RequestHandlerInterface {
            public bool $reached = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/vl/requests/vl-requests.php')
            ->withHeader('Accept', 'text/html');
        if ($ajax) {
            $request = $request->withHeader('X-Requested-With', 'XMLHttpRequest');
        }
        $middleware = new AppAuthMiddleware(cli: false, userActive: function (string $userId) use ($active): bool {
            self::assertSame('u-1', $userId);
            $this->checks++;
            return $active;
        });
        $response = $middleware->process($request, $handler);

        return ['reached' => $handler->reached, 'response' => $response];
    }

    public function testAnInactiveUserIsSentToSignIn(): void
    {
        $result = $this->request(['userId' => 'u-1'], active: false);

        self::assertFalse($result['reached']);
        self::assertStringStartsWith('/login/login.php', $result['response']->getHeaderLine('Location'));
    }

    public function testAnInactiveUsersAjaxCallIsRefused(): void
    {
        $result = $this->request(['userId' => 'u-1'], active: false, ajax: true);

        self::assertFalse($result['reached']);
        self::assertSame(401, $result['response']->getStatusCode());
    }

    public function testAnActiveUserIsCheckedOnceAMinute(): void
    {
        self::assertTrue($this->request(['userId' => 'u-1'], active: true)['reached']);
        self::assertSame(1, $this->checks);

        self::assertTrue($this->request($_SESSION, active: false)['reached'], 'Checked less than a minute ago');
        self::assertSame(1, $this->checks);

        $session = ['user_checked_at' => time() - 61] + $_SESSION;
        self::assertFalse($this->request($session, active: false)['reached']);
        self::assertSame(2, $this->checks);
    }

    public function testASystemAdminWithNoAppUserIsNotChecked(): void
    {
        self::assertTrue($this->request(['_systemAdmin' => ['userId' => 1]], active: false)['reached']);
        self::assertSame(0, $this->checks);
    }
}
