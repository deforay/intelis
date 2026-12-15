<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * Sign-in finds a user by login ID alone and user_details has no unique key on
 * login_id, so the add-user and edit-user saves must refuse a login ID that
 * another user already holds, in any lab.
 *
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class UserLoginIdUniquenessTest extends TestCase
{
    private const DATABASE = 'intelis_user_login_id_test';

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
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', VAR_PATH . DIRECTORY_SEPARATOR . 'uploads-' . getmypid());
        }
        require_once ROOT_PATH . '/app/system/version.php';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config',
            'resources', 'privileges', 'roles', 'roles_privileges_map', 'user_details',
            'facility_details', 'user_facility_map', 'activity_log',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        // An STS, so users keep the lab they are given and labs differ
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        foreach ([[1, 'Admin', 'AD'], [3, 'Lab Technician', 'LABTECH']] as [$id, $name, $code]) {
            $db->insert('roles', [
                'role_id' => $id, 'role_name' => $name, 'role_code' => $code, 'status' => 'active',
                'access_type' => 'testing-lab',
            ]);
        }
        $db->insert('facility_details', ['facility_id' => 10, 'facility_name' => 'Lab Ten', 'facility_type' => 2]);
        $db->insert('facility_details', ['facility_id' => 11, 'facility_name' => 'Lab Eleven', 'facility_type' => 2]);
        // u-mixed was saved before login IDs were lowercased; u-dup-1 and
        // u-dup-2 already share a login ID, as older instances can.
        $users = [
            'u-admin' => ['admin', 1, 10],
            'u-lab' => ['lab', 3, 10],
            'u-other' => ['other', 3, 11],
            'u-mixed' => ['Mixed', 3, 11],
            'u-dup-1' => ['dup', 3, 10],
            'u-dup-2' => ['dup', 3, 11],
        ];
        foreach ($users as $userId => [$login, $roleId, $labId]) {
            $db->insert('user_details', [
                'user_id' => $userId,
                'user_name' => "Name of $userId",
                'login_id' => $login,
                'role_id' => $roleId,
                'status' => 'active',
                'force_password_reset' => 0,
                'testing_lab_id' => $labId,
            ]);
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
        unset($_SESSION['alertMsg']);
        $request = LegacyAppHarness::withPost($post + [
            'status' => 'active',
            'email' => '',
            'phoneNo' => '',
            'appAccessable' => 'no',
            'role' => '3',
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

    private static function addUser(string $loginId, string $labId = '11', string $role = '3'): void
    {
        self::drive('/users/add-user-helper.php', [
            'userName' => 'New User',
            'loginId' => $loginId,
            'password' => 'Password1!',
            'testingLabId' => $labId,
            'role' => $role,
        ]);
    }

    /** A cloud-LIS lab operator of lab 11, who may not assign Admin or edit lab 10's users. */
    private static function signInAsLabOperator(): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'u-other',
            'loginId' => 'other',
            'roleId' => 3,
            'accessType' => 'testing-lab',
            'labId' => 11,
            'privileges' => ['/users/add-user.php' => true, '/users/edit-user.php' => true],
        ]);
    }

    private static function editUser(string $userId, string $loginId): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode($userId),
            'userName' => 'Saved User',
            'loginId' => $loginId,
            'testingLabId' => '10',
        ]);
    }

    private static function loginOf(string $userId): string
    {
        return (string) LegacyAppHarness::db()->rawQueryValue(
            'SELECT login_id FROM user_details WHERE user_id = ? LIMIT 1',
            [$userId]
        );
    }

    private static function nameOf(string $userId): string
    {
        return (string) LegacyAppHarness::db()->rawQueryValue(
            'SELECT user_name FROM user_details WHERE user_id = ? LIMIT 1',
            [$userId]
        );
    }

    private static function holders(string $loginId): int
    {
        return (int) LegacyAppHarness::db()->rawQueryValue(
            'SELECT COUNT(*) FROM user_details WHERE login_id = ? LIMIT 1',
            [$loginId]
        );
    }

    private static function newUserCount(): int
    {
        return (int) LegacyAppHarness::db()->rawQueryValue(
            "SELECT COUNT(*) FROM user_details WHERE user_name = 'New User' LIMIT 1"
        );
    }

    #[RunInSeparateProcess]
    public function testAddingAUserWithAFreeLoginIdSavesThem(): void
    {
        self::addUser('fresh');

        self::assertSame(1, self::newUserCount(), (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertSame(1, self::holders('fresh'));
    }

    #[RunInSeparateProcess]
    public function testAddingAUserWithALoginIdHeldInAnotherLabIsRefused(): void
    {
        // u-lab is in lab 10; the new user would be in lab 11
        self::addUser('lab', '11');

        self::assertSame(0, self::newUserCount());
        self::assertSame(1, self::holders('lab'));
        self::assertSame('This login ID is already in use. Enter a different login ID.', $_SESSION['alertMsg'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testAddingAUserWithALoginIdThatDiffersOnlyInCaseIsRefused(): void
    {
        self::addUser('mixed');

        self::assertSame(0, self::newUserCount());
    }

    #[RunInSeparateProcess]
    public function testEditingAUserToAnotherUsersLoginIdIsRefused(): void
    {
        self::editUser('u-lab', 'other');

        self::assertSame('lab', self::loginOf('u-lab'));
        self::assertSame('Name of u-lab', self::nameOf('u-lab'));
        self::assertSame('This login ID is already in use. Enter a different login ID.', $_SESSION['alertMsg'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testEditingAUserWhoKeepsTheirLoginIdSavesThem(): void
    {
        self::editUser('u-lab', 'lab');

        self::assertSame('Saved User', self::nameOf('u-lab'), (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertSame('lab', self::loginOf('u-lab'));
    }

    #[RunInSeparateProcess]
    public function testEditingAUserToAFreeLoginIdSavesIt(): void
    {
        self::editUser('u-lab', 'renamed');

        self::assertSame('renamed', self::loginOf('u-lab'), (string) ($_SESSION['alertMsg'] ?? ''));
    }

    /**
     * The user is read for this save, not from a copy kept from before the
     * last one: changed and changed back within seconds, the second change is
     * saved too.
     */
    #[RunInSeparateProcess]
    public function testALoginIdChangedAndChangedBackIsSavedBothTimes(): void
    {
        // Read while the login ID is still "lab", as pages do, which keeps a copy.
        self::assertSame('lab', ContainerRegistry::get(UsersService::class)->getUserByID('u-lab')['login_id']);
        // An earlier save changed it, seconds ago.
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET login_id = 'renamed' WHERE user_id = 'u-lab'");

        self::editUser('u-lab', 'lab');

        self::assertSame('lab', self::loginOf('u-lab'), (string) ($_SESSION['alertMsg'] ?? ''));
    }

    #[RunInSeparateProcess]
    public function testAUserWhoAlreadySharesALoginIdCanStillBeEdited(): void
    {
        self::editUser('u-dup-1', 'dup');

        self::assertSame('Saved User', self::nameOf('u-dup-1'), (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertSame('Name of u-dup-2', self::nameOf('u-dup-2'));
    }

    #[RunInSeparateProcess]
    public function testTheCheckLeavesOutOnlyTheUserBeingEdited(): void
    {
        $users = ContainerRegistry::get(UsersService::class);

        self::assertTrue($users->isLoginIdTaken('lab'));
        self::assertTrue($users->isLoginIdTaken(' LAB '));
        self::assertFalse($users->isLoginIdTaken('lab', 'u-lab'));
        self::assertTrue($users->isLoginIdTaken('lab', 'u-other'));
        self::assertTrue($users->isLoginIdTaken('dup', 'u-dup-1'));
        self::assertFalse($users->isLoginIdTaken('nobody'));
        self::assertFalse($users->isLoginIdTaken('  '));
    }

    #[RunInSeparateProcess]
    public function testALoginIdLongerThanTheColumnIsRefused(): void
    {
        // Non-strict MySQL would cut it to 255 characters and save a duplicate
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'u-long', 'user_name' => 'Long', 'login_id' => str_repeat('a', 255),
            'role_id' => 3, 'status' => 'active', 'force_password_reset' => 0,
        ]);

        self::addUser(str_repeat('a', 256));
        self::assertSame(0, self::newUserCount());
        self::assertSame('Login ID can be at most 255 characters long.', $_SESSION['alertMsg'] ?? null);

        self::editUser('u-lab', str_repeat('b', 256));
        self::assertSame('lab', self::loginOf('u-lab'));
        self::assertSame('Login ID can be at most 255 characters long.', $_SESSION['alertMsg'] ?? null);
    }

    /** A refused add must not tell a lab operator whether a login ID exists. */
    #[RunInSeparateProcess]
    public function testALabOperatorRefusedARoleIsNotToldTheLoginIdIsTaken(): void
    {
        self::signInAsLabOperator();

        self::addUser('lab', '11', '1');

        self::assertSame(0, self::newUserCount());
        self::assertSame('You are not allowed to assign this role.', $_SESSION['alertMsg'] ?? null);
    }

    /** @return array<string, array{string}> */
    public static function guessesAtAnotherLabsLoginId(): array
    {
        return ['the right one' => ['old lab'], 'a wrong one' => ['wrong guess']];
    }

    /**
     * A lab operator who sends another lab's user is refused before the login
     * ID is compared with that user's: an older login ID that breaks today's
     * rule would otherwise tell a right guess from a wrong one.
     */
    #[RunInSeparateProcess]
    #[DataProvider('guessesAtAnotherLabsLoginId')]
    public function testALabOperatorSendingAnotherLabsUserLearnsNothingOfItsLoginId(string $guess): void
    {
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => 'u-legacy', 'user_name' => 'Legacy', 'login_id' => 'old lab', 'role_id' => 3,
            'status' => 'active', 'force_password_reset' => 0, 'testing_lab_id' => 10,
        ]);
        self::signInAsLabOperator();

        self::editUser('u-legacy', $guess);

        self::assertSame('old lab', self::loginOf('u-legacy'));
        self::assertSame('You are not allowed to edit this user.', $_SESSION['alertMsg'] ?? null);
    }

    /** A refused edit must not tell a lab operator whether a login ID exists. */
    #[RunInSeparateProcess]
    public function testALabOperatorRefusedAnotherLabsUserIsNotToldTheLoginIdIsTaken(): void
    {
        self::signInAsLabOperator();

        self::editUser('u-lab', 'admin');

        self::assertSame('lab', self::loginOf('u-lab'));
        self::assertSame('You are not allowed to edit this user.', $_SESSION['alertMsg'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testALabOperatorAddingAUserWithATakenLoginIdIsRefused(): void
    {
        self::signInAsLabOperator();

        self::addUser('lab', '11');

        self::assertSame(0, self::newUserCount());
        self::assertSame('This login ID is already in use. Enter a different login ID.', $_SESSION['alertMsg'] ?? null);
    }

    /** A second connection, as another save would hold, that takes the login ID lock. */
    private static function holdTheLockElsewhere(): \mysqli
    {
        $other = new \mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            TestRun::database(self::DATABASE),
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $taken = $other->query("SELECT GET_LOCK(CONCAT('intelis-login-id:', CRC32(DATABASE())), 0)")->fetch_row()[0];
        self::assertSame(1, (int) $taken);
        return $other;
    }

    #[RunInSeparateProcess]
    public function testASaveThatCannotGetTheLockIsRefused(): void
    {
        $other = self::holdTheLockElsewhere();

        self::addUser('fresh');
        self::assertSame(0, self::newUserCount());
        self::assertSame('Another user is being saved. Try again in a moment.', $_SESSION['alertMsg'] ?? null);

        self::editUser('u-lab', 'renamed');
        self::assertSame('lab', self::loginOf('u-lab'));
        self::assertSame('Another user is being saved. Try again in a moment.', $_SESSION['alertMsg'] ?? null);

        $other->close();
    }

    #[RunInSeparateProcess]
    public function testASavedUserReleasesTheLock(): void
    {
        self::addUser('fresh');
        self::editUser('u-lab', 'renamed');

        self::assertSame(1, self::newUserCount(), (string) ($_SESSION['alertMsg'] ?? ''));
        self::assertSame('renamed', self::loginOf('u-lab'));
        // The test's own connection is still open, so a lock left held would show
        self::holdTheLockElsewhere()->close();
    }

    /** A refused edit must not have deleted the signature it was asked to remove. */
    #[RunInSeparateProcess]
    public function testARefusedEditKeepsTheUsersSignature(): void
    {
        $folder = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature';
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        $signature = $folder . DIRECTORY_SEPARATOR . 'usign-u-lab.png';
        file_put_contents($signature, 'signature');

        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-lab'),
            'userName' => 'Saved User',
            'loginId' => 'other',
            'testingLabId' => '10',
            'removedSignatureImage' => 'usign-u-lab.png',
        ]);

        self::assertSame('This login ID is already in use. Enter a different login ID.', $_SESSION['alertMsg'] ?? null);
        self::assertFileExists($signature);
        unlink($signature);
    }
}
