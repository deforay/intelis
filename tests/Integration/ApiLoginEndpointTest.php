<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * /api/v1.1/user/login.php has three outcomes and the app shows the message of
 * each: status 1 with a token, status 2 for a rejected credential, and status
 * 'failed' with a reason for anything the server could not act on. The last
 * one is the point: a broken table used to read as a wrong password.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiLoginEndpointTest extends TestCase
{
    private const DATABASE = 'intelis_api_login_test';

    private const WRONG_PASSWORD_MESSAGE = 'Login failed. Please contact system administrator.';
    private const REFUSAL_KEYS = ['status', 'message', 'timestamp', 'transactionId'];

    // Parents before children: roles_privileges_map references privileges and roles.
    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config', 'track_api_requests',
        'resources', 'privileges', 'roles', 'roles_privileges_map', 'user_details',
        'user_login_history', 'activity_log', 'app_devices',
    ];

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
        require_once ROOT_PATH . '/app/system/version.php';

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_config', [
            'display_name' => 'Instance type',
            'name' => 'sc_user_type',
            'value' => 'vlsm',
        ]);
        $db->insert('roles', [
            'role_id' => 1,
            'role_name' => 'Lab',
            'role_code' => 'lab',
            'access_type' => 'testing-lab',
        ]);
        $db->insert('user_details', [
            'user_id' => 'user-1',
            'user_name' => 'Lab User',
            'login_id' => 'labuser',
            'password' => ContainerRegistry::get(UsersService::class)
                ->passwordHash('right-password'),
            'status' => 'active',
            'role_id' => 1,
            'app_access' => 'yes',
            'api_token' => 'existing-token',
        ]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * @param array<string, mixed>|string $body
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function login(array|string $body, array $headers = []): array
    {
        $path = '/api/v1.1/user/login.php';
        $_SERVER['HTTP_HOST'] = 'tests.local';
        $_SERVER['REQUEST_URI'] = $path;
        $json = is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR);

        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', $path)
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream($json));
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return json_decode((string) $handler->handle($request)->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    #[RunInSeparateProcess]
    public function testRightCredentialsAnswerStatusOneWithTheToken(): void
    {
        $payload = $this->login(['userName' => 'labuser', 'password' => 'right-password']);

        self::assertSame(1, $payload['status']);
        self::assertSame('existing-token', $payload['data']['api_token']);
        self::assertSame('labuser', $payload['data']['user']['login_id']);
        self::assertArrayNotHasKey('password', $payload['data']['user']);
    }

    /** The Tablets page also shows a tablet whose app gets no further than the sign-in. */
    #[RunInSeparateProcess]
    public function testASignInNotesTheTablet(): void
    {
        $this->login(
            ['userName' => 'labuser', 'password' => 'right-password'],
            ['deviceId' => 'the-tablet', 'appVersion' => '2.1.3']
        );

        $tablets = LegacyAppHarness::db()->rawQuery('SELECT app_version, last_user_id FROM app_devices');
        self::assertSame([['app_version' => '2.1.3', 'last_user_id' => 'user-1']], $tablets);
    }

    private static function blockTheTablet(): void
    {
        LegacyAppHarness::db()->insert('app_devices', [
            'device_id' => 'the-tablet', 'blocked_datetime' => '2026-12-01 10:00:00', 'last_user_id' => 'user-9',
            'first_seen_datetime' => '2026-11-01 10:00:00', 'last_seen_datetime' => '2026-11-01 10:00:00',
        ]);
    }

    /** The password was right, so the attempt must not help to lock the login on other tablets. */
    #[RunInSeparateProcess]
    public function testABlockedTabletGetsNoTokenAndCountsAsNoFailedAttempt(): void
    {
        self::blockTheTablet();

        $payload = $this->login(
            ['userName' => 'labuser', 'password' => 'right-password'],
            ['deviceId' => 'the-tablet']
        );

        self::assertSame([2, true], [$payload['status'], $payload['deviceBlocked']]);
        self::assertArrayNotHasKey('data', $payload);
        $db = LegacyAppHarness::db();
        self::assertSame([], $db->rawQuery('SELECT * FROM user_login_history'));
        self::assertSame([['last_user_id' => 'user-9']], $db->rawQuery('SELECT last_user_id FROM app_devices'));
    }

    #[RunInSeparateProcess]
    public function testAWrongPasswordDoesNotShowThatTheTabletIsBlocked(): void
    {
        self::blockTheTablet();

        $payload = $this->login(['userName' => 'labuser', 'password' => 'wrong'], ['deviceId' => 'the-tablet']);

        self::assertSame(2, $payload['status']);
        self::assertArrayNotHasKey('deviceBlocked', $payload);
    }

    #[RunInSeparateProcess]
    public function testARefusedSignInNotesNoTablet(): void
    {
        $this->login(['userName' => 'labuser', 'password' => 'wrong'], ['deviceId' => 'the-tablet']);

        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT * FROM app_devices'));
    }

    #[RunInSeparateProcess]
    public function testADueTokenIsRenewedInBothPlacesTheAnswerGivesIt(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('global_config', [
            'display_name' => 'Renew API Tokens After Days', 'name' => 'api_token_renewal_days', 'value' => '30',
            'category' => 'api', 'remote_sync_needed' => 'no', 'status' => 'active',
        ]);
        $db->rawQuery(
            "UPDATE user_details SET api_token_generated_datetime = ? WHERE api_token = 'existing-token'",
            [date('Y-m-d H:i:s', time() - 40 * 86400)]
        );

        $payload = $this->login(['userName' => 'labuser', 'password' => 'right-password']);

        $stored = $db->rawQueryOne("SELECT api_token FROM user_details WHERE login_id = 'labuser'")['api_token'];
        self::assertNotSame('existing-token', $stored, 'Renewed');
        self::assertSame($stored, $payload['data']['api_token']);
        self::assertSame($stored, $payload['data']['user']['api_token']);
    }

    /**
     * A token renewal that fails does not fail the sign-in: the password was right,
     * and the user keeps the token they have.
     */
    #[RunInSeparateProcess]
    public function testASignInWorksWhenTheTokenRenewalFails(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('global_config', [
            'display_name' => 'Renew API Tokens After Days', 'name' => 'api_token_renewal_days', 'value' => '30',
            'category' => 'api', 'remote_sync_needed' => 'no', 'status' => 'active',
        ]);
        $db->rawQuery(
            "UPDATE user_details SET api_token_generated_datetime = ? WHERE api_token = 'existing-token'",
            [date('Y-m-d H:i:s', time() - 40 * 86400)]
        );
        // The renewal's write fails; nothing else about the user does.
        $db->mysqli()->query(
            "CREATE TRIGGER refuse_token_changes BEFORE UPDATE ON user_details FOR EACH ROW
             BEGIN
                 IF NOT (NEW.api_token <=> OLD.api_token) THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'token locked';
                 END IF;
             END"
        );

        $payload = $this->login(['userName' => 'labuser', 'password' => 'right-password']);

        self::assertSame(1, $payload['status'], (string) json_encode($payload));
        self::assertSame('existing-token', $payload['data']['api_token']);
        $stored = $db->rawQueryOne("SELECT api_token FROM user_details WHERE login_id = 'labuser'")['api_token'];
        self::assertSame('existing-token', $stored);
    }

    #[RunInSeparateProcess]
    public function testWrongPasswordAnswersStatusTwo(): void
    {
        $payload = $this->login(['userName' => 'labuser', 'password' => 'wrong']);

        self::assertSame(2, $payload['status']);
        self::assertArrayNotHasKey('data', $payload);
        self::assertSame(self::WRONG_PASSWORD_MESSAGE, $payload['message']);
        self::assertSame(self::REFUSAL_KEYS, array_keys($payload));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function accountsWithoutAppLogin(): array
    {
        return [
            'inactive user' => [['status' => 'inactive']],
            'app access no' => [['app_access' => 'no']],
            'app access not set' => [['app_access' => null]],
        ];
    }

    /**
     * An inactive account or one without app access must not get a token, even
     * with the right password. The answer must be the same as for a wrong
     * password, so it does not confirm the password was right.
     *
     * @param array<string, mixed> $change
     */
    #[RunInSeparateProcess]
    #[DataProvider('accountsWithoutAppLogin')]
    public function testAccountWithoutAppLoginIsRefusedLikeAWrongPassword(array $change): void
    {
        LegacyAppHarness::db()->whereEq('user_id', 'user-1')->update('user_details', $change);

        $payload = $this->login(['userName' => 'labuser', 'password' => 'right-password']);

        self::assertSame(2, $payload['status']);
        self::assertArrayNotHasKey('data', $payload);
        self::assertStringNotContainsString('existing-token', json_encode($payload, JSON_THROW_ON_ERROR));
        self::assertSame(self::WRONG_PASSWORD_MESSAGE, $payload['message']);
        self::assertSame(self::REFUSAL_KEYS, array_keys($payload), 'Same shape as a wrong password');
        $token = LegacyAppHarness::db()->rawQueryOne("SELECT api_token FROM user_details WHERE user_id = 'user-1'");
        self::assertSame('existing-token', $token['api_token'], 'No new token is issued');
    }

    #[RunInSeparateProcess]
    public function testMissingFieldIsNotReportedAsAWrongPassword(): void
    {
        $payload = $this->login(['userName' => 'labuser']);

        self::assertSame('failed', $payload['status']);
        self::assertStringContainsString('password', $payload['message']);
    }

    /** With no roles table the user query throws; that is a server fault, not status 2. */
    #[RunInSeparateProcess]
    public function testServerFaultIsNotReportedAsAWrongPassword(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery('SET FOREIGN_KEY_CHECKS = 0');
        $db->rawQuery('DROP TABLE roles');

        $payload = $this->login(['userName' => 'labuser', 'password' => 'right-password']);

        self::assertSame('failed', $payload['status']);
        self::assertStringContainsString('could not process the login', $payload['message']);
        self::assertNotSame(2, $payload['status']);
    }

    private static function failLogins(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            LegacyAppHarness::db()->insert('user_login_history', [
                'login_id' => 'labuser',
                'login_attempted_datetime' => \App\Utilities\DateUtility::getCurrentDateTime(),
                'login_status' => 'failed',
            ]);
        }
    }

    private static function failedCount(): int
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM user_login_history WHERE login_id = 'labuser' AND login_status = 'failed'"
        );
        return (int) $row['n'];
    }

    /**
     * The app login had no limit: passwords could be guessed without end. After 5
     * failures in 15 minutes it now refuses without checking the password.
     */
    #[RunInSeparateProcess]
    public function testFiveFailuresLockTheLoginEvenWithTheRightPassword(): void
    {
        self::failLogins(5);

        $payload = $this->login(['userName' => 'labuser', 'password' => 'right-password']);

        self::assertSame(2, $payload['status']);
        self::assertStringContainsString('Too many failed login attempts', $payload['message']);
        self::assertArrayNotHasKey('data', $payload);
    }

    /** Counted, a refusal would let anyone keep the login locked by sending it. */
    #[RunInSeparateProcess]
    public function testARefusalOfALockedLoginIsNotCounted(): void
    {
        self::failLogins(5);

        $this->login(['userName' => 'labuser', 'password' => 'wrong']);

        self::assertSame(5, self::failedCount());
    }

    #[RunInSeparateProcess]
    public function testFourFailuresStillLetTheRightPasswordIn(): void
    {
        self::failLogins(4);

        $payload = $this->login(['userName' => 'labuser', 'password' => 'right-password']);

        self::assertSame(1, $payload['status']);
    }
}
