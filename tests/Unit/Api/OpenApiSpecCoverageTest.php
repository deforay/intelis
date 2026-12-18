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

    /** A route call and its path: ->post('/x', or ->map([...], '/x', */
    private const string ROUTE_CALL = '->(?:get|post|put|patch|delete|any|map)\(\s*(?:\[[^\]]*\],\s*)?\'([^\']+)\'';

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

    /** @return list<string> every URL the API serves */
    private static function servedUrls(): array
    {
        $urls = [];

        $source = (string) file_get_contents(self::ROUTES);
        preg_match_all('/\$app' . self::ROUTE_CALL . '/', $source, $m);
        array_push($urls, ...$m[1]);

        preg_match_all('/\$app->group\(\s*\'([^\']+)\'.*?\n\}\);/s', $source, $groups, PREG_SET_ORDER);
        foreach ($groups as [$body, $prefix]) {
            preg_match_all('/\$group' . self::ROUTE_CALL . '/', $body, $g);
            foreach ($g[1] as $path) {
                $urls[] = $prefix . $path;
            }
        }

        $pages = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(self::V11_PAGES, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($pages as $page) {
            if ($page->getExtension() === 'php') {
                $urls[] = '/api/v1.1' . substr($page->getPathname(), strlen(self::V11_PAGES));
            }
        }

        return array_values(array_unique($urls));
    }

    public function testFindsTheRoutesItChecks(): void
    {
        // A regex that stopped matching would make the next test pass on nothing.
        $urls = self::servedUrls();

        self::assertContains('/api/v2/user/profile', $urls);
        self::assertContains('/api/v1/interface/results', $urls);
        self::assertContains('/api/v1.1/vl/save-request.php', $urls);
        self::assertGreaterThan(30, count($urls));
    }

    public function testEveryServedRouteHasASpecPath(): void
    {
        $documented = array_map(self::url(...), array_keys(self::specPaths()));
        $missing = [];
        foreach (self::servedUrls() as $url) {
            // /api/v1.1/init is a second route to init.php
            if (in_array($url, $documented, true) || in_array($url . '.php', $documented, true)) {
                continue;
            }
            if (!in_array($url, self::UNDOCUMENTED, true)) {
                $missing[] = $url;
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
