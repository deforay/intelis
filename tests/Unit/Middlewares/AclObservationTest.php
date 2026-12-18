<?php

declare(strict_types=1);

namespace Tests\Unit\Middlewares;

use App\Exceptions\SystemException;
use App\Middlewares\App\AclMiddleware;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\PageAccessRule;
use App\Services\UsersService;
use App\Utilities\AclObservationLog;
use App\Utilities\FileCacheUtility;
use App\Utilities\LoggerUtility;
use Monolog\Handler\TestHandler;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionProperty;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * AclMiddleware still lets in every request the AJAX header or the Referer
 * lets in today. When the stricter PageAccessRule would refuse one, or allow
 * it only by the folder fallback, the middleware writes one line to the
 * observation log. Nothing else changes.
 */
final class AclObservationTest extends TestCase
{
    private const LIST_PAGE = '/vl/results/vl-results.php';

    private array $originalSession;
    private string $logDir;

    protected function setUp(): void
    {
        $this->originalSession = $_SESSION ?? [];
        $this->logDir = sys_get_temp_dir() . '/acl-observations-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->logDir);
        AclObservationLog::$directory = $this->logDir;

        $_SESSION = [
            'instance' => ['type' => 'vluser'],
            'accessType' => 'testing-lab',
            'roleId' => 2,
            'privileges' => [self::LIST_PAGE => 'vl', 'vl-results.php' => 'vl', '/dashboard/index.php' => 'common'],
            // Read by UsersService::getPrivilegedPaths() before the database
            'privilegedPaths' => [self::LIST_PAGE => true, '/dashboard/index.php' => true],
        ];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->originalSession;
        AclObservationLog::$directory = null;
        exec('rm -rf ' . escapeshellarg($this->logDir));
    }

    private static function users(): UsersService
    {
        $cache = new class extends FileCacheUtility {
            public function __construct()
            {
            }

            public function get(
                string $key,
                callable $computeValueCallback,
                ?array $tags = [],
                int $expiration = 3600
            ): mixed {
                return [];
            }
        };
        $db = (new ReflectionClass(DatabaseService::class))->newInstanceWithoutConstructor();
        $facilities = (new ReflectionClass(FacilitiesService::class))->newInstanceWithoutConstructor();
        $common = new CommonService($db, $facilities, $cache);

        return new UsersService($db, $common);
    }

    /**
     * Sends one request through the middleware with the given headers.
     *
     * @param array<string, string> $headers
     */
    private function send(string $uri, array $headers, ?PageAccessRule $rule = null): bool
    {
        AppRegistry::set('currentRequestURI', $uri);
        AppRegistry::set('currentRequestBaseName', basename((string) parse_url($uri, PHP_URL_PATH)));
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://lab.test' . $uri)
            ->withHeader('Host', 'lab.test');
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $handler = new class implements RequestHandlerInterface {
            public bool $reached = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return new Response();
            }
        };

        // As a web request: on the command line the middleware lets everything in
        $middleware = new class (self::users()) extends AclMiddleware {
            protected function isCli(): bool
            {
                return false;
            }
        };
        if ($rule instanceof PageAccessRule) {
            (new ReflectionProperty(AclMiddleware::class, 'accessRule'))->setValue($middleware, $rule);
        }
        try {
            $middleware->process($request, $handler);
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
        }
        return $handler->reached;
    }

    private static function rule(): PageAccessRule
    {
        return new PageAccessRule(
            ['/vl/results/get-results.php' => [self::LIST_PAGE]],
            [self::LIST_PAGE => true, '/dashboard/index.php' => true, '/global-config/edit-global-config.php' => true]
        );
    }

    /** @return list<list<string>> the log's lines, split into columns */
    private function lines(): array
    {
        $file = AclObservationLog::file();
        if (!is_file($file)) {
            return [];
        }
        return array_map(
            static fn(string $line): array => array_slice(explode("\t", $line), 1),
            file($file, FILE_IGNORE_NEW_LINES)
        );
    }

    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest', 'Referer' => 'http://lab.test/dashboard/index.php'];

    public function testAnAjaxRequestTheRuleWouldRefuseStillGoesThroughAndIsLogged(): void
    {
        self::assertTrue($this->send('/global-config/global-config-helper.php?x=1', self::AJAX, self::rule()));

        self::assertSame(
            [['deny', '/global-config/global-config-helper.php', '/dashboard/index.php', '2', 'ajax']],
            $this->lines()
        );
    }

    public function testARefererRequestTheRuleWouldRefuseStillGoesThroughAndIsLogged(): void
    {
        $referer = ['Referer' => 'http://lab.test/dashboard/index.php'];

        self::assertTrue($this->send('/global-config/global-config-helper.php', $referer, self::rule()));

        self::assertSame(
            [['deny', '/global-config/global-config-helper.php', '/dashboard/index.php', '2', 'referer']],
            $this->lines()
        );
    }

    public function testAHelperOfAHeldPageIsNotLogged(): void
    {
        self::assertTrue($this->send('/vl/results/get-results.php', self::AJAX, self::rule()));

        self::assertSame([], $this->lines());
    }

    public function testAFolderFallbackIsLoggedAsFolder(): void
    {
        self::assertTrue($this->send('/vl/results/unlinked.php', self::AJAX, self::rule()));

        self::assertSame('folder', $this->lines()[0][0] ?? null);
    }

    public function testASessionLogsTheSameRequestOnce(): void
    {
        $this->send('/global-config/global-config-helper.php', self::AJAX, self::rule());
        $this->send('/global-config/global-config-helper.php', self::AJAX, self::rule());

        self::assertCount(1, $this->lines());
    }

    public function testThePageItselfIsNeitherLoggedNorChanged(): void
    {
        self::assertTrue($this->send(self::LIST_PAGE, [], self::rule()));

        self::assertSame([], $this->lines());
    }

    public function testARequestWithoutEitherHeaderIsStillRefused(): void
    {
        self::assertFalse($this->send('/global-config/global-config-helper.php', [], self::rule()));

        self::assertSame([], $this->lines());
    }

    public function testAFullLogStopsGrowing(): void
    {
        file_put_contents(AclObservationLog::file(), str_repeat('x', AclObservationLog::MAX_BYTES));

        $this->send('/global-config/global-config-helper.php', self::AJAX, self::rule());

        self::assertSame(AclObservationLog::MAX_BYTES, filesize(AclObservationLog::file()));
    }

    public function testTheRealCallerMapLoadsWhenNoRuleIsGiven(): void
    {
        // The generated map links the save helper to its settings page
        self::assertTrue($this->send('/global-config/global-config-helper.php', self::AJAX));

        self::assertSame('deny', $this->lines()[0][0] ?? null);
    }

    public function testAPageThatFailsReachesTheErrorHandlerWithItsCauseAndIsNotLoggedHere(): void
    {
        AppRegistry::set('currentRequestURI', self::LIST_PAGE);
        AppRegistry::set('currentRequestBaseName', basename(self::LIST_PAGE));
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://lab.test' . self::LIST_PAGE);
        $cause = new RuntimeException('The page broke');
        $page = new class ($cause) implements RequestHandlerInterface {
            public function __construct(private readonly RuntimeException $cause)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->cause;
            }
        };
        $middleware = new class (self::users()) extends AclMiddleware {
            protected function isCli(): bool
            {
                return false;
            }
        };
        (new ReflectionProperty(AclMiddleware::class, 'accessRule'))->setValue($middleware, self::rule());
        $logs = new TestHandler();
        LoggerUtility::getLogger()->pushHandler($logs);

        try {
            $middleware->process($request, $page);
            self::fail('the failure goes on to the error handler');
        } catch (SystemException $e) {
            self::assertSame(500, $e->getCode());
            self::assertSame($cause, $e->getPrevious(), 'the handler logs the page\'s own error and line');
        } finally {
            LoggerUtility::getLogger()->popHandler();
        }
        self::assertSame([], $logs->getRecords(), 'the error handler logs it once');
    }
}
