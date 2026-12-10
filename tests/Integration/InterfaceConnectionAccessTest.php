<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Contracts\InterfaceApi\InterfaceInstallationRepositoryInterface;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Repositories\InterfaceApi\MySqlInterfaceInstallationRepository;
use App\Services\CommonService;
use App\Services\InterfaceApi\InterfaceFacilityAccessService;
use App\Services\InterfaceApi\InterfaceInstallationService;
use DI\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Who may manage a testing lab's Interface Tool connections, through
 * InterfaceFacilityAccessService::canManage() with the real session and settings,
 * and through the action page the facility screen posts to.
 *
 * A LIS manages only the lab it is configured as. A cloud-LIS operator manages
 * only the lab assigned to them. An STS user manages the labs in their facility
 * map, and the STS admin every lab. A facility that is not a testing lab has no
 * connections to manage.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfaceConnectionAccessTest extends TestCase
{
    private const DATABASE = 'intelis_interface_connection_access_test';

    private const OWN_LAB = 101;
    private const OTHER_LAB = 202;
    private const CLINIC = 303;

    private const PRIVILEGE = '/facilities/edit-facility.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 'activity_log', 'facility_details',
            'interface_installations', 'interface_activation_codes',
        ]);
        // As app/system/di.php binds it.
        $container = ContainerRegistry::getContainer();
        self::assertInstanceOf(Container::class, $container);
        $container->set(
            InterfaceInstallationRepositoryInterface::class,
            new MySqlInterfaceInstallationRepository($db)
        );
        foreach ([self::OWN_LAB => 2, self::OTHER_LAB => 2, self::CLINIC => 1] as $id => $type) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => "Facility $id", 'facility_type' => $type, 'status' => 'active',
            ]);
        }
        $db->insert('global_config', [
            'display_name' => 'Interface API', 'name' => 'interface_api_enabled', 'value' => 'yes',
        ]);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function instance(string $type, ?int $configuredLab = null): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('system_config', ['display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => $type]);
        if ($configuredLab !== null) {
            $db->insert('system_config', [
                'display_name' => 'Testing lab', 'name' => 'sc_testing_lab_id', 'value' => (string) $configuredLab,
            ]);
        }
    }

    /** @param array<string, mixed> $session */
    private static function signIn(string $instanceType, array $session): void
    {
        LegacyAppHarness::withSession($session + [
            'userId' => 'u1', 'roleId' => 2, 'instance' => ['type' => $instanceType],
            'privileges' => [self::PRIVILEGE => 'yes'],
        ]);
    }

    private static function cloudOperator(int $labId): void
    {
        self::instance('remoteuser');
        self::signIn('remoteuser', ['accessType' => 'testing-lab', 'labId' => $labId]);
    }

    private static function canManage(int $facilityId): bool
    {
        return ContainerRegistry::get(InterfaceFacilityAccessService::class)->canManage($facilityId);
    }

    public function testALisManagesOnlyTheLabItIsConfiguredAs(): void
    {
        self::instance('vluser', self::OWN_LAB);
        // A facility map on the session does not widen what a LIS manages.
        self::signIn('vluser', ['facilityMap' => (string) self::OTHER_LAB]);

        self::assertTrue(self::canManage(self::OWN_LAB));
        self::assertFalse(self::canManage(self::OTHER_LAB));
    }

    public function testACloudLisOperatorManagesOnlyTheirAssignedLab(): void
    {
        self::cloudOperator(self::OWN_LAB);
        $_SESSION['facilityMap'] = (string) self::OTHER_LAB;

        self::assertTrue(self::canManage(self::OWN_LAB));
        self::assertFalse(self::canManage(self::OTHER_LAB), 'lab users are scoped by lab, not facility map');
    }

    public function testACloudLisOperatorWithNoLabManagesNone(): void
    {
        self::cloudOperator(0);

        self::assertFalse(self::canManage(self::OWN_LAB));
        self::assertFalse(self::canManage(self::OTHER_LAB));
    }

    public function testAnStsUserManagesTheLabsInTheirFacilityMap(): void
    {
        self::instance('remoteuser');
        self::signIn('remoteuser', [
            'accessType' => 'collection-site', 'facilityMap' => self::OWN_LAB . ',' . self::CLINIC,
        ]);

        self::assertTrue(self::canManage(self::OWN_LAB));
        self::assertFalse(self::canManage(self::OTHER_LAB));
    }

    public function testTheStsAdminManagesEveryLab(): void
    {
        self::instance('remoteuser');
        self::signIn('remoteuser', ['roleId' => 1]);

        self::assertTrue(self::canManage(self::OWN_LAB));
        self::assertTrue(self::canManage(self::OTHER_LAB));
    }

    public function testAFacilityThatIsNotATestingLabHasNoConnections(): void
    {
        self::instance('remoteuser');
        self::signIn('remoteuser', ['roleId' => 1]);

        self::assertFalse(self::canManage(self::CLINIC));
    }

    private static function installations(): InterfaceInstallationService
    {
        return ContainerRegistry::get(InterfaceInstallationService::class);
    }

    /** @return array{installationId: string, activationCodeId: int} an active installation and an open code */
    private static function connectionsOf(int $labId): array
    {
        $code = self::installations()->createActivationCode($labId, 30, 'test')['activationCode'];
        $installation = self::installations()->activate($code, "source-lab-$labId-01", "Bench of lab $labId");
        $open = self::installations()->createActivationCode($labId, 30, 'test');
        return [
            'installationId' => $installation['installationId'],
            'activationCodeId' => $open['activationCodeId'],
        ];
    }

    /** @return array<string, mixed> the page's JSON answer */
    private static function post(array $post): array
    {
        $request = LegacyAppHarness::withPost($post, '/facilities/interface-connection-action.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();
        return json_decode($body, true) ?? ['unparsed' => $body];
    }

    /** @return array{codes: int, revokedCodes: int, revokedInstallations: int} */
    private static function stateOf(int $labId): array
    {
        $db = LegacyAppHarness::db();
        return [
            'codes' => (int) $db->rawQueryOne(
                'SELECT COUNT(*) n FROM interface_activation_codes WHERE facility_id = ?',
                [$labId]
            )['n'],
            'revokedCodes' => (int) $db->rawQueryOne(
                'SELECT COUNT(*) n FROM interface_activation_codes WHERE facility_id = ? AND revoked_at IS NOT NULL',
                [$labId]
            )['n'],
            'revokedInstallations' => (int) $db->rawQueryOne(
                'SELECT COUNT(*) n FROM interface_installations WHERE facility_id = ? AND revoked_at IS NOT NULL',
                [$labId]
            )['n'],
        ];
    }

    /** @return iterable<string, array{string}> */
    public static function actions(): iterable
    {
        foreach (['generate-new', 'generate-reconnect', 'revoke-installation', 'revoke-code'] as $action) {
            yield $action => [$action];
        }
    }

    /** @return array<string, string> the post for an action against the given lab's connections */
    private static function postFor(string $action, int $labId, array $connections): array
    {
        return [
            'action' => $action,
            'facilityId' => (string) $labId,
            'installationId' => $connections['installationId'],
            'activationCodeId' => (string) $connections['activationCodeId'],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('actions')]
    public function testAnOperatorCannotChangeAnotherLabsConnections(string $action): void
    {
        $connections = self::connectionsOf(self::OTHER_LAB);
        self::cloudOperator(self::OWN_LAB);
        $before = self::stateOf(self::OTHER_LAB);

        $answer = self::post(self::postFor($action, self::OTHER_LAB, $connections));

        self::assertSame('facility_access_denied', $answer['error']['code'] ?? null, json_encode($answer));
        self::assertSame($before, self::stateOf(self::OTHER_LAB), 'nothing of the other lab changed');
    }

    /** The control for the refusals: the same posts against the operator's own lab go through. */
    #[RunInSeparateProcess]
    #[DataProvider('actions')]
    public function testAnOperatorChangesTheirOwnLabsConnections(string $action): void
    {
        $connections = self::connectionsOf(self::OWN_LAB);
        self::cloudOperator(self::OWN_LAB);
        $before = self::stateOf(self::OWN_LAB);

        $answer = self::post(self::postFor($action, self::OWN_LAB, $connections));

        self::assertSame('success', $answer['status'] ?? null, json_encode($answer));
        self::assertNotSame($before, self::stateOf(self::OWN_LAB));
    }
}
