<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Registries\AppRegistry;
use App\Services\CommonService;
use App\Services\DatabaseService;
use App\Services\FacilitiesService;
use App\Services\UsersService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionClass;

/**
 * The STS makes, edits, prints and moves Specimen Referral Manifests. A session
 * working as a lab on the STS (Cloud LIS mode: STS install, testing-lab access)
 * receives manifests through "Add Samples from Manifest" like a LIS, so
 * isAllowed() refuses it the STS manifest pages, the superadmin included. The
 * menu, the buttons and the ACL middleware all ask isAllowed(), so this one
 * check hides the pages everywhere.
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
            'privileges' => [self::VIEW => 'vl', self::ADD => 'vl'],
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

        self::assertTrue($users->isAllowed('/vl/requests/addSamplesFromManifest.php'));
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
}
