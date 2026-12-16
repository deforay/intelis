<?php

declare(strict_types=1);

namespace Tests\Unit\Http;

use App\Http\InternalRoutes;
use App\Http\WebApp;
use App\Registries\ContainerRegistry;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * The main app sends /internal to its own routes and every other path to the
 * page handler, and public/index.php builds it through WebApp alone.
 *
 * The /internal endpoint tests (ValueInUseEndpointTest and the others) build
 * the app through WebApp too, so they fail if the handlers cannot be made
 * from the container.
 */
final class WebAppTest extends TestCase
{
    /** Every method a browser or a page script can send. */
    private const METHODS = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

    /**
     * @return array{int, string} the status, and the path the page handler saw
     *   ('' when it saw none). It answers in a header: a HEAD answer has no body.
     */
    private static function send(string $method, string $path): array
    {
        $pages = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response())->withHeader('X-Page', $request->getUri()->getPath());
            }
        };
        // No route reached here builds a service, so an empty container does.
        ContainerRegistry::setContainer(new Container());
        $request = (new ServerRequestFactory())->createServerRequest($method, "https://lab.test$path");
        $response = WebApp::create($pages)->handle($request);

        return [$response->getStatusCode(), $response->getHeaderLine('X-Page')];
    }

    /** @return array<string, array{string, string}> */
    public static function pagePaths(): array
    {
        $paths = [
            'the root' => '/',
            'a page' => '/vl/requests/vl-requests.php',
            'a path that starts like /internal' => '/internals/report.php',
        ];
        $cases = [];
        foreach (self::METHODS as $method) {
            foreach ($paths as $name => $path) {
                $cases["$method $name"] = [$method, $path];
            }
        }
        return $cases;
    }

    #[DataProvider('pagePaths')]
    #[RunInSeparateProcess]
    public function testAPathOutsideInternalReachesThePageHandler(string $method, string $path): void
    {
        self::assertSame([200, $path], self::send($method, $path));
    }

    /** @return array<string, array{string, string}> */
    public static function internalPaths(): array
    {
        $paths = [
            'an /internal route' => InternalRoutes::PREFIX . '/value-in-use',
            'an /internal path with no route' => InternalRoutes::PREFIX . '/anything.php',
            '/internal itself' => InternalRoutes::PREFIX,
        ];
        $cases = [];
        foreach (self::METHODS as $method) {
            foreach ($paths as $name => $path) {
                $cases["$method $name"] = [$method, $path];
            }
        }
        return $cases;
    }

    /**
     * Without a session the /internal guard refuses the request. What matters
     * here is that the page handler never sees it.
     */
    #[DataProvider('internalPaths')]
    #[RunInSeparateProcess]
    public function testAnInternalPathNeverReachesThePageHandler(string $method, string $path): void
    {
        [$status, $page] = self::send($method, $path);

        self::assertSame('', $page);
        self::assertGreaterThanOrEqual(400, $status);
    }

    /**
     * The code of public/index.php, without comments or white space, so a line
     * commented out does not count.
     */
    private static function frontControllerCode(): string
    {
        $code = '';
        foreach (token_get_all((string) file_get_contents(dirname(__DIR__, 3) . '/public/index.php')) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_WHITESPACE], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }

    /**
     * public/index.php builds the app through WebApp, and adds no route of its
     * own. A route added there would not be in the app the tests build.
     */
    public function testTheFrontControllerBuildsTheAppThroughWebApp(): void
    {
        $code = self::frontControllerCode();

        self::assertSame(1, substr_count($code, 'useApp\\Http\\WebApp;'), 'imports the WebApp tested here');
        self::assertSame(1, substr_count($code, 'WebApp::create('));
        self::assertSame(
            1,
            substr_count($code, '$app=WebApp::create(ContainerRegistry::get(LegacyRequestHandler::class));')
        );
        self::assertStringNotContainsString('AppFactory::', $code);
        self::assertStringNotContainsString('InternalRoutes::', $code);

        // It ends by sending the request through that app, and nothing else
        // there hands it to the page handler.
        self::assertStringEndsWith(
            '$response=$app->handle($request);$emitter=newResponseEmitter();$emitter->emit($response);',
            $code
        );
        self::assertSame(2, substr_count($code, 'LegacyRequestHandler'), 'its use line and WebApp::create');

        // The app is used there only to add middleware and handle the request.
        // Any other use, such as $app->get(), $app->map() or passing it to a
        // class that adds routes, is left over below and fails the test.
        $allowed = [
            'functionaddMiddlewareStack(\\Slim\\App$app,array$stack):void{',
            '$app->add($middleware);',
            '$app=WebApp::create(ContainerRegistry::get(LegacyRequestHandler::class));',
            'addMiddlewareStack($app,$middlewareStack);',
            '$response=$app->handle($request);',
        ];
        foreach ($allowed as $use) {
            self::assertSame(1, substr_count($code, $use), $use);
            $code = str_replace($use, '', $code);
        }
        self::assertDoesNotMatchRegularExpression('/\$app\b/', $code, 'another use of $app');
    }
}
