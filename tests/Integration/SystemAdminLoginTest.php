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

    private static function page(string $path): string
    {
        $request = LegacyAppHarness::withPost([], $path)->withMethod('GET');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return (string) $handler->handle($request)->getBody();
    }

    /** The login form posts the session's CSRF token: system-admin posts are checked for it. */
    #[RunInSeparateProcess]
    public function testTheLoginFormSendsTheToken(): void
    {
        $_SESSION['csrf_token'] = 'the-token';

        $page = self::page('/system-admin/login/login.php');

        self::assertMatchesRegularExpression(
            '~<form id="loginForm"[^>]*>\s*<input type="hidden" name="csrf_token"\s+value="the-token" />~',
            $page
        );
    }

    /** The first administrator's form posts the token too, and makes one when the session has none. */
    #[RunInSeparateProcess]
    public function testTheSetupFormSendsTheToken(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM system_admin');

        $page = self::page('/system-admin/setup/index.php');

        self::assertNotEmpty($_SESSION['csrf_token'] ?? '');
        self::assertMatchesRegularExpression(
            '~<form id="registerForm"[^>]*>\s*<input type="hidden" name="csrf_token"\s+value="'
                . preg_quote((string) $_SESSION['csrf_token'], '~') . '" />~',
            $page
        );
    }

    /**
     * A refused token sends the administrator to this page with a message; signed in,
     * it sends them on to the configuration, which shows it. It must not use it up.
     */
    #[RunInSeparateProcess]
    public function testTheLoginPageKeepsTheMessageForThePageItRedirectsTo(): void
    {
        $_SESSION['_systemAdmin'] = ['userId' => 1, 'alertMsg' => 'Your session has expired'];

        self::page('/system-admin/login/login.php');

        self::assertSame('Your session has expired', $_SESSION['_systemAdmin']['alertMsg'] ?? null);
    }

    /** Before the first administrator, the login page sends setup the message, unused, too. */
    #[RunInSeparateProcess]
    public function testTheLoginPageKeepsTheMessageForSetup(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM system_admin');
        $_SESSION['_systemAdmin'] = ['alertMsg' => 'Your session has expired'];

        self::page('/system-admin/login/login.php');

        self::assertSame('Your session has expired', $_SESSION['_systemAdmin']['alertMsg'] ?? null);
    }

    /**
     * Where the login page sends them, and that it ends there. CLI PHP keeps no
     * headers, so the tests above see only that it ends; this reads where to.
     */
    public function testTheLoginPageRedirectsSignedInAdminsAndFirstInstallsOnAndEnds(): void
    {
        $source = (string) file_get_contents(ROOT_PATH . '/app/system-admin/login/login.php');

        $redirects = [
            // Signed in: on to the configuration.
            "if (!empty(\$_SESSION['_systemAdmin']['userId'])) {" => '/system-admin/edit-config/index.php',
            // No administrator yet: to setup.
            'if (count($adminCount) == 0) {' => '/system-admin/setup/index.php',
        ];
        foreach ($redirects as $condition => $destination) {
            self::assertMatchesRegularExpression(
                '~' . preg_quote($condition, '~') . '\s*header\("Location:' . preg_quote($destination, '~')
                    . '"\);\s*return;~',
                $source
            );
        }
    }

    /** Once an administrator exists, the setup page writes no new secret key. */
    #[RunInSeparateProcess]
    public function testTheSetupPageWritesNoKeyOnceAnAdministratorExists(): void
    {
        @unlink(\CORE\SYSADMIN_SECRET_KEY_FILE);

        self::page('/system-admin/setup/index.php');

        self::assertFileDoesNotExist(\CORE\SYSADMIN_SECRET_KEY_FILE);
    }

    /** Once an administrator exists, the right key adds no second one, and the key goes. */
    #[RunInSeparateProcess]
    public function testTheSetupFormAddsNoAdministratorOnceOneExists(): void
    {
        file_put_contents(\CORE\SYSADMIN_SECRET_KEY_FILE, 'the-key');
        $request = LegacyAppHarness::withPost(
            ['secretKey' => 'the-key', 'loginid' => 'second', 'password' => 'Second-password-1', 'email' => ''],
            '/system-admin/setup/register-process.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        $handler->handle($request);

        $logins = array_column(
            LegacyAppHarness::db()->rawQuery('SELECT system_admin_login FROM system_admin'),
            'system_admin_login'
        );
        self::assertSame(['sysadmin'], $logins);
        self::assertFileDoesNotExist(\CORE\SYSADMIN_SECRET_KEY_FILE);
    }

    /** Before the first administrator, the right key still adds one. */
    #[RunInSeparateProcess]
    public function testTheSetupFormAddsTheFirstAdministrator(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM system_admin');
        file_put_contents(\CORE\SYSADMIN_SECRET_KEY_FILE, 'the-key');
        $request = LegacyAppHarness::withPost(
            ['secretKey' => 'the-key', 'loginid' => 'first', 'password' => 'First-password-1', 'email' => ''],
            '/system-admin/setup/register-process.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        $handler->handle($request);

        $logins = array_column(
            LegacyAppHarness::db()->rawQuery('SELECT system_admin_login FROM system_admin'),
            'system_admin_login'
        );
        self::assertSame(['first'], $logins);
    }

    private static function register(string $key): void
    {
        $request = LegacyAppHarness::withPost(
            ['secretKey' => $key, 'loginid' => 'first', 'password' => 'First-password-1', 'email' => ''],
            '/system-admin/setup/register-process.php'
        );
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $handler->handle($request);
    }

    private static function administrators(): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne('SELECT COUNT(*) AS n FROM system_admin')['n'];
    }

    /** @return array<string, array{?string, string}> the key file's content, or none, and the key sent */
    public static function keysThatAreNotTheKey(): array
    {
        return [
            'a wrong key' => ['the-key', 'not-the-key'],
            'no key sent' => ['the-key', ''],
            'no key file and no key sent' => [null, ''],
            'an empty key file and no key sent' => ["\n", ''],
        ];
    }

    /**
     * Before the first administrator, only the key in the file adds one: not a wrong
     * key, and not an empty one when there is no file, which used to match ''.
     * One request a process: the handler runs a page once in a process.
     */
    #[RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\DataProvider('keysThatAreNotTheKey')]
    public function testTheSetupFormNeedsTheKeyInTheFile(?string $keyFile, string $sent): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM system_admin');
        @unlink(\CORE\SYSADMIN_SECRET_KEY_FILE);
        if ($keyFile !== null) {
            file_put_contents(\CORE\SYSADMIN_SECRET_KEY_FILE, $keyFile);
        }

        self::register($sent);

        self::assertSame(0, self::administrators());
    }

    /** One submission at a time: while another holds the setup, this one adds nobody. */
    #[RunInSeparateProcess]
    public function testTheSetupFormWaitsForAnotherSubmission(): void
    {
        LegacyAppHarness::db()->rawQuery('DELETE FROM system_admin');
        file_put_contents(\CORE\SYSADMIN_SECRET_KEY_FILE, 'the-key');
        $database = (string) LegacyAppHarness::db()->rawQueryOne('SELECT DATABASE() AS db')['db'];
        $other = new \mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            $database,
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $other->query("SELECT GET_LOCK(CONCAT('intelis-system-admin-setup:', MD5(DATABASE())), 0)");

        try {
            self::register('the-key');
        } finally {
            $other->close();
        }

        self::assertSame(0, self::administrators());
        self::assertFileExists(\CORE\SYSADMIN_SECRET_KEY_FILE);
    }
}
