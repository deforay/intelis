<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * The system-admin login had no limit on attempts and recorded none. Attempts now
 * go into the login history as system-admin:<login>, and 5 failures in 15 minutes
 * lock it without checking the password.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SystemAdminLoginTest extends TestCase
{
    private const DATABASE = 'intelis_system_admin_login_test';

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

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'system_admin', 'user_login_history',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_admin', [
            'system_admin_id' => 1,
            'system_admin_name' => 'Admin',
            'system_admin_login' => 'sysadmin',
            'system_admin_password' => ContainerRegistry::get(UsersService::class)->passwordHash('right-password'),
        ]);
        $_SESSION = [];
        // The page error_log()s a refusal; on stderr it would fail the child process
        ini_set('error_log', '/dev/null');
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function signIn(string $password): void
    {
        $request = LegacyAppHarness::withPost(
            ['username' => 'sysadmin', 'password' => $password],
            '/system-admin/login/admin-login-process.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable) {
            // The page answers with a Location header; nothing else to read
        }
    }

    private static function failSignIns(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            LegacyAppHarness::db()->insert('user_login_history', [
                'login_id' => 'system-admin:sysadmin',
                'user_id' => 'system-admin',
                'login_attempted_datetime' => DateUtility::getCurrentDateTime(),
                'login_status' => 'failed',
            ]);
        }
    }

    /** @return list<string> */
    private static function history(): array
    {
        $rows = LegacyAppHarness::db()->rawQuery(
            "SELECT login_status FROM user_login_history WHERE login_id = 'system-admin:sysadmin' ORDER BY history_id"
        );
        return array_column($rows, 'login_status');
    }

    private static function signedIn(): bool
    {
        return (int) ($_SESSION['_systemAdmin']['userId'] ?? 0) === 1;
    }

    #[RunInSeparateProcess]
    public function testTheRightPasswordSignsInAndIsRecorded(): void
    {
        self::signIn('right-password');

        self::assertTrue(self::signedIn());
        self::assertSame(['successful'], self::history());
    }

    #[RunInSeparateProcess]
    public function testAWrongPasswordIsRecorded(): void
    {
        self::signIn('wrong');

        self::assertFalse(self::signedIn());
        self::assertSame(['failed'], self::history());
    }

    #[RunInSeparateProcess]
    public function testFiveFailuresLockTheLoginWithoutCountingTheRefusal(): void
    {
        self::failSignIns(5);

        self::signIn('right-password');

        self::assertFalse(self::signedIn());
        self::assertCount(5, self::history());
        self::assertStringContainsString('Too many', (string) ($_SESSION['_systemAdmin']['alertMsg'] ?? ''));
    }

    /** A user with the same login id has a count of their own. */
    #[RunInSeparateProcess]
    public function testAUserLoginWithTheSameIdDoesNotLockTheAdmin(): void
    {
        for ($i = 0; $i < 5; $i++) {
            LegacyAppHarness::db()->insert('user_login_history', [
                'login_id' => 'sysadmin',
                'login_attempted_datetime' => DateUtility::getCurrentDateTime(),
                'login_status' => 'failed',
            ]);
        }

        self::signIn('right-password');

        self::assertTrue(self::signedIn());
    }

    /**
     * A legacy user login id can be anything, even system-admin:sysadmin. That
     * user's sign-ins must neither clear the admin's failures nor add to them.
     */
    #[RunInSeparateProcess]
    public function testAUserWhoseLoginIdMatchesTheAdminKeyDoesNotTouchItsCount(): void
    {
        self::failSignIns(5);
        LegacyAppHarness::db()->insert('user_login_history', [
            'login_id' => 'system-admin:sysadmin',
            'user_id' => 'u-legacy',
            'login_attempted_datetime' => DateUtility::getCurrentDateTime(),
            'login_status' => 'successful',
        ]);

        self::signIn('right-password');

        self::assertFalse(self::signedIn(), 'a user sign-in cleared the admin lock');
    }

    #[RunInSeparateProcess]
    public function testFailuresOfAUserWithTheAdminKeyDoNotLockTheAdmin(): void
    {
        for ($i = 0; $i < 5; $i++) {
            LegacyAppHarness::db()->insert('user_login_history', [
                'login_id' => 'system-admin:sysadmin',
                'login_attempted_datetime' => DateUtility::getCurrentDateTime(),
                'login_status' => 'failed',
            ]);
        }

        self::signIn('right-password');

        self::assertTrue(self::signedIn());
    }

    /** @param array<string, string> $post */
    private static function historyGrid(array $post): array
    {
        $request = LegacyAppHarness::withPost(
            $post + ['sEcho' => '1', 'iDisplayStart' => '0', 'iDisplayLength' => '10'],
            '/system-admin/user-login-history/get-user-login-history-details.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return json_decode((string) $handler->handle($request)->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The app login records the login id as typed, and the browser comes from the
     * User-Agent header: either could carry markup into the system admin's page.
     */
    #[RunInSeparateProcess]
    public function testTheLoginHistoryGridEscapesWhatWasTyped(): void
    {
        LegacyAppHarness::db()->insert('user_login_history', [
            'login_id' => '<img src=x onerror=alert(1)>',
            'login_attempted_datetime' => DateUtility::getCurrentDateTime(),
            'login_status' => 'failed',
            'browser' => '<b>agent</b>',
        ]);

        $grid = self::historyGrid([]);

        self::assertSame('&lt;img src=x onerror=alert(1)&gt;', $grid['aaData'][0][0]);
        self::assertSame('&lt;b&gt;agent&lt;/b&gt;', $grid['aaData'][0][3]);
    }

    #[RunInSeparateProcess]
    public function testTheGridSearchesWhileALoginIsSelected(): void
    {
        foreach (['alice', 'bob'] as $login) {
            LegacyAppHarness::db()->insert('user_login_history', [
                'login_id' => $login,
                'login_attempted_datetime' => DateUtility::getCurrentDateTime(),
                'login_status' => 'failed',
            ]);
        }

        $grid = self::historyGrid(['loginId' => 'alice', 'sSearch' => 'failed']);

        self::assertCount(1, $grid['aaData']);
        self::assertSame('alice', $grid['aaData'][0][0]);
    }
}
