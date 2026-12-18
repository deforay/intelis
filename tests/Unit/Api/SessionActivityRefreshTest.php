<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Middlewares\App\AppAuthMiddleware;
use App\Middlewares\SystemAdminAuthMiddleware;
use App\Registries\AppRegistry;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * last_activity was set to the second on every signed-in request, so PHP wrote the
 * whole session file every time, where unchanged it writes nothing. It moves on at
 * most once a minute.
 */
final class SessionActivityRefreshTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? [];
        AppRegistry::set('currentRequestURI', '/vl/requests/vl-requests.php');
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
    }

    private static function through(MiddlewareInterface $middleware, string $path): void
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        $middleware->process((new ServerRequestFactory())->createServerRequest('GET', $path), $handler);
    }

    private static function appRequestAfter(int $lastActivity): int
    {
        $_SESSION = [
            'userId' => 'u-1',
            'last_activity' => $lastActivity,
            '_session_regenerated' => time(),
        ];
        self::through(new AppAuthMiddleware(cli: false), '/vl/requests/vl-requests.php');
        return (int) $_SESSION['last_activity'];
    }

    private static function adminRequestAfter(int $lastActivity): int
    {
        $_SESSION = ['_systemAdmin' => ['userId' => 1], 'last_activity' => $lastActivity];
        self::through(new SystemAdminAuthMiddleware(cli: false), '/system-admin/edit-config/index.php');
        return (int) $_SESSION['last_activity'];
    }

    public function testARequestWithinTheMinuteLeavesTheSessionAsItIs(): void
    {
        $before = time() - 10;
        self::assertSame($before, self::appRequestAfter($before));
        self::assertSame($before, self::adminRequestAfter($before));
    }

    public function testARequestAMinuteLaterMovesItOn(): void
    {
        $before = time() - 61;
        self::assertGreaterThan($before + 60, self::appRequestAfter($before));
        self::assertGreaterThan($before + 60, self::adminRequestAfter($before));
    }

    public function testTheFirstSignedInRequestSetsIt(): void
    {
        $_SESSION = ['userId' => 'u-1', '_session_regenerated' => time()];

        self::through(new AppAuthMiddleware(cli: false), '/vl/requests/vl-requests.php');

        self::assertGreaterThanOrEqual(time() - 1, $_SESSION['last_activity']);
    }

    public function testAStoredTimeThatIsNotASecondCountOrIsAheadIsReplaced(): void
    {
        $now = 1_000_000;
        self::assertSame($now, AppAuthMiddleware::activityToStore(null, $now));
        self::assertSame($now, AppAuthMiddleware::activityToStore('999990', $now));
        self::assertSame($now, AppAuthMiddleware::activityToStore($now + 30, $now));
        self::assertSame($now - 59, AppAuthMiddleware::activityToStore($now - 59, $now));
        self::assertSame($now, AppAuthMiddleware::activityToStore($now - 60, $now));
    }

    /** @return array{reached: bool, status: int} */
    private static function signedInRequest(int $idleFor): array
    {
        $_SESSION = ['userId' => 'u-1', 'last_activity' => time() - $idleFor, '_session_regenerated' => time()];
        $handler = new class implements RequestHandlerInterface {
            public bool $reached = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/vl/requests/vl-requests.php')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');
        $response = (new AppAuthMiddleware(cli: false))->process($request, $handler);
        return ['reached' => $handler->reached, 'status' => $response->getStatusCode()];
    }

    /**
     * The stored time may be up to a minute before the last request, so the idle
     * timeout (4 hours by default) is counted with that minute added: late by a
     * minute at most, never early.
     */
    public function testTheIdleTimeoutIsNeverEarly(): void
    {
        // The timeout is never longer than PHP keeps session files: 1440 s by default.
        $savedLifetime = ini_set('session.gc_maxlifetime', '604800');
        $idle = 4 * 3600;

        try {
            self::assertTrue(self::signedInRequest($idle + 59)['reached'], 'within the minute it may lag');
            self::assertSame(401, self::signedInRequest($idle + 62)['status'], 'past the timeout and that minute');
        } finally {
            ini_set('session.gc_maxlifetime', (string) $savedLifetime);
        }
    }

    /** Never longer than PHP keeps the session file either, with the same minute added. */
    public function testTheIdleTimeoutIsNoLongerThanPhpKeepsTheSession(): void
    {
        $savedLifetime = ini_set('session.gc_maxlifetime', '1440');
        try {
            self::assertTrue(self::signedInRequest(1440 + 59)['reached'], 'within the minute it may lag');
            self::assertSame(401, self::signedInRequest(1440 + 62)['status'], 'past the file lifetime');
        } finally {
            ini_set('session.gc_maxlifetime', (string) $savedLifetime);
        }
    }
}
