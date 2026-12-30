<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Middlewares\App\AppAuthMiddleware;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * Saving a user on the edit page ends their token before only when the token
 * changes. The form sends the current token back on every save, and ending the
 * one before then would cut off phones still on it whenever someone edited a name.
 *
 * A user saved as Inactive is left with no token and no password, whatever else
 * was posted, here and on the system-admin reset password page.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class EditUserPreviousTokenTest extends TestCase
{
    private const DATABASE = 'intelis_edit_user_previous_token_test';

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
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
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $roles = [[1, 'Admin', 'AD'], [3, 'Lab Technician', 'LABTECH'], [5, 'API User', 'API']];
        foreach ($roles as [$id, $name, $code]) {
            $db->insert('roles', [
                'role_id' => $id, 'role_name' => $name, 'role_code' => $code, 'status' => 'active',
                'access_type' => 'testing-lab',
            ]);
        }
        $db->insert('facility_details', ['facility_id' => 10, 'facility_name' => 'Lab Ten', 'facility_type' => 2]);
        $db->insert('user_details', [
            'user_id' => 'u-admin', 'user_name' => 'Admin', 'login_id' => 'admin', 'role_id' => 1,
            'status' => 'active', 'force_password_reset' => 0, 'testing_lab_id' => 10,
        ]);
        // Renewed: phones may still be on the token before.
        $db->insert('user_details', [
            'user_id' => 'u-phone', 'user_name' => 'Phone User', 'login_id' => 'phone', 'role_id' => 3,
            'status' => 'active', 'force_password_reset' => 0, 'testing_lab_id' => 10,
            'api_token' => 'current-token', 'api_token_generated_datetime' => '2026-12-01 00:00:00',
            'api_token_previous' => 'token-before', 'api_token_previous_until' => '2026-12-24 09:00:00',
        ]);
        LegacyAppHarness::withSession(['userId' => 'u-admin', 'loginId' => 'admin', 'roleId' => 1]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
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
            'appAccessable' => 'yes',
            'role' => '3',
            'userName' => 'Phone User',
            'loginId' => 'phone',
            'testingLabId' => '10',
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

    /** @return array<string, mixed> */
    private static function stored(): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            "SELECT api_token, api_token_previous, api_token_previous_until, api_token_generated_datetime, user_name
               FROM user_details WHERE user_id = 'u-phone'"
        );
    }

    /** @return array<string, mixed> */
    private static function credentials(string $loginId): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT status, password, force_password_reset, api_token, api_token_generated_datetime, api_token_previous
               FROM user_details WHERE login_id = ?',
            [$loginId]
        );
        self::assertNotEmpty($row, "User $loginId was saved: " . ($_SESSION['alertMsg'] ?? ''));

        return $row;
    }

    #[RunInSeparateProcess]
    public function testASaveWithTheSameTokenKeepsTheOneBefore(): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'authToken' => 'current-token', 'userName' => 'Renamed',
        ]);

        $row = self::stored();
        self::assertSame('Renamed', $row['user_name'], 'The save went through');
        self::assertSame('current-token', $row['api_token']);
        self::assertSame('token-before', $row['api_token_previous']);
        self::assertSame('2026-12-24 09:00:00', $row['api_token_previous_until']);
        self::assertSame('2026-12-01 00:00:00', $row['api_token_generated_datetime'], 'Not a new token');
    }

    #[RunInSeparateProcess]
    public function testAFormOpenedBeforeARenewalKeepsTheNewToken(): void
    {
        // The form showed the token before; a phone has the current one since.
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'authToken' => 'token-before', 'userName' => 'Renamed',
        ]);

        $row = self::stored();
        self::assertSame('Renamed', $row['user_name'], 'The save went through');
        self::assertSame('current-token', $row['api_token']);
        self::assertSame('token-before', $row['api_token_previous']);
        self::assertSame('2026-12-24 09:00:00', $row['api_token_previous_until']);
    }

    #[RunInSeparateProcess]
    public function testANewTokenEndsTheOneBefore(): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'authToken' => 'typed-token',
        ]);

        $row = self::stored();
        self::assertSame('typed-token', $row['api_token']);
        self::assertNull($row['api_token_previous']);
        self::assertNull($row['api_token_previous_until']);
    }

    #[RunInSeparateProcess]
    public function testSwitchingTheUserOffEndsTheOneBefore(): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'status' => 'inactive', 'appAccessable' => 'no',
        ]);

        $row = self::stored();
        self::assertNull($row['api_token']);
        self::assertNull($row['api_token_previous']);
        self::assertNull($row['api_token_previous_until']);
    }

    #[RunInSeparateProcess]
    public function testAnInactiveUserWithAppAccessGetsNoToken(): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'status' => 'inactive', 'authToken' => 'current-token',
        ]);

        $row = self::credentials('phone');
        self::assertSame('inactive', $row['status'], 'The save went through');
        self::assertNull($row['api_token']);
        self::assertNull($row['api_token_generated_datetime']);
        self::assertNull($row['api_token_previous']);
    }

    #[RunInSeparateProcess]
    public function testAPasswordTypedForAnInactiveUserIsNotSaved(): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'status' => 'inactive', 'password' => 'Password1!',
        ]);

        $row = self::credentials('phone');
        self::assertSame('inactive', $row['status'], 'The save went through');
        self::assertNull($row['password']);
        self::assertSame(0, (int) $row['force_password_reset']);
    }

    /** A status the form never sends would be saved without the token being cleared. */
    #[RunInSeparateProcess]
    #[TestWith(['Inactive'])]
    #[TestWith(['disabled'])]
    #[TestWith([''])]
    public function testAStatusTheFormDoesNotOfferIsRefused(string $status): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'status' => $status, 'authToken' => 'typed-token',
            'userName' => 'Renamed',
        ]);

        self::assertSame('Select the status', $_SESSION['alertMsg'] ?? null);
        self::assertSame('active', self::credentials('phone')['status']);
        self::assertSame('Phone User', self::stored()['user_name'], 'Nothing was saved');
        self::assertSame('current-token', self::stored()['api_token']);
    }

    #[RunInSeparateProcess]
    public function testAnActiveUserStillGetsATokenAndThePasswordTyped(): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'password' => 'Password1!',
        ]);

        $row = self::credentials('phone');
        self::assertNotEmpty($row['api_token']);
        self::assertNotSame('current-token', $row['api_token'], 'No token posted, so a new one');
        self::assertTrue(password_verify('Password1!', (string) $row['password']));
        self::assertSame(1, (int) $row['force_password_reset']);
    }

    #[RunInSeparateProcess]
    public function testAddingAUserPostedAsInactiveGivesNoToken(): void
    {
        self::drive('/users/add-user-helper.php', [
            'userName' => 'New User', 'loginId' => 'new', 'password' => 'Password1!', 'status' => 'inactive',
        ]);

        $row = self::credentials('new');
        self::assertNull($row['api_token']);
        self::assertNull($row['api_token_generated_datetime']);
        self::assertNull($row['password']);
    }

    #[RunInSeparateProcess]
    public function testAddingAnActiveUserWithAppAccessGivesAToken(): void
    {
        self::drive('/users/add-user-helper.php', [
            'userName' => 'New User', 'loginId' => 'new', 'password' => 'Password1!',
        ]);

        self::assertNotEmpty(self::credentials('new')['api_token']);
    }

    #[RunInSeparateProcess]
    public function testTurningAppAccessOffEndsBothTokens(): void
    {
        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'authToken' => 'current-token', 'appAccessable' => 'no',
        ]);

        $row = self::credentials('phone');
        self::assertSame('active', $row['status']);
        self::assertNull($row['api_token']);
        self::assertNull($row['api_token_generated_datetime']);
        self::assertNull($row['api_token_previous']);
    }

    /** Another system calls the API with its token, without the mobile app. */
    #[RunInSeparateProcess]
    #[TestWith([['role' => '5']])]
    #[TestWith([['integrationAccount' => 'yes']])]
    public function testAnAccountOfAnotherSystemKeepsItsTokenWithoutAppAccess(array $post): void
    {
        self::drive('/users/edit-user-helper.php', $post + [
            'userId' => base64_encode('u-phone'), 'authToken' => 'current-token', 'appAccessable' => 'no',
        ]);

        self::assertSame('current-token', self::stored()['api_token']);
        self::assertSame('token-before', self::stored()['api_token_previous']);
    }

    /** Rows made inactive by an older version can still hold a token. */
    #[RunInSeparateProcess]
    #[TestWith(['3', 'yes', 'current-token'])]
    #[TestWith(['3', 'yes', 'token-before'])]
    #[TestWith(['5', 'no', 'current-token'])]
    #[TestWith(['5', 'no', ''])]
    public function testMakingAUserActiveAgainGivesANewToken(string $role, string $appAccess, string $posted): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET status = 'inactive' WHERE user_id = 'u-phone'");

        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'authToken' => $posted,
            'role' => $role, 'appAccessable' => $appAccess,
        ]);

        $row = self::credentials('phone');
        self::assertSame('active', $row['status']);
        self::assertNotEmpty($row['api_token']);
        self::assertNotContains($row['api_token'], ['current-token', 'token-before']);
        self::assertNull($row['api_token_previous']);
    }

    /** Only a password typed with the save works once the user is active again. */
    #[RunInSeparateProcess]
    #[TestWith(['inactive', '', null])]
    #[TestWith(['inactive', 'Password1!', 'Password1!'])]
    #[TestWith(['active', '', 'Old-pass1'])]
    public function testMakingAUserActiveAgainDropsTheOldPassword(string $before, string $typed, ?string $works): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET status = ?, password = ? WHERE user_id = 'u-phone'",
            [$before, password_hash('Old-pass1', PASSWORD_BCRYPT)]
        );

        self::drive('/users/edit-user-helper.php', [
            'userId' => base64_encode('u-phone'), 'authToken' => 'current-token', 'password' => $typed,
        ]);

        $row = self::credentials('phone');
        self::assertSame('active', $row['status']);
        if ($works === null) {
            self::assertNull($row['password']);
        } else {
            self::assertTrue(password_verify($works, (string) $row['password']));
        }
    }

    #[RunInSeparateProcess]
    #[TestWith(['usign-other.png', true])]
    #[TestWith(['usign-phone.png', false])]
    public function testOnlyTheEditedUsersOwnSignatureIsRemoved(string $posted, bool $kept): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET user_signature = 'usign-phone.png' WHERE user_id = 'u-phone'"
        );
        $folder = UPLOAD_PATH . DIRECTORY_SEPARATOR . 'users-signature' . DIRECTORY_SEPARATOR;
        if (!is_dir($folder)) {
            mkdir($folder, 0777, true);
        }
        $files = [$folder . 'usign-other.png', $folder . 'usign-phone.png'];
        array_map(static fn(string $file) => file_put_contents($file, 'x'), $files);

        try {
            self::drive('/users/edit-user-helper.php', [
                'userId' => base64_encode('u-phone'), 'authToken' => 'current-token',
                'removedSignatureImage' => $posted,
            ]);
            clearstatcache();
            self::assertFileExists($files[0], "Another user's signature stays");
            self::assertSame($kept, file_exists($files[1]));
            self::assertSame($kept ? 'usign-phone.png' : null, LegacyAppHarness::db()->rawQueryOne(
                "SELECT user_signature FROM user_details WHERE user_id = 'u-phone'"
            )['user_signature']);
        } finally {
            array_map(static fn(string $file) => is_file($file) && unlink($file), $files);
        }
    }

    private static function resetPassword(string $status): void
    {
        LegacyAppHarness::withSession(['_systemAdmin' => ['userId' => 1]]);
        self::drive('/system-admin/reset-password/reset-password-process.php', [
            'userId' => base64_encode('u-phone'), 'password' => 'Password1!', 'status' => $status,
        ]);
    }

    #[RunInSeparateProcess]
    public function testTheSystemAdminPageLeavesAnInactiveUserNoCredentials(): void
    {
        self::resetPassword('inactive');

        $row = self::credentials('phone');
        self::assertSame('inactive', $row['status']);
        self::assertNull($row['password']);
        self::assertNull($row['api_token']);
        self::assertNull($row['api_token_previous']);
    }

    #[RunInSeparateProcess]
    public function testTheSystemAdminPageRefusesAStatusItDoesNotOffer(): void
    {
        self::resetPassword('Inactive');

        $row = self::credentials('phone');
        self::assertSame('active', $row['status']);
        self::assertNull($row['password'], 'Nothing was saved');
    }

    #[RunInSeparateProcess]
    #[TestWith(['active', 'current-token'])]
    #[TestWith(['inactive', null])]
    public function testTheSystemAdminPageKeepsOnlyAnActiveUsersToken(string $before, ?string $token): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET status = ? WHERE user_id = 'u-phone'", [$before]);

        self::resetPassword('active');

        $row = self::credentials('phone');
        self::assertSame('active', $row['status']);
        self::assertTrue(password_verify('Password1!', (string) $row['password']));
        self::assertSame($token, $row['api_token']);
    }

    /** The status is read from the database for a session that is already open. */
    #[RunInSeparateProcess]
    #[TestWith(["UPDATE user_details SET user_name = 'Renamed' WHERE user_id = 'u-phone'", 200])]
    #[TestWith(["UPDATE user_details SET status = 'inactive' WHERE user_id = 'u-phone'", 401])]
    #[TestWith(["DELETE FROM user_details WHERE user_id = 'u-phone'", 401])]
    public function testAnOpenSessionEndsOnceItsUserIsNotActive(string $change, int $status): void
    {
        LegacyAppHarness::db()->rawQuery($change);
        $_SESSION = ['userId' => 'u-phone', 'last_activity' => time(), '_session_regenerated' => time()];
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return new Response(200);
            }
        };
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/vl/requests/vl-requests.php')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');

        self::assertSame($status, (new AppAuthMiddleware(cli: false))->process($request, $handler)->getStatusCode());
    }
}
