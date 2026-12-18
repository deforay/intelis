<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\UsersService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * An API call reads its token's user once. The token check, the page and the
 * token rotation after the page each asked the database for the same user.
 *
 * A token no one holds has no user. It used to come back as an array holding
 * only access_type, which every page then read as a user with no id.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiTokenLookupTest extends TestCase
{
    private const DATABASE = 'intelis_api_token_lookup_test';

    protected function setUp(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'system_config', 'global_config',
        ]);
        $db->insert('roles', [
            'role_id' => 1, 'role_name' => 'Lab', 'role_code' => 'lab', 'access_type' => 'testing-lab',
        ]);
        $db->insert('user_details', [
            'user_id' => 'user-1', 'user_name' => 'API User', 'login_id' => 'api', 'status' => 'active',
            'role_id' => 1, 'api_token' => 'token-1',
        ]);
        $db->insert('user_details', [
            'user_id' => 'user-2', 'user_name' => 'No Role', 'login_id' => 'norole', 'status' => 'active',
            'role_id' => null, 'api_token' => 'token-2',
        ]);
        $db->insert('user_details', [
            'user_id' => 'user-3', 'user_name' => 'Left', 'login_id' => 'left', 'status' => 'inactive',
            'role_id' => 1, 'api_token' => 'token-4',
        ]);
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    /** Statements this connection has sent, not counting the one that asks. */
    private static function statementsSent(): int
    {
        $row = LegacyAppHarness::db()->rawQueryOne("SHOW SESSION STATUS LIKE 'Questions'");
        return (int) $row['Value'];
    }

    #[RunInSeparateProcess]
    public function testATokenNoOneHoldsHasNoUser(): void
    {
        $users = ContainerRegistry::get(UsersService::class);

        self::assertNull($users->findUserByApiToken('no-such-token'));
        self::assertFalse($users->validateAuthToken('no-such-token'));
        self::assertNull($users->handleTokenAuthentication('no-such-token'));
    }

    #[RunInSeparateProcess]
    public function testTheCheckThePageAndTheRotationReadTheUserOnce(): void
    {
        $users = ContainerRegistry::get(UsersService::class);
        // Settings are read once and kept in the file cache; only the user counts here.
        ContainerRegistry::get(CommonService::class)->getGlobalConfig();
        $before = self::statementsSent();

        self::assertTrue($users->validateAuthToken('token-1'));
        self::assertSame('user-1', $users->findUserByApiToken('token-1')['user_id']);
        self::assertSame('user-1', $users->handleTokenAuthentication('token-1')['user_id']);

        // One lookup, then the SHOW that counts.
        self::assertSame(2, self::statementsSent() - $before);
    }

    #[RunInSeparateProcess]
    public function testARotatedTokenIsNoOnesAtOnce(): void
    {
        $users = ContainerRegistry::get(UsersService::class);
        self::assertTrue($users->validateAuthToken('token-1'));

        // Signing in gives the user a new token.
        $signedIn = $users->handleTokenAuthentication('no-such-token', 'user-1');
        self::assertTrue($signedIn['token_updated']);
        $newToken = $signedIn['new_token'];

        self::assertNull($users->findUserByApiToken('token-1'), 'The old token still opened the user');
        self::assertFalse($users->validateAuthToken('token-1'));
        self::assertSame('user-1', $users->findUserByApiToken($newToken)['user_id']);
    }

    #[RunInSeparateProcess]
    public function testAnotherTokenIsLookedUpAfresh(): void
    {
        $users = ContainerRegistry::get(UsersService::class);
        self::assertTrue($users->validateAuthToken('token-1'));
        self::assertFalse($users->validateAuthToken('token-3'));

        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET api_token = 'token-3' WHERE user_id = 'user-1'");
        self::assertTrue($users->validateAuthToken('token-3'));
        self::assertSame('user-1', $users->findUserByApiToken('token-3')['user_id']);
    }

    #[RunInSeparateProcess]
    public function testATokenOfAnInactiveUserOpensNothing(): void
    {
        $users = ContainerRegistry::get(UsersService::class);

        self::assertNull($users->findUserByApiToken('token-4'));
        self::assertFalse($users->validateAuthToken('token-4'));
    }

    #[RunInSeparateProcess]
    public function testATokenWhoseUserHasNoRoleOpensNothing(): void
    {
        $users = ContainerRegistry::get(UsersService::class);

        // The pages read the user with its role; the check now asks the same.
        self::assertNull($users->findUserByApiToken('token-2'));
        self::assertFalse($users->validateAuthToken('token-2'));
    }
}
