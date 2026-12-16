<?php

declare(strict_types=1);

namespace Tests\Unit\Middlewares;

use App\Exceptions\SystemException;
use App\Middlewares\App\ActiveModuleMiddleware;
use App\Services\SystemService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * A page of a test that is off answers 404. Every other page goes on.
 */
final class ActiveModuleMiddlewareTest extends TestCase
{
    private array $originalSession;

    protected function setUp(): void
    {
        $this->originalSession = $_SESSION ?? [];
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->originalSession;
    }

    public function testAPageOfATestThatIsOffAnswers404(): void
    {
        $paths = [
            '/tb/requests/tb-requests.php',
            '/vl/../tb/requests/tb-requests.php',
            '/./tb/requests/tb-requests.php',
        ];
        foreach ($paths as $path) {
            try {
                $this->passes(['vl', 'eid'], $path);
                $this->fail("$path was let through");
            } catch (SystemException $e) {
                $this->assertSame(404, $e->getCode(), $path);
                $this->assertSame($e->getMessage(), $_SESSION['errorDisplayMessage'] ?? null, $path);
            }
        }
    }

    public function testAPageOfAnActiveTestGoesOn(): void
    {
        $this->assertTrue($this->passes(['vl', 'tb'], '/tb/requests/tb-requests.php'));
        $this->assertTrue($this->passes(['covid19'], '/covid-19/requests/covid-19-requests.php'));
    }

    public function testAPageOutsideEveryTestFolderGoesOn(): void
    {
        $this->assertTrue($this->passes([], '/dashboard/index.php'));
        $this->assertTrue($this->passes([], '/login/login.php'));
        $this->assertTrue($this->passes([], '/'));
    }

    public function testAPageThatOtherTestsUseGoesOnWhileItsTestIsOff(): void
    {
        // The Burkina Faso VL forms load provinces from the COVID-19 folder
        $this->assertTrue($this->passes(['vl'], '/covid-19/requests/get-province-district-list.php'));
        $this->assertTrue($this->passes(['tb'], '/vl/result-mail/test-result-email-config.php'));

        $this->expectException(SystemException::class);
        $this->passes(['vl'], '/covid-19/requests/covid-19-add-request.php');
    }

    public function testTheResultImportPageOfATestThatIsOffAnswers404(): void
    {
        $this->assertTrue($this->passes(['vl'], '/import-result/import-file.php?t=vl'));
        $this->expectException(SystemException::class);
        $this->passes(['vl'], '/import-result/import-file.php?t=tb');
    }

    /**
     * The real list: TB is on in the config but turned off at sign-in. Its
     * pages answer 404, and settings pages still see TB as active. In its
     * own process, as it defines SYSTEM_CONFIG.
     */
    #[RunInSeparateProcess]
    public function testATestTurnedOffAtSignInAnswers404AndStaysInTheSettingsList(): void
    {
        define('SYSTEM_CONFIG', ['modules' => ['vl' => true, 'tb' => true, 'cd4' => false]]);
        $_SESSION['modulesWithoutForm'] = ['tb'];
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response();
            }
        };
        $factory = new ServerRequestFactory();
        $middleware = new ActiveModuleMiddleware();

        $vlPage = $factory->createServerRequest('GET', 'https://lis.test/vl/requests/vl-requests.php');
        $middleware->process($vlPage, $handler);
        $this->assertSame(['vl', 'tb'], SystemService::getActiveModules(onlyTests: true));
        $this->assertSame(['vl'], SystemService::getAvailableModules(onlyTests: true));

        $this->expectException(SystemException::class);
        $tbPage = $factory->createServerRequest('GET', 'https://lis.test/tb/requests/tb-requests.php');
        $middleware->process($tbPage, $handler);
    }

    /** @param string[] $activeTests */
    private function passes(array $activeTests, string $path): bool
    {
        $handled = false;
        $handler = new class ($handled) implements RequestHandlerInterface {
            public function __construct(private bool &$handled)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->handled = true;
                return new Response();
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'https://lis.test' . $path);
        (new ActiveModuleMiddleware(static fn(): array => $activeTests))->process($request, $handler);
        return $handled;
    }
}
