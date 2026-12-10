<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\FacilitiesService;
use App\Services\UsersService;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * Facility mapping limits an STS user to some collection sites. It predates
 * cloud-LIS, and lab users were mapped too: their result entry, failed results,
 * batches, referrals and lab reports then hid samples from clinics outside the
 * map. A lab user is scoped by lab, so the map no longer applies to one.
 *
 * Admins and API users keep their map: it can limit an STS admin to a region, and
 * it scopes the app API.
 *
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class LabUserFacilityMapTest extends TestCase
{
    private const DATABASE = 'intelis_lab_user_facility_map_test';

    private const PASSWORD = 'Password1';

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'recency' => ['crosslogin' => false, 'url' => ''],
                'system' => ['debug_mode' => false],
                'remoteURL' => '',
            ]);
        }
        require_once ROOT_PATH . '/app/system/version.php';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config',
            'resources', 'privileges', 'roles', 'roles_privileges_map', 'user_details',
            'user_login_history', 'facility_details', 'user_facility_map', 'activity_log',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $roles = [
            [1, 'Admin', 'AD', 'testing-lab'],
            [2, 'Remote Order', 'REMOTEORDER', 'collection-site'],
            [3, 'Lab Technician', 'LABTECH', 'testing-lab'],
            [4, 'API User', 'API', 'testing-lab'],
        ];
        foreach ($roles as [$id, $name, $code, $accessType]) {
            $db->insert('roles', [
                'role_id' => $id, 'role_name' => $name, 'role_code' => $code, 'status' => 'active',
                'access_type' => $accessType,
            ]);
        }
        $db->insert('facility_details', ['facility_id' => 10, 'facility_name' => 'Lab', 'facility_type' => 2]);
        foreach ([21, 22] as $clinic) {
            $db->insert('facility_details', [
                'facility_id' => $clinic, 'facility_name' => "Clinic $clinic", 'facility_type' => 1,
            ]);
        }
        foreach (['lab' => 3, 'clinic' => 2, 'admin' => 1, 'api' => 4] as $login => $roleId) {
            $db->insert('user_details', [
                'user_id' => "u-$login",
                'user_name' => ucfirst($login) . ' User',
                'login_id' => $login,
                'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT),
                'role_id' => $roleId,
                'status' => 'active',
                'force_password_reset' => 0,
                'testing_lab_id' => $roleId === 2 ? null : 10,
            ]);
            // Mapped as they were before cloud-LIS
            $db->insert('user_facility_map', ['user_id' => "u-$login", 'facility_id' => 21]);
        }
        ini_set('session.use_cookies', '0');
        session_start();
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function signIn(string $login): void
    {
        $request = LegacyAppHarness::withPost(
            ['username' => $login, 'password' => self::PASSWORD],
            '/login/login-process.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            ob_start();
            try {
                $handler->handle($request);
            } finally {
                ob_end_clean();
            }
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    break;
                }
            }
            if (!$cause instanceof RedirectException) {
                throw $e;
            }
        }
        self::assertSame("u-$login", $_SESSION['userId'] ?? null, (string) ($_SESSION['alertMsg'] ?? ''));
    }

    #[RunInSeparateProcess]
    public function testALabUserSignsInWithNoFacilityMap(): void
    {
        self::signIn('lab');

        self::assertNull($_SESSION['facilityMap']);
        self::assertNull($_SESSION['mappedProvinces']);
        self::assertSame(10, $_SESSION['labId']);
    }

    #[RunInSeparateProcess]
    public function testALabUsersOwnMapIsNotReadBackFromTheDatabase(): void
    {
        self::signIn('lab');

        $map = ContainerRegistry::get(FacilitiesService::class)->getUserFacilityMap('u-lab');

        self::assertNull($map);
        self::assertNull($_SESSION['facilityMap']);
    }

    #[RunInSeparateProcess]
    public function testACollectionSiteUserKeepsTheMap(): void
    {
        self::signIn('clinic');

        self::assertSame('21', $_SESSION['facilityMap']);
    }

    #[RunInSeparateProcess]
    public function testAnAdminKeepsTheMap(): void
    {
        self::signIn('admin');

        self::assertSame('21', $_SESSION['facilityMap']);
    }

    #[RunInSeparateProcess]
    public function testAnApiUserSigningInToTheWebKeepsTheMap(): void
    {
        self::signIn('api');

        self::assertSame('21', $_SESSION['facilityMap']);
    }

    #[RunInSeparateProcess]
    public function testAnotherUsersMapIsStillRead(): void
    {
        self::signIn('lab');

        // The app API reads its user's map this way.
        self::assertSame('21', ContainerRegistry::get(FacilitiesService::class)->getUserFacilityMap('u-clinic'));
    }

    /** Saves a user from the edit page, mapped to clinic 22, as an admin. */
    private static function saveUser(
        string $userId,
        int $roleId,
        string $appAccess = 'no',
        string $userName = 'Saved User',
        ?string $loginId = null
    ): void {
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        self::signIn('admin');
        $request = LegacyAppHarness::withPost([
            'userId' => base64_encode($userId),
            'userName' => $userName,
            'loginId' => $loginId ?? substr($userId, 2),
            'role' => (string) $roleId,
            'status' => 'active',
            'email' => '',
            'phoneNo' => '',
            'appAccessable' => $appAccess,
            'testingLabId' => '10',
            'selectedFacility' => MiscUtility::sqid([22]),
        ], '/users/edit-user-helper.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            ob_start();
            try {
                $handler->handle($request);
            } finally {
                ob_end_clean();
            }
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return;
                }
            }
            throw $e;
        }
    }

    /** @return list<int> */
    private static function mappedFacilities(string $userId): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            'SELECT facility_id FROM user_facility_map WHERE user_id = ? ORDER BY facility_id',
            [$userId]
        );
        return array_map(static fn(array $row): int => (int) $row['facility_id'], $rows);
    }

    /**
     * A name pasted with a tab, a line break and a zero-width space is saved
     * on one line, as typed; so is a login ID pasted with a trailing tab.
     */
    #[RunInSeparateProcess]
    public function testAPastedNameAndLoginIdAreSavedOnOneLine(): void
    {
        self::saveUser('u-lab', 3, 'no', "Saved\t \u{200B}User\r\nOne", "lab\t");

        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT user_name, login_id FROM user_details WHERE user_id = 'u-lab'"
        );
        self::assertSame('Saved User One', $row['user_name'], (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertSame('lab', $row['login_id']);
    }

    #[RunInSeparateProcess]
    public function testSavingALabUserDropsTheMapAndAddsNone(): void
    {
        self::saveUser('u-lab', 3);

        self::assertSame('Saved User', LegacyAppHarness::db()->rawQueryOne(
            "SELECT user_name FROM user_details WHERE user_id = 'u-lab'"
        )['user_name'], (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertSame([], self::mappedFacilities('u-lab'));
    }

    /** The map still scopes the mobile app's API, which a lab user may use. */
    #[RunInSeparateProcess]
    public function testSavingALabUserWithAppAccessKeepsTheChosenFacilities(): void
    {
        self::saveUser('u-lab', 3, 'yes');

        self::assertSame([22], self::mappedFacilities('u-lab'));
    }

    #[RunInSeparateProcess]
    public function testSavingACollectionSiteUserKeepsTheChosenFacilities(): void
    {
        self::saveUser('u-clinic', 2);

        self::assertSame([22], self::mappedFacilities('u-clinic'));
    }

    /**
     * A lab user with app access, who may edit users, opens their own record. The
     * edit page shows the stored map (getStoredFacilityMap), which scopes the app,
     * so saving the page keeps it. The page itself needs the full app header and
     * is not rendered here.
     */
    #[RunInSeparateProcess]
    public function testALabUsersStoredMapIsReadEvenForThemselves(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET app_access = 'yes' WHERE user_id = 'u-lab'");
        self::signIn('lab');

        self::assertSame('21', ContainerRegistry::get(FacilitiesService::class)->getStoredFacilityMap('u-lab'));
        self::assertNull(ContainerRegistry::get(FacilitiesService::class)->getUserFacilityMap('u-lab'));
        self::assertNull($_SESSION['facilityMap'], 'the web session still has none');
    }

    /**
     * A mapped admin's user lists name the users mapped to the admin's facilities,
     * and the lab users, who have no map: they enter and approve results.
     */
    #[RunInSeparateProcess]
    public function testAMappedAdminsUserListsIncludeLabUsersWithNoMap(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("DELETE FROM user_facility_map WHERE user_id IN ('u-lab', 'u-api')");
        $db->insert('user_details', [
            'user_id' => 'u-far', 'user_name' => 'Far Clinic User', 'login_id' => 'far',
            'password' => 'x', 'role_id' => 2, 'status' => 'active',
        ]);
        $db->insert('user_facility_map', ['user_id' => 'u-far', 'facility_id' => 22]);
        self::signIn('admin');
        $users = ContainerRegistry::get(UsersService::class);

        $signers = $users->getActiveLabScopedUsers();
        $all = $users->getAllUsers(null, 'active', 'drop-down');

        foreach ([$signers, $all] as $list) {
            self::assertArrayHasKey('u-lab', $list, 'the lab user is listed');
            self::assertArrayHasKey('u-clinic', $list, 'mapped to the same clinic');
            self::assertArrayNotHasKey('u-far', $list, 'mapped to another clinic');
            self::assertArrayNotHasKey('u-api', $list, 'an unmapped API user is not a lab user');
        }
    }

    /** With no map, a lab user's lists are kept to their own lab instead. */
    #[RunInSeparateProcess]
    public function testALabUsersUserListsLeaveOutAnotherLabsUsers(): void
    {
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'u-other', 'user_name' => 'Other Lab User', 'login_id' => 'other',
            'password' => 'x', 'role_id' => 3, 'status' => 'active', 'testing_lab_id' => 99,
        ]);
        self::signIn('lab');

        $users = ContainerRegistry::get(UsersService::class)->getAllUsers(null, 'active', 'drop-down');

        self::assertArrayHasKey('u-lab', $users, 'own lab');
        self::assertArrayHasKey('u-clinic', $users, 'no lab');
        self::assertArrayNotHasKey('u-other', $users, 'another lab');
    }

    /** The list is cached across requests: one session's list is not another's. */
    #[RunInSeparateProcess]
    public function testEachSessionMapGetsItsOwnCachedUserList(): void
    {
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'u-far', 'user_name' => 'Far Clinic User', 'login_id' => 'far',
            'password' => 'x', 'role_id' => 2, 'status' => 'active',
        ]);
        LegacyAppHarness::db()->insert('user_facility_map', ['user_id' => 'u-far', 'facility_id' => 22]);
        self::signIn('admin');
        $users = ContainerRegistry::get(UsersService::class);

        $first = $users->getAllUsers(null, 'active', 'drop-down');
        $_SESSION['facilityMap'] = '22';
        $second = $users->getAllUsers(null, 'active', 'drop-down');

        self::assertArrayHasKey('u-clinic', $first);
        self::assertArrayNotHasKey('u-far', $first);
        self::assertArrayHasKey('u-far', $second);
        self::assertArrayNotHasKey('u-clinic', $second);
    }

    /** A saved signer the list leaves out stays an option, so a save keeps it. */
    #[RunInSeparateProcess]
    public function testSavedUsersStayInANarrowedList(): void
    {
        $users = ContainerRegistry::get(UsersService::class);

        $list = $users->withSavedUsers(['u-lab' => 'Lab User'], ['u-admin', '', null, 'u-lab', 'u-gone', ['x']]);

        self::assertSame(['u-lab' => 'Lab User', 'u-admin' => 'Admin User'], $list);
    }

    #[RunInSeparateProcess]
    public function testAMapPassedInListsOnlyItsUsers(): void
    {
        LegacyAppHarness::db()->rawQuery("DELETE FROM user_facility_map WHERE user_id = 'u-lab'");

        // As the app API asks: the users of its user's facilities
        $users = ContainerRegistry::get(UsersService::class)->getAllUsers('21', 'active', 'drop-down');

        self::assertArrayHasKey('u-clinic', $users);
        self::assertArrayNotHasKey('u-lab', $users);
    }

    #[RunInSeparateProcess]
    public function testOnlyALabRoleIsALabUserRole(): void
    {
        $users = ContainerRegistry::get(UsersService::class);

        self::assertTrue($users->isLabUserRole(3));
        self::assertTrue($users->isLabUserRole('3'));
        self::assertFalse($users->isLabUserRole(1), 'admin');
        self::assertFalse($users->isLabUserRole(2), 'collection site');
        self::assertFalse($users->isLabUserRole(4), 'API user');
        self::assertFalse($users->isLabUserRole(99), 'no such role');
        self::assertFalse($users->isLabUserRole(null));
        self::assertFalse($users->isLabUserRole(['3']));
    }
}
