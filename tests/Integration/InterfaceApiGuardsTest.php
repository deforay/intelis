<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Middlewares\Api\InterfaceApiEnabledMiddleware;
use App\Middlewares\Api\InterfaceRequestGuardMiddleware;
use App\Registries\ContainerRegistry;
use App\Services\InterfaceApi\InterfaceConnectionService;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The two guards public/api/index.php puts in front of every Interface API route.
 *
 * The API is off unless the server turns it on, and is then closed to every
 * caller, with nothing behind it reached. The unauthenticated /activate endpoint
 * takes a limited number of attempts per client address in each window.
 *
 * Both run as the route builds them: the real CommonService reading global_config,
 * and the real rate limiter on the file cache.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfaceApiGuardsTest extends TestCase
{
    private const DATABASE = 'intelis_interface_api_guards_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), ['global_config', 'system_config']);
    }

    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function setting(string $value): void
    {
        LegacyAppHarness::db()->insert('global_config', [
            'display_name' => 'Interface API', 'name' => 'interface_api_enabled', 'value' => $value,
        ]);
    }

    /** The routes behind a guard, recording whether they were reached. */
    private static function routes(): RequestHandlerInterface
    {
        return new class implements RequestHandlerInterface {
            public int $reached = 0;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached++;
                return new Response(204);
            }
        };
    }

    private static function post(string $path): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('POST', $path)
            ->withHeader('Content-Type', 'application/json');
    }

    /** @return array{0: int, 1: array<string, mixed>|null, 2: ResponseInterface} */
    private static function through(
        object $guard,
        ServerRequestInterface $request,
        RequestHandlerInterface $next
    ): array {
        $response = $guard->process($request, $next);
        $body = (string) $response->getBody();
        return [$response->getStatusCode(), $body === '' ? null : json_decode($body, true), $response];
    }

    private static function enabledGuard(): InterfaceApiEnabledMiddleware
    {
        return ContainerRegistry::get(InterfaceApiEnabledMiddleware::class);
    }

    public function testTheApiIsClosedOnAServerThatHasNotTurnedItOn(): void
    {
        $routes = self::routes();

        [$status, $body] = self::through(self::enabledGuard(), self::post('/api/v1/interface/results'), $routes);

        self::assertSame(503, $status);
        self::assertSame('interface_api_disabled', $body['error']['code']);
        self::assertSame(0, $routes->reached, 'nothing behind the guard ran');
    }

    public function testTheApiIsClosedWhenTheSettingIsAnythingButYes(): void
    {
        self::setting('no');
        $routes = self::routes();

        [$status] = self::through(self::enabledGuard(), self::post('/api/v1/interface/activate'), $routes);

        self::assertSame(503, $status);
        self::assertSame(0, $routes->reached);
    }

    /** The control for the two above: an enabled server reaches the routes. */
    public function testTheApiIsOpenOnceTurnedOn(): void
    {
        self::setting('yes');
        $routes = self::routes();

        [$status] = self::through(self::enabledGuard(), self::post('/api/v1/interface/results'), $routes);

        self::assertSame(204, $status);
        self::assertSame(1, $routes->reached);
    }

    public function testActivationAttemptsFromOneAddressAreLimited(): void
    {
        $guard = ContainerRegistry::get(InterfaceRequestGuardMiddleware::class);
        $routes = self::routes();
        $allowed = InterfaceConnectionService::ACTIVATION_MAX_ATTEMPTS;
        $_SERVER['REMOTE_ADDR'] = '198.51.100.7';

        for ($attempt = 1; $attempt <= $allowed; $attempt++) {
            [$status] = self::through($guard, self::post('/api/v1/interface/activate'), $routes);
            self::assertSame(204, $status, "attempt $attempt is within the limit");
        }
        [$status, $body, $response] = self::through($guard, self::post('/api/v1/interface/activate'), $routes);

        self::assertSame(429, $status, 'one attempt over the limit is refused');
        self::assertSame('rate_limit_exceeded', $body['error']['code']);
        self::assertSame(
            (string) InterfaceConnectionService::ACTIVATION_WINDOW_SECONDS,
            $response->getHeaderLine('Retry-After')
        );
        self::assertSame($allowed, $routes->reached, 'the refused attempt never reached activation');

        // Another address has its own count.
        $_SERVER['REMOTE_ADDR'] = '198.51.100.8';
        [$status] = self::through($guard, self::post('/api/v1/interface/activate'), $routes);
        self::assertSame(204, $status);
    }

    /** /results carries a credential, so it has a size ceiling but no attempt limit. */
    public function testResultsAreNotHeldToTheActivationLimit(): void
    {
        $guard = ContainerRegistry::get(InterfaceRequestGuardMiddleware::class);
        $routes = self::routes();
        $_SERVER['REMOTE_ADDR'] = '198.51.100.9';
        $posts = InterfaceConnectionService::ACTIVATION_MAX_ATTEMPTS + 2;

        for ($post = 1; $post <= $posts; $post++) {
            self::through($guard, self::post('/api/v1/interface/results'), $routes);
        }

        self::assertSame($posts, $routes->reached);
    }
}
