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
 * /tasks/remote/* are the lab's sync jobs. Cron and bin run them from the command
 * line. They were public over the web, so anyone who could reach the lab could
 * send its results, or run a remote command handler such as rotate-token.
 */
final class AppAuthMiddlewareRemoteTasksTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
    }

    /** @return array{reached: bool, status: int} */
    private static function get(string $path, bool $cli = false, bool $setupOpen = false, string $method = 'GET'): array
    {
        $handler = new class implements RequestHandlerInterface {
            public bool $reached = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest($method, $path)
            ->withHeader('X-Requested-With', 'XMLHttpRequest');

        $middleware = new AppAuthMiddleware(cli: $cli, setupOpen: static fn(): bool => $setupOpen);
        $response = $middleware->process($request, $handler);

        return ['reached' => $handler->reached, 'status' => $response->getStatusCode()];
    }

    private static function signIn(): void
    {
        $_SESSION = [
            'userId' => 'u-1',
            'last_activity' => time(),
            '_session_regenerated' => time(),
        ];
    }

    public function testASyncJobNeedsASignedInUserOverTheWeb(): void
    {
        $_SESSION = [];

        foreach (['/tasks/remote/results-sender.php', '/tasks/remote/pending-commands.php'] as $path) {
            $result = self::get($path);
            $this->assertFalse($result['reached'], $path);
            $this->assertSame(401, $result['status'], $path);
        }
    }

    /** The Force Sync button on the VL and CD4 request lists. */
    public function testASignedInUserCanForceAResultSync(): void
    {
        self::signIn();

        $this->assertTrue(self::get('/tasks/remote/results-sender.php?sampleCode=X&forceSyncModule=vl')['reached']);
    }

    public function testACommandHandlerIsNeverServedOverTheWeb(): void
    {
        self::signIn();

        foreach (
            [
                '/tasks/remote/command-handlers/rotate-token.php',
                '/tasks/remote//command-handlers/refresh-cache.php',
                '/tasks/remote/./command-handlers/ping.php',
                '/tasks/remote/command-handlers/./resend-results.php',
            ] as $path
        ) {
            $result = self::get($path);
            $this->assertFalse($result['reached'], $path);
            $this->assertSame(404, $result['status'], $path);
        }
    }

    public function testTheCommandLineStillRunsThem(): void
    {
        $_SESSION = [];

        $this->assertTrue(self::get('/tasks/remote/results-sender.php', cli: true)['reached']);
        $this->assertTrue(self::get('/tasks/remote/command-handlers/ping.php', cli: true)['reached']);
    }

    /** A new lab's setup page downloads the STS metadata before anyone can sign in. */
    public function testSetupCanDownloadTheMetadataUntilAnAdministratorExists(): void
    {
        $_SESSION = [];
        $path = '/tasks/remote/sts-metadata-receiver.php';

        $this->assertTrue(self::get($path, setupOpen: true, method: 'POST')['reached']);
        $this->assertFalse(self::get($path, setupOpen: false, method: 'POST')['reached']);
        // Only that download: setup does not open the other jobs.
        $this->assertFalse(self::get('/tasks/remote/results-sender.php', setupOpen: true)['reached']);
        $this->assertFalse(self::get('/tasks/remote/command-handlers/ping.php', setupOpen: true)['reached']);
    }

    /** The STS and the labs talk through /remote/*, which checks its own tokens. */
    public function testTheStsEndpointsStayOpen(): void
    {
        $_SESSION = [];

        $this->assertTrue(self::get('/remote/v2/results.php')['reached']);
    }
}
