<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\RecencySignInCode;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * The InteLIS link in Recency signs the user in with a code. The code holds the pass
 * that InteLIS gave Recency for that user, so the shared key alone signs nobody in.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SignInFromRecencyTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';
    private const STATE = 'aaaaaaaaaaaaaaaabbbbbbbbbbbbbbbb';
    private const ON = ['crosslogin' => true, 'url' => 'https://recency.example.org/', 'authKey' => self::KEY];
    private const HASH = 'saved-hash-of-the-password';

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(array $recency = self::ON, string $status = 'active'): void
    {
        define('SYSTEM_CONFIG', ['recency' => $recency, 'system' => ['debug_mode' => false]]);
        require_once ROOT_PATH . '/app/system/version.php';
        $db = LegacyAppHarness::boot(TestRun::database('intelis_sign_in_from_recency_test'), [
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
        foreach (['u-1' => 'tester', 'u-2' => 'other'] as $userId => $loginId) {
            $db->insert('user_details', [
                'user_id' => $userId, 'user_name' => 'Test Person', 'login_id' => $loginId, 'role_id' => 2,
                'password' => self::HASH . $userId, 'status' => $status, 'force_password_reset' => 0,
            ]);
        }
        ini_set('session.use_cookies', '0');
        session_start();
        $_SESSION = [];
    }

    /** Opens a page and returns where it sent the browser, or the status of the error. */
    private function open(string $page, array $query = [], array $post = []): string|int
    {
        $_GET = $query;
        $request = ($post === []
            ? (new ServerRequestFactory())->createServerRequest('GET', $page)
            : LegacyAppHarness::withPost($post, $page))
            ->withQueryParams($query)
            ->withHeader('User-Agent', 'intelis-tests')
            ->withHeader('X-Forwarded-For', '127.0.0.1');
        AppRegistry::set('request', $request);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        try {
            $handler->handle($request);
        } catch (Throwable $e) {
            for ($cause = $e; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
                if ($cause instanceof RedirectException) {
                    return $cause->getUrl();
                }
            }
            return (int) $e->getCode();
        }
        return 200;
    }

    /**
     * As Recency makes it.
     *
     * @param array{0: string, 1: string, 2?: int} $pass the user, the password hash and the age
     */
    private static function code(
        array $change = [],
        array $pass = ['u-1', self::HASH . 'u-1'],
        int $age = 0,
        string $use = 'intelis-sign-in'
    ): string {
        return CommonService::encryptOrFail(
            json_encode($change + [
                'pass' => RecencySignInCode::pass($pass[0], $pass[1], time() - ($pass[2] ?? 0)),
                'state' => self::STATE,
                'time' => time() - $age,
            ], JSON_THROW_ON_ERROR),
            $use === '' ? self::KEY : hash_hkdf('sha256', self::KEY, 32, $use)
        );
    }

    public function testTheLinkSignsTheUserInOnce(): void
    {
        $this->boot();

        $address = (string) $this->open('/login/recency.php');

        self::assertMatchesRegularExpression(
            '~^https://recency\.example\.org/login/to-intelis\?state=[0-9a-f]{32}$~D',
            $address
        );
        $code = self::code(['state' => substr($address, -32)], ['u-1', self::HASH . 'u-1', 3600]);
        // Somebody else was signed in, and three wrong passwords ask for a captcha
        $_SESSION['userId'] = 'u-2';
        for ($i = 0; $i < 3; $i++) {
            LegacyAppHarness::db()->insert('user_login_history', [
                'login_id' => 'tester', 'login_status' => 'failed', 'login_attempted_datetime' => date('Y-m-d H:i:s'),
            ]);
        }

        self::assertSame('/dashboard/index.php', $this->open('/login/login-process.php', ['code' => $code]));
        self::assertSame(['u-1', 'tester'], [$_SESSION['userId'], $_SESSION['loginId']]);
        // The same pass, so the 12 hours go on from when the user typed the password
        self::assertEqualsWithDelta(time() - 3600, (int) $_SESSION['recencyPass'], 10);
        // So the same code does not work again: see the test without a state
        self::assertArrayNotHasKey('recencyState', $_SESSION);
    }

    /** @param array<string, mixed> $code the arguments of code() */
    #[DataProvider('wrongCodes')]
    public function testAWrongCodeSignsNobodyIn(array $code, string $status = 'active'): void
    {
        $this->boot(self::ON, $status);
        $_SESSION['recencyState'] = self::STATE;

        $url = $this->open('/login/login-process.php', ['code' => self::code(...$code)]);

        self::assertSame('/login/login.php', $url);
        self::assertStringContainsString('from Recency did not work', $_SESSION['alertMsg']);
        self::assertArrayNotHasKey('userId', $_SESSION);
        self::assertArrayNotHasKey('recencyState', $_SESSION);
    }

    /** @return array<string, array{0: array<string, mixed>, 1?: string}> */
    public static function wrongCodes(): array
    {
        $hash = self::HASH . 'u-1';
        return [
            'only a login ID' => [['change' => ['pass' => null, 'loginId' => 'tester']]],
            'pass made with the shared key' => [['pass' => ['u-1', self::KEY]]],
            'pass of another user' => [['pass' => ['u-2', $hash]]],
            'password changed since' => [['pass' => ['u-1', 'older hash']]],
            'pass is too old' => [['pass' => ['u-1', $hash, 43205]]],
            'pass from the future' => [['pass' => ['u-1', $hash, -60]]],
            'another browser' => [['change' => ['state' => str_repeat('c', 32)]]],
            'too old' => [['age' => 125]],
            'made for Recency' => [['use' => 'recency-sign-in']],
            'made with the key itself' => [['use' => '']],
            'user is inactive' => [[], 'inactive'],
        ];
    }

    public function testWhereTheLinkIsOffACodeDoesNothing(): void
    {
        $this->boot(['crosslogin' => false] + self::ON);
        $_SESSION = ['recencyState' => self::STATE, 'userId' => 'u-2'];

        $this->open('/login/login-process.php', ['code' => self::code()]);

        self::assertSame('u-2', $_SESSION['userId']);
    }

    /** Both users have the same saved hash here, so only the user ID tells them apart. */
    public function testAPassCannotBeChangedToNameAnotherUser(): void
    {
        $this->boot();
        LegacyAppHarness::db()->rawQuery('UPDATE user_details SET password = ?', [self::HASH]);
        $_SESSION['recencyState'] = self::STATE;
        $pass = str_replace('u-1', 'u-2', RecencySignInCode::pass('u-1', self::HASH, time()));

        $this->open('/login/login-process.php', ['code' => self::code(['pass' => $pass])]);

        self::assertArrayNotHasKey('userId', $_SESSION);
    }

    /** The sign-in page can refuse the login ID after the code was accepted. */
    public function testARefusedSignInDoesNotOpenTheAccountOfSomebodyElse(): void
    {
        $this->boot();
        $GLOBALS['testRefusedText'] = 'tester';
        $_SESSION = ['recencyState' => self::STATE, 'userId' => 'u-2'];

        self::assertSame('/login/login.php', $this->open('/login/login-process.php', ['code' => self::code()]));
        self::assertArrayNotHasKey('userId', $_SESSION);
    }

    /** The pass works for 12 hours and the code for two minutes. */
    public function testACodeStillWorksShortlyBeforeTheLimits(): void
    {
        $this->boot();
        $_SESSION['recencyState'] = self::STATE;
        $code = self::code([], ['u-1', self::HASH . 'u-1', 43100], 100);

        self::assertSame('/dashboard/index.php', $this->open('/login/login-process.php', ['code' => $code]));
        self::assertSame('u-1', $_SESSION['userId']);
    }

    public function testALinkOpenedTwiceAsksWithTheSameState(): void
    {
        $this->boot();
        $_SESSION['recencyState'] = self::STATE;

        self::assertSame(
            'https://recency.example.org/login/to-intelis?state=' . self::STATE,
            $this->open('/login/recency.php')
        );
    }

    public function testACodeThatNobodyAskedForLeavesTheSessionAsItIs(): void
    {
        $this->boot();
        $_SESSION = ['userId' => 'u-2', 'landingPage' => '/landing.php'];

        self::assertSame('/landing.php', $this->open('/login/login-process.php', ['code' => self::code()]));
        self::assertSame('u-2', $_SESSION['userId']);
    }

    public function testASignInWithThePasswordKeepsAPassForRecency(): void
    {
        $this->boot();
        $hash = password_hash('rightPass123', PASSWORD_BCRYPT, ['cost' => 4]);
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET password = ? WHERE user_id = 'u-1'", [$hash]);

        $this->open('/login/login-process.php', [], ['username' => 'tester', 'password' => 'rightPass123']);

        self::assertSame('u-1', $_SESSION['userId'] ?? null, (string) ($_SESSION['alertMsg'] ?? ''));
        $saved = LegacyAppHarness::db()->rawQueryOne("SELECT password FROM user_details WHERE user_id = 'u-1'");
        self::assertTrue(RecencySignInCode::isGood($_SESSION['recencyPass'], 'u-1', $saved['password']));
    }

    #[DataProvider('signedIn')]
    public function testAnEndedPassKeepsOnlyTheSessionOfTheSameUser(string $userId, string $url, ?string $after): void
    {
        $this->boot();
        $_SESSION = [
            'recencyState' => self::STATE, 'userId' => $userId, 'privileges' => ['x' => 'x'],
            'landingPage' => '/landing.php', 'APP_LOCALE' => 'fr_FR',
        ];
        $code = self::code([], ['u-1', 'older hash']);

        self::assertSame($url, $this->open('/login/login-process.php', ['code' => $code]));
        self::assertSame($after, $_SESSION['userId'] ?? null);
        self::assertSame($after !== null, isset($_SESSION['privileges']));
        self::assertSame('fr_FR', $_SESSION['APP_LOCALE']);
    }

    /** @return array<string, array{string, string, ?string}> */
    public static function signedIn(): array
    {
        return [
            'the same user' => ['u-1', '/landing.php', 'u-1'],
            'somebody else' => ['u-2', '/login/login.php', null],
        ];
    }

    public function testACodeThatIsAListSignsNobodyIn(): void
    {
        $this->boot();
        $_SESSION['recencyState'] = self::STATE;

        self::assertSame('/login/login.php', $this->open('/login/login-process.php', ['code' => [self::code()]]));
        self::assertArrayNotHasKey('userId', $_SESSION);
    }

    public function testACodeWithoutAStateInTheSessionSignsNobodyIn(): void
    {
        $this->boot();

        self::assertSame('/login/login.php', $this->open('/login/login-process.php', ['code' => self::code()]));
        self::assertArrayNotHasKey('userId', $_SESSION);
    }

    public function testThePageIsNotThereWhenTheLinkIsOff(): void
    {
        $this->boot(['crosslogin' => false] + self::ON);

        self::assertSame(404, $this->open('/login/recency.php'));
    }
}
