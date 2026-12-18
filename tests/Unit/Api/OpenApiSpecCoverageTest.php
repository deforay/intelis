<?php

declare(strict_types=1);

namespace Tests\Unit\Api;

use App\Middlewares\Api\ApiAuthMiddleware;
use App\Services\UsersService;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Symfony\Component\Yaml\Yaml;

/**
 * docs/api/openapi.yaml is the contract outside clients build against. A route
 * added without a spec entry, or a token check the spec does not mention, goes
 * unnoticed until a client trips on it. These checks stop the PR instead.
 */
final class OpenApiSpecCoverageTest extends TestCase
{
    private const string SPEC = __DIR__ . '/../../../docs/api/openapi.yaml';
    private const string ROUTES = __DIR__ . '/../../../public/api/index.php';
    private const string V11_PAGES = __DIR__ . '/../../../app/api/v1.1';

    /**
     * A route call: its verb, the methods a map() call lists, and its path in
     * either kind of quotes. ->post('/x', or ->map(['GET', 'HEAD'], "/x",
     */
    private const string ROUTE_CALL
        = '->(get|post|put|patch|delete|any|map)\(\s*(?:\[([^\]]*)\],\s*)?([\'"])(.+?)\3';

    /**
     * Served outside /api/v1.1 and kept only for old clients. They are left out
     * of the spec on purpose.
     */
    private const array UNDOCUMENTED = [
        '/api/version.php',
        '/api/vl/fetch-recency-vl-results.php',
    ];

    /** @return array<string, array<string, mixed>> spec path => operations */
    private static function specPaths(): array
    {
        return Yaml::parseFile(self::SPEC)['paths'];
    }

    /**
     * The URL a spec path is served at. v1.1 paths are relative to the
     * /api/v1.1 server. Every other version is written in full.
     */
    private static function url(string $specPath): string
    {
        return str_starts_with($specPath, '/api/') ? $specPath : '/api/v1.1' . $specPath;
    }

    /**
     * The routes a Slim front controller registers, top level and in groups.
     *
     * @return list<array{method: ?string, url: string}> method null: any method
     */
    private static function routesIn(string $source): array
    {
        $routes = [];
        $add = static function (array $call, string $prefix) use (&$routes): void {
            [, $verb, $mapped, , $path] = $call;
            $methods = match ($verb) {
                'any' => [null],
                'map' => self::mappedMethods($mapped),
                default => [$verb],
            };
            foreach ($methods as $method) {
                $routes[] = ['method' => $method, 'url' => $prefix . $path];
            }
        };

        preg_match_all('/\$app' . self::ROUTE_CALL . '/', $source, $calls, PREG_SET_ORDER);
        foreach ($calls as $call) {
            $add($call, '');
        }

        preg_match_all('/\$app->group\(\s*([\'"])(.+?)\1.*?\n\}\);/s', $source, $groups, PREG_SET_ORDER);
        foreach ($groups as [$body, , $prefix]) {
            preg_match_all('/\$group' . self::ROUTE_CALL . '/', $body, $calls, PREG_SET_ORDER);
            foreach ($calls as $call) {
                $add($call, $prefix);
            }
        }

        return $routes;
    }

    /**
     * The quoted methods a map() call lists, however the array is laid out. A
     * comment in the array is not a method. HEAD beside GET is answered as GET,
     * and the spec documents it as GET.
     *
     * @return list<string>
     */
    private static function mappedMethods(string $list): array
    {
        $list = (string) preg_replace('~//[^\n]*|/\*.*?\*/|#[^\n]*~s', '', $list);
        preg_match_all('/([\'"])([A-Za-z]+)\1/', $list, $m);
        $methods = array_map('strtolower', $m[2]);
        if (in_array('get', $methods, true)) {
            $methods = array_diff($methods, ['head']);
        }
        return array_values(array_unique($methods));
    }

    /** @return list<array{method: ?string, url: string}> every route the API serves */
    private static function servedRoutes(): array
    {
        $routes = self::routesIn((string) file_get_contents(self::ROUTES));

        // A v1.1 page answers whatever method it is sent
        $pages = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::V11_PAGES, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($pages as $page) {
            if ($page->getExtension() === 'php') {
                $relative = str_replace('\\', '/', substr($page->getPathname(), strlen(self::V11_PAGES)));
                $routes[] = ['method' => null, 'url' => '/api/v1.1' . $relative];
            }
        }

        return $routes;
    }

    public function testReadsEveryFormOfRouteDeclaration(): void
    {
        $source = <<<'PHP'
            $app->post('/api/v2/a', A::class);
            $app->get("/api/v2/b", B::class);
            $app->map(['GET', 'HEAD'], '/api/v1.1/health', C::class);
            $app->map([
                'GET',
                'HEAD',
            ], '/api/v2/e', F::class);
            $app->map(['HEAD'], '/api/v2/f', G::class);
            $app->map(['GET', 'POST'], '/api/v2/g', H::class);
            $app->map(['POST', 'HEAD' /* 'GET' */ // 'GET'
            ], '/api/v2/h', I::class);
            $app->any('/api/v1.1/init', function () {});
            $group = $app->group("/api/v1/x", function (RouteCollectorProxy $group): void {
                $group->post('/c', D::class);
                $group->get("/d", E::class)
                    ->add($m);
            });
            PHP;

        self::assertSame([
            ['method' => 'post', 'url' => '/api/v2/a'],
            ['method' => 'get', 'url' => '/api/v2/b'],
            ['method' => 'get', 'url' => '/api/v1.1/health'],
            ['method' => 'get', 'url' => '/api/v2/e'],
            ['method' => 'head', 'url' => '/api/v2/f'],
            ['method' => 'get', 'url' => '/api/v2/g'],
            ['method' => 'post', 'url' => '/api/v2/g'],
            ['method' => 'post', 'url' => '/api/v2/h'],
            ['method' => 'head', 'url' => '/api/v2/h'],
            ['method' => null, 'url' => '/api/v1.1/init'],
            ['method' => 'post', 'url' => '/api/v1/x/c'],
            ['method' => 'get', 'url' => '/api/v1/x/d'],
        ], self::routesIn($source));
    }

    public function testFindsTheRoutesItChecks(): void
    {
        // A pattern that stopped matching would make the next test pass on nothing.
        $urls = array_column(self::servedRoutes(), 'url');

        self::assertContains('/api/v2/user/profile', $urls);
        self::assertContains('/api/v1/interface/results', $urls);
        self::assertContains('/api/v1.1/vl/save-request.php', $urls);
        self::assertGreaterThan(30, count($urls));
    }

    public function testEveryServedRouteHasASpecOperation(): void
    {
        $documented = [];
        foreach (self::specPaths() as $specPath => $operations) {
            $documented[self::url($specPath)] = array_map('strtolower', array_keys($operations));
        }

        $missing = [];
        foreach (self::servedRoutes() as ['method' => $method, 'url' => $url]) {
            if (in_array($url, self::UNDOCUMENTED, true)) {
                continue;
            }
            // /api/v1.1/init is a second route to init.php
            $methods = $documented[$url] ?? $documented[$url . '.php'] ?? null;
            if ($methods === null) {
                $missing[] = $url;
            } elseif ($method !== null && !in_array($method, $methods, true)) {
                $missing[] = strtoupper($method) . ' ' . $url;
            }
        }

        self::assertSame([], $missing, 'Served by the API but missing from docs/api/openapi.yaml');
    }

    public function testEveryTokenCheckedOperationDocumentsA401(): void
    {
        $missing = [];
        foreach (self::specPaths() as $specPath => $operations) {
            if (!$this->refusedWithoutAToken(self::url($specPath))) {
                continue;
            }
            foreach ($operations as $method => $operation) {
                if (is_array($operation) && isset($operation['responses']) && !isset($operation['responses']['401'])) {
                    $missing[] = strtoupper($method) . ' ' . $specPath;
                }
            }
        }

        self::assertSame([], $missing, 'ApiAuthMiddleware answers 401 here, but the spec lists no 401');
    }

    /** Whether ApiAuthMiddleware stops a request to $url that carries no token. */
    private function refusedWithoutAToken(string $url): bool
    {
        // A request with no token is refused before UsersService is used.
        $users = (new ReflectionClass(UsersService::class))->newInstanceWithoutConstructor();
        $handler = new class implements RequestHandlerInterface {
            public bool $reached = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return new Response(204);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('POST', $url);
        $response = (new ApiAuthMiddleware($users))->process($request, $handler);

        return !$handler->reached && $response->getStatusCode() === 401;
    }
}
