<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * Saving a user on the edit page ends their token before only when the token
 * changes. The form sends the current token back on every save, and ending the
 * one before then would cut off phones still on it whenever someone edited a name.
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
        foreach ([[1, 'Admin', 'AD'], [3, 'Lab Technician', 'LABTECH']] as [$id, $name, $code]) {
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
}
