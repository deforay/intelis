<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Exceptions\SystemException;
use App\Middlewares\App\AclMiddleware;
use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\UsersService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

/**
 * The STS makes, edits, prints and moves Specimen Referral Manifests. A session
 * working as a lab on the STS (Cloud LIS mode: STS install, testing-lab access)
 * receives manifests through "Add Samples from Manifest" like a LIS, so
 * isAllowed() refuses it the STS manifest pages, the superadmin included. The
 * menu and the buttons ask isAllowed(); AclMiddleware asks the same rule before
 * its AJAX and Referer exceptions, so no request reaches the pages either.
 */
final class UsersServiceStsOnlyPagesTest extends TestCase
{
    private const string VIEW = '/specimen-referral-manifest/view-manifests.php?t=vl';
    private const string ADD = '/specimen-referral-manifest/add-manifest.php?t=vl';

    private array $originalSession;

    protected function setUp(): void
    {
        $this->originalSession = $_SESSION ?? [];
    }

    protected function tearDown(): void
    {
        $_SESSION = $this->originalSession;
    }

    /**
     * CommonService is final, so it is built for real (see
     * CommonServiceOwnLabIdTest). The instance-type helpers run off $_SESSION,
     * and isAllowed() reads nothing from the database.
     */
    private function service(string $instanceType, string $accessType, int $roleId): UsersService
    {
        $_SESSION = [
            'instance' => ['type' => $instanceType],
            'accessType' => $accessType,
            'roleId' => $roleId,
            'privileges' => [self::VIEW => 'vl', self::ADD => 'vl', '/dashboard/index.php' => 'common'],
        ];

        $cache = new class extends FileCacheUtility {
            public function __construct()
            {
                // Skips parent::__construct(): it builds filesystem adapters this
                // stub never reads.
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
        $common = new CommonService(
            $db,
            (new ReflectionClass(FacilitiesService::class))->newInstanceWithoutConstructor(),
            $cache
        );

        return new UsersService($db, $common);
    }

    public static function stsOnlyPages(): array
    {
        return [
            'list page' => [self::VIEW],
            'add page' => [self::ADD],
            'add helper' => ['/specimen-referral-manifest/add-manifest-helper.php'],
            'edit page' => ['/specimen-referral-manifest/edit-manifest.php?t=vl&id=MQ=='],
            'move page' => ['/specimen-referral-manifest/move-manifest.php?t=vl'],
            'list data' => ['/specimen-referral-manifest/get-manifests.php'],
            'manifest pdf' => ['/specimen-referral-manifest/generateVLManifest.php'],
            'dot alias' => ['/specimen-referral-manifest/./add-manifest-helper.php'],
            'leading dot' => ['/./specimen-referral-manifest/edit-manifest-helper.php'],
            'double slash' => ['//specimen-referral-manifest//get-manifests.php'],
        ];
    }

    #[DataProvider('stsOnlyPages')]
    public function testCloudLisSuperadminIsRefused(string $page): void
    {
        self::assertFalse($this->service('stsmode', 'testing-lab', 1)->isAllowed($page));
    }

    #[DataProvider('stsOnlyPages')]
    public function testCloudLisUserWithThePrivilegeIsRefused(string $page): void
    {
        self::assertFalse($this->service('remoteuser', 'testing-lab', 2)->isAllowed($page));
    }

    #[DataProvider('stsOnlyPages')]
    public function testStsCollectionSiteSuperadminIsAllowed(string $page): void
    {
        self::assertTrue($this->service('stsmode', 'collection-site', 1)->isAllowed($page));
    }

    public function testStsCollectionSiteUserKeepsTheirPrivileges(): void
    {
        $users = $this->service('stsmode', 'collection-site', 3);

        self::assertTrue($users->isAllowed(self::VIEW));
        self::assertTrue($users->isAllowed(self::ADD));
        self::assertFalse($users->isAllowed('/specimen-referral-manifest/move-manifest.php?t=vl'));
    }

    public function testLisSuperadminIsUnchanged(): void
    {
        self::assertTrue($this->service('lismode', 'testing-lab', 1)->isAllowed(self::VIEW));
    }

    /** The lab side of manifests stays open to a Cloud LIS session. */
    public function testCloudLisKeepsReceivingManifests(): void
    {
        $users = $this->service('stsmode', 'testing-lab', 1);

        self::assertTrue($users->isAllowed('/vl/requests/add-samples-from-manifest.php'));
        self::assertTrue($users->isAllowed('/specimen-referral-manifest/verify-manifest.php'));
    }

    /** AclMiddleware passes the request object, which resolves to currentRequestURI. */
    public function testRequestObjectIsCheckedByItsPath(): void
    {
        $users = $this->service('stsmode', 'testing-lab', 1);
        AppRegistry::set('currentRequestURI', self::VIEW);
        AppRegistry::set('currentRequestBaseName', 'view-manifests.php');

        self::assertFalse($users->isAllowed($this->createStub(ServerRequestInterface::class)));
    }

    /**
     * Runs a request through AclMiddleware and reports whether it reached the
     * page. The request carries the AJAX header and a same-origin Referer to a
     * page the user may open, the two ways past the middleware's path check.
     */
    private function reachesPage(UsersService $users, string $uri): bool
    {
        // public/index.php cleans the path this way before the middleware runs.
        $uri = preg_replace('/([\\/\\.])\\1+/', '$1', $uri);
        AppRegistry::set('currentRequestURI', $uri);
        AppRegistry::set('currentRequestBaseName', basename((string) parse_url($uri, PHP_URL_PATH)));
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', 'http://lab.test' . $uri)
            ->withHeader('Host', 'lab.test')
            ->withHeader('X-Requested-With', 'XMLHttpRequest')
            ->withHeader('Referer', 'http://lab.test/dashboard/index.php');

        $handler = new class implements RequestHandlerInterface {
            public bool $reached = false;

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->reached = true;
                return new Response();
            }
        };

        try {
            (new AclMiddleware($users))->process($request, $handler);
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
        }

        return $handler->reached;
    }

    #[DataProvider('stsOnlyPages')]
    public function testMiddlewareRefusesCloudLisDespiteAjaxAndReferer(string $page): void
    {
        self::assertFalse($this->reachesPage($this->service('stsmode', 'testing-lab', 1), $page));
    }

    #[DataProvider('stsOnlyPages')]
    public function testMiddlewareLetsStsCollectionSiteThrough(string $page): void
    {
        self::assertTrue($this->reachesPage($this->service('stsmode', 'collection-site', 1), $page));
    }

    public function testMiddlewareLetsCloudLisReachOtherPages(): void
    {
        self::assertTrue($this->reachesPage(
            $this->service('stsmode', 'testing-lab', 1),
            '/vl/requests/add-samples-from-manifest.php'
        ));
    }
}
