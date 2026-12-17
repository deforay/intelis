<?php

declare(strict_types=1);

namespace Tests\Unit\Middlewares;

use App\Http\WebApp;
use App\Middlewares\SecurityHeadersMiddleware;
use App\Registries\ContainerRegistry;
use DI\Container;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Throwable;

/**
 * The security headers were added inside ErrorHandlerMiddleware, so a page that
 * threw got an error page without them. They are now added outside it.
 */
final class SecurityHeadersMiddlewareTest extends TestCase
{
    private const string CSP = "default-src 'self'";

    /**
     * Through WebApp, as public/index.php builds it: the headers first, then the
     * error handler, added by WebApp::addMiddlewareStack().
     */
    #[RunInSeparateProcess]
    public function testAnErrorPageCarriesTheSecurityHeaders(): void
    {
        $throwingPage = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('The page failed');
            }
        };
        // As ErrorHandlerMiddleware does: a throw becomes an error response.
        $errors = new class implements MiddlewareInterface {
            public function process(
                ServerRequestInterface $request,
                RequestHandlerInterface $handler
            ): ResponseInterface {
                try {
                    return $handler->handle($request);
                } catch (Throwable) {
                    return new Response(500);
                }
            }
        };
        // No route reached here builds a service, so an empty container does.
        ContainerRegistry::setContainer(new Container());
        $app = WebApp::create($throwingPage);
        WebApp::addMiddlewareStack($app, [new SecurityHeadersMiddleware(self::CSP), $errors]);

        $response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', 'https://lab.test/vl/requests/vl-requests.php')
        );

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame(self::CSP, $response->getHeaderLine('Content-Security-Policy'));
        $this->assertSame('SAMEORIGIN', $response->getHeaderLine('X-Frame-Options'));
        $this->assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
    }

    public function testAPageThatWorksCarriesThemToo(): void
    {
        $page = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/dashboard/index.php');

        $response = (new SecurityHeadersMiddleware(self::CSP))->process($request, $page);

        $this->assertSame(self::CSP, $response->getHeaderLine('Content-Security-Policy'));
    }

    /** The order is what puts them on error pages: headers first, error handler second. */
    public function testTheWebEntryPointAddsTheHeadersOutsideTheErrorHandler(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php');
        $this->assertStringContainsString('WebApp::addMiddlewareStack($app, $middlewareStack);', $source);
        $stack = substr($source, (int) strpos($source, '$middlewareStack = ['));

        $headers = strpos($stack, 'new SecurityHeadersMiddleware($csp)');
        $errors = strpos($stack, 'ContainerRegistry::get(ErrorHandlerMiddleware::class)');
        $this->assertNotFalse($headers);
        $this->assertNotFalse($errors);
        $this->assertLessThan($errors, $headers);
    }
}
