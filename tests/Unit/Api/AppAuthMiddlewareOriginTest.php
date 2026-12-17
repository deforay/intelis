<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Http\WebApp;
use App\Middlewares\App\AppAuthMiddleware;
use App\Registries\ContainerRegistry;
use DI\Container;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * A signed-in page's answer echoed back any Origin, with credentials allowed, so
 * a page on another site could read what a signed-in user sees. The app's own
 * pages are same-origin and need no credentialed CORS at all.
 */
final class AppAuthMiddlewareOriginTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        $this->savedSession = $_SESSION ?? [];
        $_SESSION = [
            'userId' => 'u-1',
            'last_activity' => time(),
            '_session_regenerated' => time(),
        ];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->savedSession;
    }

    private static function page(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
    }

    private static function fromAnotherSite(string $path): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('GET', "https://lab.test$path")
            ->withHeader('Origin', 'https://evil.example')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');
    }

    public function testTheSignInCheckAddsNoCorsHeaders(): void
    {
        $middleware = new AppAuthMiddleware(cli: false, setupOpen: static fn(): bool => false);
        $response = $middleware->process(self::fromAnotherSite('/vl/requests/vl-requests.php'), self::page());

        $this->assertSame(200, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
        $this->assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
    }

    /** The CORS rule public/index.php uses, with the sign-in check, as the app runs them. */
    #[RunInSeparateProcess]
    public function testAnotherSiteCannotReadASignedInPageThroughTheWebApp(): void
    {
        ContainerRegistry::setContainer(new Container());
        $app = WebApp::create(self::page());
        WebApp::addMiddlewareStack($app, [
            WebApp::corsMiddleware(),
            new AppAuthMiddleware(cli: false, setupOpen: static fn(): bool => false),
        ]);

        $response = $app->handle(self::fromAnotherSite('/vl/requests/vl-requests.php'));

        $this->assertSame(200, $response->getStatusCode());
        // Without "true" here, a browser never hands a credentialed answer to the other site.
        $this->assertNotSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
    }

    public function testTheWebEntryPointUsesThatCorsRule(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');

        $this->assertStringContainsString('WebApp::corsMiddleware(),', $source);
        $this->assertStringNotContainsString('new CorsMiddleware(', $source);
    }
}
