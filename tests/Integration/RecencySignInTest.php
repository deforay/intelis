<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Exceptions\RedirectException;
use App\Exceptions\SystemException;
use App\HttpHandlers\LegacyRequestHandler;
use App\Middlewares\App\AclMiddleware;
use App\Registries\AppRegistry;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\RecencySignInCode;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;
use Throwable;

/**
 * /users/recency-sign-in.php sends the signed-in user to Recency with a code in
 * place of the password. Recency accepts the code only with the state it sent.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RecencySignInTest extends TestCase
{
    private const KEY = '0123456789abcdef0123456789abcdef';
    private const STATE = 'aaaaaaaaaaaaaaaabbbbbbbbbbbbbbbb';
    private const ON = ['crosslogin' => true, 'url' => 'https://recency.example.org/', 'authKey' => self::KEY];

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

    /** Opens the page and returns where it sent the browser, or the status of the error. */
    private function open(
        array $recency,
        array $session,
        array $query,
        array $users = ['u-1' => ['tester', 'active']]
    ): string|int {
        define('SYSTEM_CONFIG', ['recency' => $recency, 'system' => ['debug_mode' => false]]);
        require_once ROOT_PATH . '/app/system/version.php';
        $db = LegacyAppHarness::boot(
            TestRun::database('intelis_recency_sign_in_test'),
            ['system_config', 'global_config', 'roles', 'user_details']
        );
        $db->insert('roles', ['role_id' => 2, 'role_name' => 'Lab', 'role_code' => 'lab', 'status' => 'active']);
        foreach ($users as $userId => $user) {
            [$userLogin, $status] = $user;
            $db->insert('user_details', [
                'user_id' => $userId, 'login_id' => $userLogin, 'role_id' => 2, 'status' => $status,
                'force_password_reset' => $user[2] ?? 0, 'password' => 'saved-hash',
            ]);
        }
        $_SESSION = $session;
        $_GET = $query;
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/users/recency-sign-in.php')
            ->withQueryParams($query);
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

    public function testTheCodeNamesTheSignedInUserAndNothingElse(): void
    {
        // Made an hour ago: opening Recency must not make it last longer
        $pass = RecencySignInCode::pass('u-1', 'saved-hash', time() - 3600);
        $address = $this->open(
            self::ON,
            ['loginId' => 'tester', 'userId' => 'u-1', 'recencyPass' => $pass],
            ['state' => self::STATE, 'loginId' => 'other']
        );

        self::assertStringStartsWith('https://recency.example.org/login/intelis?code=', (string) $address);
        parse_str((string) parse_url((string) $address, PHP_URL_QUERY), $query);
        self::assertSame(['code'], array_keys($query));
        // The shared key itself does not open the code
        self::assertSame('', CommonService::decrypt($query['code'], self::KEY));
        $key = hash_hkdf('sha256', self::KEY, 32, 'recency-sign-in');
        $data = json_decode(CommonService::decrypt($query['code'], $key), true);
        self::assertSame(['loginId', 'state', 'time', 'pass'], array_keys($data));
        self::assertSame($pass, $data['pass']);
        self::assertSame(['tester', self::STATE], [$data['loginId'], $data['state']]);
        self::assertEqualsWithDelta(time(), $data['time'], 5);
    }

    #[DataProvider('uselessPasses')]
    public function testRecencyGetsNoUselessPass(?string $hash, int $age): void
    {
        $pass = $hash === null ? null : RecencySignInCode::pass('u-1', $hash, time() - $age);
        $session = ['loginId' => 'tester', 'userId' => 'u-1', 'recencyPass' => $pass];

        parse_str(
            (string) parse_url((string) $this->open(self::ON, $session, ['state' => self::STATE]), PHP_URL_QUERY),
            $query
        );

        $key = hash_hkdf('sha256', self::KEY, 32, 'recency-sign-in');
        $data = json_decode(CommonService::decrypt($query['code'], $key), true);
        self::assertSame(['tester', null], [$data['loginId'], $data['pass']]);
    }

    /** @return array<string, array{?string, int}> */
    public static function uselessPasses(): array
    {
        return [
            'signed in before this update' => [null, 0],
            'password changed since' => ['older-hash', 0],
            'older than 12 hours' => ['saved-hash', 43205],
        ];
    }

    #[DataProvider('unusableStates')]
    public function testWithoutAStateRecencyStartsAgain(array $query): void
    {
        self::assertSame(
            'https://recency.example.org/login/intelis',
            $this->open(self::ON, ['loginId' => 'tester', 'userId' => 'u-1'], $query)
        );
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function unusableStates(): array
    {
        return [
            'none' => [[]],
            'too short' => [['state' => substr(self::STATE, 1)]],
            'too long' => [['state' => self::STATE . '0']],
            'another letter' => [['state' => 'g' . substr(self::STATE, 1)]],
            'a list' => [['state' => [self::STATE]]],
        ];
    }

    #[DataProvider('refusals')]
    public function testThePageIsNotThere(array $recency, array $session): void
    {
        self::assertSame(404, $this->open($recency, $session, ['state' => self::STATE]));
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function refusals(): array
    {
        $user = ['loginId' => 'tester', 'userId' => 'u-1'];
        return [
            'link off' => [['crosslogin' => false] + self::ON, $user],
            'short key' => [['authKey' => 'short'] + self::ON, $user],
            'no Recency address' => [['url' => ''] + self::ON, $user],
            'only a system administrator' => [self::ON, ['_systemAdmin' => ['userId' => 1]]],
        ];
    }

    #[DataProvider('otherOwners')]
    public function testAUserWhoChangedAfterTheSignInGetsNoCode(array $users): void
    {
        $session = ['loginId' => 'tester', 'userId' => 'u-1'];

        self::assertSame(403, $this->open(self::ON, $session, ['state' => self::STATE], $users));
    }

    /** @return array<string, array{array<string, array{0: string, 1: string, 2?: int}>}> */
    public static function otherOwners(): array
    {
        return [
            'given to somebody else' => [['u-1' => ['renamed', 'active'], 'u-2' => ['tester', 'active']]],
            'two active users have it' => [['u-1' => ['tester', 'active'], 'u-2' => ['tester', 'active']]],
            'user is inactive' => [['u-1' => ['tester', 'inactive']]],
            'a new password is required' => [['u-1' => ['tester', 'active', 1]]],
            'user is renamed' => [['u-1' => ['renamed', 'active']]],
        ];
    }

    #[DataProvider('pages')]
    public function testASessionWithoutPrivilegesReachesOnlyThisPage(string $page, bool $reached): void
    {
        $this->open(self::ON, ['loginId' => 'tester', 'userId' => 'u-1'], []);
        $_SESSION = ['userId' => 'u-1', 'userName' => 'Test Person', 'roleId' => 2, 'privileges' => ['x' => 'x']];
        $request = (new ServerRequestFactory())->createServerRequest('GET', $page);
        AppRegistry::set('request', $request);
        AppRegistry::set('currentRequestURI', $page);
        AppRegistry::set('currentRequestBaseName', basename($page));
        $middleware = new class (ContainerRegistry::get(UsersService::class)) extends AclMiddleware {
            protected function isCli(): bool
            {
                return false;
            }
        };
        $handler = $this->createStub(RequestHandlerInterface::class);
        $handler->method('handle')->willReturn(new Response(204));

        try {
            $status = $middleware->process($request, $handler)->getStatusCode();
        } catch (SystemException $e) {
            $status = $e->getCode();
        }
        self::assertSame($reached ? 204 : 403, $status);
    }

    /** @return array<string, array{string, bool}> */
    public static function pages(): array
    {
        return [
            'this page' => ['/users/recency-sign-in.php', true],
            'a page with a privilege' => ['/users/users.php', false],
        ];
    }
}
