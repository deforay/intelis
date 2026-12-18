<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\SecurityService;
use App\Utilities\DateUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * After 3 failed sign-ins for a login id, the web sign-in needs the code from the
 * captcha image. The code lives in the session, set when the image is drawn.
 *
 * A client that never loaded the image had no code, and the check passed: unlimited
 * password guesses. A code also stayed valid after use, and check-captcha.php
 * answered every guess, so all 10,000 codes could be tried and the answer reused.
 *
 * Every test runs in its own process. Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to
 * run; skipped without them.
 */
final class WebLoginCaptchaTest extends TestCase
{
    private const DATABASE = 'intelis_web_login_captcha_test';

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
            ]);
        }
        require_once ROOT_PATH . '/app/system/version.php';

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config',
            'resources', 'privileges', 'roles', 'roles_privileges_map', 'user_details',
            'user_login_history', 'facility_details', 'user_facility_map', 'activity_log',
        ]);
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test-instance']);
        $db->insert('system_config', ['display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vlsm']);
        $db->insert('roles', [
            'role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'status' => 'active',
            'access_type' => 'testing-lab',
        ]);
        $db->insert('user_details', [
            'user_id' => 'u-1',
            'user_name' => 'Test Person',
            'login_id' => 'tester',
            'password' => password_hash(self::PASSWORD, PASSWORD_BCRYPT),
            'role_id' => 2,
            'status' => 'active',
            'force_password_reset' => 0,
        ]);
        // The sign-in renews the session id, which needs a session; no cookie in a test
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

    private static function failSignIns(int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            LegacyAppHarness::db()->insert('user_login_history', [
                'login_id' => 'tester',
                'user_id' => 'u-1',
                'login_attempted_datetime' => DateUtility::getCurrentDateTime(),
                'login_status' => 'failed',
            ]);
        }
    }

    /** @param array<string, string> $post */
    private static function post(string $path, array $post, ?string $remoteAddr = null): void
    {
        $request = LegacyAppHarness::withPost($post, $path);
        if ($remoteAddr !== null) {
            $request = (new ServerRequestFactory())
                ->createServerRequest('POST', $path, ['REMOTE_ADDR' => $remoteAddr])
                ->withParsedBody($post)
                ->withHeader('User-Agent', 'intelis-tests');
        }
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

    /** @param array<string, string> $extra */
    private static function signIn(array $extra = []): void
    {
        self::post('/login/login-process.php', ['username' => 'tester', 'password' => self::PASSWORD] + $extra);
    }

    private static function signedIn(): bool
    {
        return ($_SESSION['userId'] ?? null) === 'u-1';
    }

    #[RunInSeparateProcess]
    public function testFewerThanThreeFailuresNeedNoCaptcha(): void
    {
        self::failSignIns(2);

        self::signIn();

        self::assertTrue(self::signedIn(), (string) ($_SESSION['alertMsg'] ?? ''));
    }

    #[RunInSeparateProcess]
    public function testAfterThreeFailuresASessionWithNoCaptchaCodeCannotSignIn(): void
    {
        self::failSignIns(3);

        self::signIn();

        self::assertFalse(self::signedIn());
    }

    #[RunInSeparateProcess]
    public function testAfterThreeFailuresAWrongCodeCannotSignIn(): void
    {
        self::failSignIns(3);
        $_SESSION['captchaCode'] = '4821';

        self::signIn(['captcha' => '4822']);

        self::assertFalse(self::signedIn());
    }

    #[RunInSeparateProcess]
    public function testAfterThreeFailuresTheRightCodeSignsIn(): void
    {
        self::failSignIns(3);
        $_SESSION['captchaCode'] = '4821';

        self::signIn(['captcha' => '4821']);

        self::assertTrue(self::signedIn(), (string) ($_SESSION['alertMsg'] ?? ''));
    }

    #[RunInSeparateProcess]
    public function testTheCodeMatchesWhateverTheCaseTyped(): void
    {
        self::failSignIns(3);
        $_SESSION['captchaCode'] = 'K7MPX';

        self::signIn(['captcha' => ' k7mpx ']);

        self::assertTrue(self::signedIn(), (string) ($_SESSION['alertMsg'] ?? ''));
    }

    /**
     * A refusal never checks the password. Counted as a failure, anyone could post a
     * login id without a code until the 5- and 10-failure locks shut its owner out.
     */
    #[RunInSeparateProcess]
    public function testARefusedCaptchaIsNotCountedAgainstTheLoginId(): void
    {
        self::failSignIns(3);

        for ($i = 0; $i < 10; $i++) {
            self::signIn();
        }

        self::assertFalse(self::signedIn());
        $failed = LegacyAppHarness::db()->rawQueryOne(
            "SELECT COUNT(*) AS n FROM user_login_history WHERE login_id = 'tester' AND login_status = 'failed'"
        );
        self::assertSame(3, (int) $failed['n']);
    }

    #[RunInSeparateProcess]
    public function testACodeIsUsedUpByTheSignInThatChecksIt(): void
    {
        self::failSignIns(3);
        $_SESSION['captchaCode'] = '4821';

        self::post('/login/login-process.php', ['username' => 'tester', 'password' => 'wrong', 'captcha' => '4821']);

        self::assertArrayNotHasKey('captchaCode', $_SESSION);
    }

    #[RunInSeparateProcess]
    public function testAWrongGuessAtCheckCaptchaUsesUpTheCode(): void
    {
        $_SESSION['captchaCode'] = '4821';

        self::post('/login/check-captcha.php', ['challenge_field' => '1111']);

        self::assertSame('fail', $_SESSION['captchaStatus'] ?? null);
        self::assertArrayNotHasKey('captchaCode', $_SESSION);
    }

    #[RunInSeparateProcess]
    public function testARightGuessAtCheckCaptchaKeepsTheCodeForTheSignIn(): void
    {
        $_SESSION['captchaCode'] = '4821';

        self::post('/login/check-captcha.php', ['challenge_field' => '4821']);

        self::assertSame('success', $_SESSION['captchaStatus'] ?? null);
        self::assertSame('4821', $_SESSION['captchaCode'] ?? null);
    }

    /**
     * Ten failures lock the browser's session for 15 minutes. The sign-in writes
     * the count under one session key, and the lock reads that key with no
     * address at all. Keyed by address, a request through another proxy found no
     * count. The lock is read directly here: a second sign-in cannot run in this
     * process (the page is loaded once), and runPageInProcess() starts no session,
     * so the lock would see none there.
     */
    #[RunInSeparateProcess]
    public function testTheCountASignInWritesLocksTheSession(): void
    {
        self::failSignIns(10);
        self::post('/login/login-process.php', ['username' => 'tester', 'password' => 'wrong'], '41.0.0.7');

        try {
            SecurityService::checkLoginAttempts();
            self::fail('Ten failures did not lock the session.');
        } catch (SystemException $e) {
            self::assertSame(403, $e->getCode());
            self::assertStringContainsString('Too many failed login attempts', $e->getMessage());
        }
    }
}
