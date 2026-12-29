<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * The add-user and edit-user helpers touch one user and read one role and one
 * lab. Each test keeps a neighbour that a missing condition would reach: another
 * user, another lab, a clinic, and an Admin role listed first.
 *
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class UserSaveScopeTest extends TestCase
{
    private const DATABASE = 'intelis_user_save_scope_test';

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
                'instance-name' => '',
            ]);
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        require_once ROOT_PATH . '/app/system/version.php';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config',
            'resources', 'privileges', 'roles', 'roles_privileges_map', 'user_details',
            'facility_details', 'user_facility_map', 'activity_log', 'geographical_divisions', 'track_api_requests',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        // The Admin role comes first, so a role read without its id gets testing-lab
        $roles = [
            [1, 'Admin', 'AD', 'testing-lab'],
            [2, 'Remote Order', 'REMOTEORDER', 'collection-site'],
            [3, 'Lab Technician', 'LABTECH', 'testing-lab'],
        ];
        foreach ($roles as [$id, $name, $code, $accessType]) {
            $db->insert('roles', [
                'role_id' => $id, 'role_name' => $name, 'role_code' => $code, 'status' => 'active',
                'access_type' => $accessType,
            ]);
        }
        // Lab 10 comes first, so a lab read without its id gets 10
        $db->insert('facility_details', ['facility_id' => 10, 'facility_name' => 'Lab Ten', 'facility_type' => 2]);
        $db->insert('facility_details', ['facility_id' => 11, 'facility_name' => 'Lab Eleven', 'facility_type' => 2]);
        $db->insert('facility_details', ['facility_id' => 21, 'facility_name' => 'Clinic', 'facility_type' => 1]);
        // u-admin sorts first, in lab 10
        foreach (['admin' => [1, 10], 'lab' => [3, 11], 'other' => [3, 11]] as $login => [$roleId, $labId]) {
            $db->insert('user_details', [
                'user_id' => "u-$login",
                'user_name' => ucfirst($login) . ' User',
                'login_id' => $login,
                'role_id' => $roleId,
                'status' => 'active',
                'force_password_reset' => 0,
                'testing_lab_id' => $labId,
            ]);
            $db->insert('user_facility_map', ['user_id' => "u-$login", 'facility_id' => 21]);
        }
        LegacyAppHarness::withSession(['userId' => 'u-admin', 'loginId' => 'admin', 'roleId' => 1]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function drive(string $page, array $post): void
    {
        $request = LegacyAppHarness::withPost($post + [
            'status' => 'active',
            'email' => '',
            'phoneNo' => '',
            'appAccessable' => 'no',
        ], $page);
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

    private static function editUser(string $userId, int $roleId, string $labId, string $userName = 'Saved User'): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode($userId),
            'userName' => $userName,
            'loginId' => substr($userId, 2),
            'role' => (string) $roleId,
            'testingLabId' => $labId,
        ]);
    }

    private static function addUser(int $roleId, string $labId): void
    {
        self::drive('/users/add-user-helper.php', [
            'userName' => 'New User',
            'loginId' => 'new',
            'role' => (string) $roleId,
            'password' => 'Password1!',
            'testingLabId' => $labId,
            'selectedFacility' => MiscUtility::sqid([21]),
        ]);
    }

    /** @return array<string, mixed> */
    private static function user(string $where, array $params): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT user_name, login_id, testing_lab_id FROM user_details WHERE $where",
            $params
        );
        self::assertIsArray($row, (string) ($_SESSION['alertMsg'] ?? ''));
        return $row;
    }

    private static function labOf(string $userId): ?int
    {
        $lab = self::user('user_id = ?', [$userId])['testing_lab_id'];
        return $lab === null ? null : (int) $lab;
    }

    private static function newUsersLab(): ?int
    {
        $lab = self::user('login_id = ?', ['new'])['testing_lab_id'];
        return $lab === null ? null : (int) $lab;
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

    #[RunInSeparateProcess]
    public function testEditingAUserLeavesAnotherUsersRowAndMap(): void
    {
        self::editUser('u-lab', 3, '11');

        self::assertSame('Saved User', self::user('user_id = ?', ['u-lab'])['user_name']);
        self::assertSame([], self::mappedFacilities('u-lab'));
        $other = self::user('user_id = ?', ['u-other']);
        self::assertSame('Other User', $other['user_name']);
        self::assertSame('other', $other['login_id']);
        self::assertSame([21], self::mappedFacilities('u-other'));
    }

    /** The old map goes before the new one is saved, so the list is read before both. */
    #[RunInSeparateProcess]
    public function testADamagedFacilityListSavesNothing(): void
    {
        $post = ['userName' => 'Changed', 'role' => '3', 'appAccessable' => 'yes', 'selectedFacility' => '["21"'];
        foreach (
            [
            '/users/edit-user-helper.php' => ['userId' => base64_encode('u-other'), 'loginId' => 'other'],
            '/users/add-user-helper.php' => ['loginId' => 'new', 'password' => 'Password1!'],
            ] as $page => $fields
        ) {
            try {
                self::drive($page, $fields + $post);
                self::fail("$page took a damaged list.");
            } catch (SystemException $e) {
                self::assertSame(400, $e->getCode());
            }
        }

        self::assertSame([21], self::mappedFacilities('u-other'));
        self::assertSame('Other User', self::user('user_id = ?', ['u-other'])['user_name']);
        $added = LegacyAppHarness::db()->rawQueryOne("SELECT user_id FROM user_details WHERE login_id = 'new'");
        self::assertNull($added);
    }

    #[RunInSeparateProcess]
    public function testEditingALabUserSavesTheChosenLab(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET testing_lab_id = NULL WHERE user_id = 'u-lab'");

        self::editUser('u-lab', 3, '11');

        self::assertSame(11, self::labOf('u-lab'));
    }

    #[RunInSeparateProcess]
    public function testEditingALabUserIntoAClinicSavesNoLab(): void
    {
        self::editUser('u-lab', 3, '21');

        self::assertNull(self::labOf('u-lab'));
    }

    #[RunInSeparateProcess]
    public function testEditingACollectionSiteUserSavesNoLab(): void
    {
        self::editUser('u-lab', 2, '11');

        self::assertNull(self::labOf('u-lab'));
    }

    /**
     * A cloud-LIS lab operator in lab 11 edits a user of lab 11. The check reads
     * the edited user's lab, not the first user's, which is in lab 10.
     */
    #[RunInSeparateProcess]
    public function testALabOperatorCanEditAUserOfTheirOwnLab(): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u-lab',
            'loginId' => 'lab',
            'roleId' => 3,
            'accessType' => 'testing-lab',
            'labId' => 11,
            'privileges' => ['/users/edit-user.php' => true],
        ]);

        self::editUser('u-other', 3, '10', 'Renamed Other');

        self::assertSame('Renamed Other', self::user('user_id = ?', ['u-other'])['user_name']);
        self::assertSame(11, self::labOf('u-other'));
    }

    /**
     * Opens the edit page of $userId as a cloud-LIS lab operator in lab 11, and
     * returns what the page shows, or "redirect:<url>" when it sends the
     * operator elsewhere.
     */
    private static function openEditPageAsLabOperator(string $userId): string
    {
        LegacyAppHarness::withSession([
            'userId' => 'u-lab',
            'loginId' => 'lab',
            'roleId' => 3,
            'accessType' => 'testing-lab',
            'labId' => 11,
            'privileges' => ['/users/edit-user.php' => true],
            // The menu is built from the configured modules, and none are configured.
            'menuItems' => [],
            'landingPage' => '/dashboard/index.php',
        ]);
        $request = LegacyAppHarness::withPost([], '/users/edit-user.php')
            ->withQueryParams(['id' => base64_encode($userId)]);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        // The footer includes this script, which the test's web root lacks.
        MiscUtility::makeDirectory(WEB_ROOT . '/assets/js');
        if (!is_file(WEB_ROOT . '/assets/js/main.js.php')) {
            file_put_contents(WEB_ROOT . '/assets/js/main.js.php', '');
        }
        ob_start();
        try {
            $response = $handler->handle($request);
        } catch (Throwable $e) {
            ob_end_clean();
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return 'redirect:' . $cause->getUrl();
                }
            }
            throw $e;
        }
        return ob_get_clean() . $response->getBody();
    }

    /**
     * A cloud-LIS lab operator in lab 11 opens the edit page of a user of lab 11.
     * The page shows that user, not the first user, who is in lab 10.
     */
    #[RunInSeparateProcess]
    public function testALabOperatorSeesAUserOfTheirOwnLabOnTheEditPage(): void
    {
        $page = self::openEditPageAsLabOperator('u-other');

        self::assertMatchesRegularExpression('/id="originalLoginId"\s+value="other"/', $page);
    }

    /**
     * A cloud-LIS lab operator in lab 11 opens the edit page of the Admin, who is
     * in lab 10. The page sends the operator back to the user list and shows
     * nothing of the Admin, such as the login ID.
     */
    #[RunInSeparateProcess]
    public function testALabOperatorIsSentBackFromAnotherLabsUsersEditPage(): void
    {
        self::assertSame('redirect:users.php', self::openEditPageAsLabOperator('u-admin'));
        self::assertSame('You are not allowed to edit this user.', $_SESSION['alertMsg'] ?? null);
    }

    private static function saveIntegrationAccount(string $posted): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-other'), 'userName' => 'Saved User', 'loginId' => 'other',
            'role' => '3', 'testingLabId' => '11', 'integrationAccount' => $posted,
        ]);
        self::assertSame('Saved User', self::user('user_id = ?', ['u-other'])['user_name'], 'The save went through');
    }

    /** @return array<string, string> login ID => setting */
    private static function integrationAccounts(): array
    {
        return array_column(LegacyAppHarness::db()->rawQuery(
            'SELECT login_id, api_integration_account FROM user_details ORDER BY login_id'
        ), 'api_integration_account', 'login_id');
    }

    #[RunInSeparateProcess]
    public function testEditingAUserSavesYesForAnIntegrationAccount(): void
    {
        self::saveIntegrationAccount('yes');

        self::assertSame(['admin' => 'no', 'lab' => 'no', 'other' => 'yes'], self::integrationAccounts());
        $log = LegacyAppHarness::db()->rawQuery('SELECT * FROM activity_log');
        self::assertStringContainsString('Integration account', (string) json_encode($log));
    }

    #[RunInSeparateProcess]
    public function testEditingAUserSavesNoForAnIntegrationAccount(): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET api_integration_account = 'yes'");

        self::saveIntegrationAccount('no');

        self::assertSame(['admin' => 'yes', 'lab' => 'yes', 'other' => 'no'], self::integrationAccounts());
    }

    /** An integration account sees every lab, so a lab's own operator cannot make one. */
    #[RunInSeparateProcess]
    public function testALabOperatorCannotMakeAnIntegrationAccount(): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u-lab', 'loginId' => 'lab', 'roleId' => 3, 'accessType' => 'testing-lab', 'labId' => 11,
            'privileges' => ['/users/edit-user.php' => true],
        ]);

        self::saveIntegrationAccount('yes');

        self::assertSame('no', self::integrationAccounts()['other']);
        self::assertStringNotContainsString('integrationAccount', self::openEditPageAsLabOperator('u-other'));
    }

    /** Such an account reads every lab, so its token must not reach the operator of one, even its own lab's. */
    #[RunInSeparateProcess]
    public function testALabOperatorCannotOpenOrSaveAnIntegrationAccountOfTheirLab(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET api_integration_account = 'yes', api_token = 'emr-token' WHERE user_id = 'u-other'"
        );

        self::assertSame('redirect:users.php', self::openEditPageAsLabOperator('u-other'));

        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-other'), 'userName' => 'Taken', 'loginId' => 'other', 'role' => '3',
            'testingLabId' => '11', 'authToken' => 'my-token',
        ]);
        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT user_name, api_token FROM user_details WHERE user_id = 'u-other'"
        );
        self::assertSame(['user_name' => 'Other User', 'api_token' => 'emr-token'], $row);
    }

    /** Between a code update and its migration there is no column to save. */
    #[RunInSeparateProcess]
    public function testAUserIsStillSavedBeforeTheMigration(): void
    {
        LegacyAppHarness::db()->rawQuery('ALTER TABLE user_details DROP COLUMN api_integration_account');

        self::saveIntegrationAccount('yes');
    }

    #[RunInSeparateProcess]
    public function testAddingAUserSavesTheIntegrationAccountSetting(): void
    {
        self::drive('/users/add-user-helper.php', [
            'userName' => 'New User', 'loginId' => 'new', 'role' => '2', 'password' => 'Password1!',
            'integrationAccount' => 'yes',
        ]);

        self::assertSame('yes', self::integrationAccounts()['new']);
    }

    #[RunInSeparateProcess]
    public function testAddingALabUserSavesTheChosenLab(): void
    {
        self::addUser(3, '11');

        self::assertSame(11, self::newUsersLab());
    }

    /** A blank email is saved as no email, as the edit page saves it. */
    #[RunInSeparateProcess]
    public function testAddingAUserWithABlankEmailSavesNoEmail(): void
    {
        self::addUser(3, '11');

        self::assertNull(LegacyAppHarness::db()->rawQueryOne(
            "SELECT email FROM user_details WHERE login_id = 'new'"
        )['email']);
    }

    #[RunInSeparateProcess]
    public function testAddingALabUserInAClinicSavesNoLab(): void
    {
        self::addUser(3, '21');

        self::assertNull(self::newUsersLab());
    }

    #[RunInSeparateProcess]
    public function testAddingACollectionSiteUserSavesNoLab(): void
    {
        self::addUser(2, '11');

        self::assertNull(self::newUsersLab());
    }
}
