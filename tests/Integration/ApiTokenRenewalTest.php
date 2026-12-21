<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use Carbon\Carbon;
use App\Services\UsersService;
use App\Utilities\FileCacheUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * API token renewal. A token older than its renewal age is renewed on its next
 * successful call, and the token before keeps working: until the client first
 * uses the new one, then for a few days more, for other phones on the account.
 * A client that never takes the new token keeps working as before.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ApiTokenRenewalTest extends TestCase
{
    private const DATABASE = 'intelis_api_token_renewal_test';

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
        $db->insert('global_config', [
            'display_name' => 'Renew API Tokens After Days', 'name' => 'api_token_renewal_days', 'value' => '30',
            'category' => 'api', 'remote_sync_needed' => 'no', 'status' => 'active',
        ]);
        self::addUser('user-1', 'old-token', 40);
        // Someone else, mid-renewal, who no write for user-1 may touch.
        self::addUser('bystander', 'bystander-token', 2);
        $db->rawQuery(
            "UPDATE user_details SET api_token_previous = 'bystander-before' WHERE user_id = 'bystander'"
        );
        self::$bystander = self::stored('bystander');
    }

    /** @var array<string, mixed> */
    private static array $bystander = [];

    private static function assertBystanderUntouched(): void
    {
        self::assertSame(self::$bystander, self::stored('bystander'), 'Another user was changed');
    }

    protected function tearDown(): void
    {
        if (getenv('INTELIS_TEST_DB_HOST') && getenv('INTELIS_TEST_DB_USER')) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function addUser(string $userId, string $token, int $daysOld, ?int $ownDays = null): void
    {
        LegacyAppHarness::db()->insert('user_details', [
            'user_id' => $userId, 'user_name' => $userId, 'login_id' => $userId, 'status' => 'active',
            'role_id' => 1, 'api_token' => $token, 'api_token_exipiration_days' => $ownDays,
            'api_token_generated_datetime' => date('Y-m-d H:i:s', time() - $daysOld * 86400),
        ]);
    }

    /** @return array<string, mixed> */
    private static function stored(string $userId = 'user-1', bool $migrated = true): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            $migrated
                ? 'SELECT api_token, api_token_previous, api_token_previous_until, api_token_generated_datetime,
                          api_token_previous_last_used FROM user_details WHERE user_id = ?'
                : 'SELECT api_token, NULL AS api_token_previous, NULL AS api_token_previous_until,
                          api_token_generated_datetime FROM user_details WHERE user_id = ?',
            [$userId]
        );
        // The app's clock, which wrote it.
        $left = $row['api_token_previous_until'] === null ? null : strtotime($row['api_token_previous_until']) - time();
        $row['week_left'] = $left !== null && $left > 6 * 86400;
        $row['no_more_than_a_week'] = $left !== null && $left <= 7 * 86400;
        return $row;
    }

    private static function users(): UsersService
    {
        return ContainerRegistry::get(UsersService::class);
    }

    private static function set(string $column, ?string $value): void
    {
        LegacyAppHarness::db()->rawQuery("UPDATE user_details SET `$column` = ? WHERE user_id = 'user-1'", [$value]);
    }

    private static function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', time() - $days * 86400);
    }

    /** How often the log says the token before could not be looked up. */
    private static function lookupErrorsLogged(): int
    {
        $count = 0;
        foreach (glob(LOG_PATH . '/*') ?: [] as $file) {
            $count += substr_count((string) @file_get_contents($file), 'Could not look up a previous API token');
        }
        return $count;
    }

    /** The next call is another request: nothing it read before is kept. */
    private static function newRequest(): void
    {
        (new \ReflectionProperty(UsersService::class, 'lastTokenUser'))->setValue(self::users(), null);
    }

    private static function setRenewalDays(string $value): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE global_config SET value = ? WHERE name = 'api_token_renewal_days'",
            [$value]
        );
        ContainerRegistry::get(FileCacheUtility::class)->clear();
    }

    #[RunInSeparateProcess]
    public function testAnOldTokenIsRenewedAndKeepsWorking(): void
    {
        $answer = self::users()->handleTokenAuthentication('old-token');
        self::assertBystanderUntouched();

        self::assertTrue($answer['token_updated']);
        $new = $answer['new_token'];
        self::assertNotSame('old-token', $new);
        self::assertSame($new, $answer['token'], 'Signing in hands out the token to use');
        $row = self::stored();
        self::assertSame($new, $row['api_token']);
        self::assertSame('old-token', $row['api_token_previous']);
        self::assertNull($row['api_token_previous_until'], 'The old token waits for the new one to be used');
        self::assertLessThan(60, abs(time() - strtotime($row['api_token_generated_datetime'])), 'Not issued now');
        self::assertNotNull($row['api_token_previous_last_used'], 'The renewing call is the old token\'s last use');
        self::assertLessThan(60, abs(time() - strtotime($row['api_token_previous_last_used'])));

        // The next call still on the old token gets the same new token again.
        self::assertSame('user-1', self::users()->findUserByApiToken('old-token')['user_id']);
        $again = self::users()->handleTokenAuthentication('old-token');
        self::assertTrue($again['token_updated']);
        self::assertSame($new, $again['new_token']);
        self::assertSame($new, self::stored()['api_token'], 'No second renewal');
    }

    #[RunInSeparateProcess]
    public function testTheFirstUseOfTheNewTokenGivesTheOldOneAWeek(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];

        $answer = self::users()->handleTokenAuthentication($new);
        self::assertBystanderUntouched();
        self::assertFalse($answer['token_updated']);
        self::assertSame($new, $answer['token']);
        $row = self::stored();
        self::assertSame('old-token', $row['api_token_previous']);
        self::assertTrue($row['week_left']);
        self::assertTrue($row['no_more_than_a_week']);
        self::assertSame(7, UsersService::PREVIOUS_TOKEN_GRACE_DAYS);

        // Another phone on the old token still gets in, and is told the new one.
        self::assertTrue(self::users()->validateAuthToken('old-token'));
        self::assertSame($new, self::users()->handleTokenAuthentication('old-token')['new_token']);

        // Using the new token again does not move the end of the week.
        self::set('api_token_previous_until', date('Y-m-d H:i:s', time() + 86400));
        $until = self::stored()['api_token_previous_until'];
        self::users()->handleTokenAuthentication($new);
        self::assertSame($until, self::stored()['api_token_previous_until']);
    }

    #[RunInSeparateProcess]
    public function testTwoFirstUsesAtOnceSetOneEnd(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        // This call read the user before another first use set the end.
        self::assertTrue(self::users()->validateAuthToken($new));
        $end = date('Y-m-d H:i:s', time() + 3 * 86400);
        self::set('api_token_previous_until', $end);

        self::users()->handleTokenAuthentication($new);

        self::assertSame($end, self::stored()['api_token_previous_until']);
    }

    #[RunInSeparateProcess]
    public function testTheOldTokenStopsWhenItsWeekIsOver(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        self::users()->handleTokenAuthentication($new);
        self::set('api_token_previous_until', date('Y-m-d H:i:s', time() - 1));

        self::assertFalse(self::users()->validateAuthToken('old-token'));
        self::assertNull(self::users()->handleTokenAuthentication('old-token'));
        self::assertTrue(self::users()->validateAuthToken($new));
    }

    #[RunInSeparateProcess]
    public function testAClientThatNeverTakesTheNewTokenKeepsWorking(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        // Long after: the new token would be due itself, but no one has used it.
        self::set('api_token_generated_datetime', self::daysAgo(400));

        self::assertTrue(self::users()->validateAuthToken('old-token'));
        self::assertSame($new, self::users()->handleTokenAuthentication('old-token')['new_token']);
        self::assertSame($new, self::stored()['api_token']);
        self::assertNull(self::stored()['api_token_previous_until']);
    }

    /** @return iterable<string, array{0: int, 1: ?int, 2: string, 3: bool}> */
    public static function renewalAges(): iterable
    {
        yield 'younger than the setting' => [20, null, '30', false];
        yield 'older than the setting' => [31, null, '30', true];
        yield 'the user\'s own days win' => [10, 5, '30', true];
        yield 'the user\'s own days win, not yet' => [40, 60, '30', false];
        yield 'the user\'s 0 never renews' => [400, 0, '30', false];
        yield 'a setting of 0 never renews' => [400, null, '0', false];
        yield 'an empty setting never renews' => [400, null, '', false];
        yield 'a setting that is not a number never renews' => [400, null, 'thirty', false];
    }

    #[RunInSeparateProcess]
    #[DataProvider('renewalAges')]
    public function testWhenATokenIsDue(int $daysOld, ?int $ownDays, string $setting, bool $renewed): void
    {
        self::addUser('user-2', 'token-2', $daysOld, $ownDays);
        self::setRenewalDays($setting);

        $answer = self::users()->handleTokenAuthentication('token-2');

        self::assertSame($renewed, $answer['token_updated']);
        self::assertSame($renewed, self::stored('user-2')['api_token'] !== 'token-2');
    }

    #[RunInSeparateProcess]
    public function testNoSettingNeverRenews(): void
    {
        LegacyAppHarness::db()->rawQuery("DELETE FROM global_config WHERE name = 'api_token_renewal_days'");
        ContainerRegistry::get(FileCacheUtility::class)->clear();

        self::assertFalse(self::users()->handleTokenAuthentication('old-token')['token_updated']);
        self::assertSame('old-token', self::stored()['api_token']);
    }

    #[RunInSeparateProcess]
    public function testATokenWithNoDateIsNeverRenewed(): void
    {
        self::set('api_token_generated_datetime', null);

        self::assertFalse(self::users()->handleTokenAuthentication('old-token')['token_updated']);
    }

    #[RunInSeparateProcess]
    public function testTwoCallsRenewingAtOnceGiveOutOneToken(): void
    {
        // This call read the user before another call renewed the token.
        self::assertTrue(self::users()->validateAuthToken('old-token'));
        LegacyAppHarness::db()->rawQuery(
            "UPDATE user_details SET api_token = 'renewed-elsewhere', api_token_previous = 'old-token',
                    api_token_generated_datetime = ? WHERE user_id = 'user-1'",
            [date('Y-m-d H:i:s')]
        );

        $answer = self::users()->handleTokenAuthentication('old-token');

        self::assertTrue($answer['token_updated']);
        self::assertSame('renewed-elsewhere', $answer['new_token']);
        self::assertSame('renewed-elsewhere', self::stored()['api_token']);
        self::assertSame('old-token', self::stored()['api_token_previous']);
    }

    #[RunInSeparateProcess]
    public function testAResetByHandDuringARenewalGivesOutNothing(): void
    {
        // This call read the user before an administrator set a new token.
        self::assertTrue(self::users()->validateAuthToken('old-token'));
        $columns = self::users()->newTokenColumns('admin-token');
        $db = LegacyAppHarness::db();
        $db->whereEq('user_id', 'user-1');
        $db->update('user_details', $columns);

        $answer = self::users()->handleTokenAuthentication('old-token');

        self::assertFalse($answer['token_updated'], 'The old token was given the administrator\'s new one');
        self::assertNull($answer['new_token']);
        self::assertSame('admin-token', self::stored()['api_token']);
    }

    #[RunInSeparateProcess]
    public function testAUseConfirmedElsewhereStartsTheWeek(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];

        // The old token confirms nothing; the new one does.
        self::users()->confirmTokenUse('old-token');
        self::assertNull(self::stored()['api_token_previous_until']);
        self::users()->confirmTokenUse($new);
        self::assertTrue(self::stored()['week_left']);
    }

    #[RunInSeparateProcess]
    public function testAConfirmationThatFailsToWriteIsLeftForTheNextCall(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        LegacyAppHarness::db()->mysqli()->query(
            "CREATE TRIGGER refuse_user_updates BEFORE UPDATE ON user_details FOR EACH ROW
             SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'locked'"
        );

        self::users()->confirmTokenUse($new);

        self::assertNull(self::stored()['api_token_previous_until']);
    }

    #[RunInSeparateProcess]
    public function testBeforeTheMigrationNothingIsRenewedAndNothingFails(): void
    {
        LegacyAppHarness::db()->rawQuery(
            'ALTER TABLE user_details DROP COLUMN api_token_previous, DROP COLUMN api_token_previous_until,
                 DROP COLUMN api_token_previous_last_used'
        );
        $logged = self::lookupErrorsLogged();

        self::assertFalse(self::users()->validateAuthToken('no-such-token'));
        $answer = self::users()->handleTokenAuthentication('old-token');
        self::assertFalse($answer['token_updated'], 'Nowhere to keep the token before');
        self::assertSame('old-token', self::stored('user-1', false)['api_token']);
        self::assertSame(
            ['api_token', 'api_token_generated_datetime'],
            array_keys(self::users()->newTokenColumns('x'))
        );

        $signedIn = self::users()->handleTokenAuthentication(null, 'user-1');
        self::assertTrue($signedIn['token_updated']);
        self::assertSame($signedIn['new_token'], self::stored('user-1', false)['api_token']);
        self::assertSame($logged, self::lookupErrorsLogged(), 'A missing column is no error to log');
    }

    #[RunInSeparateProcess]
    public function testSigningInWithoutATokenEndsTheOldOne(): void
    {
        self::users()->handleTokenAuthentication('old-token');

        $signedIn = self::users()->handleTokenAuthentication(null, 'user-1');

        self::assertTrue($signedIn['token_updated']);
        self::assertNull(self::stored()['api_token_previous']);
        self::assertFalse(self::users()->validateAuthToken('old-token'));
        self::assertBystanderUntouched();
    }

    #[RunInSeparateProcess]
    public function testALateFirstUseStartsTheWeekBeforeAnyRenewal(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        // The phones came back long after: the new token is due itself by now.
        self::set('api_token_generated_datetime', self::daysAgo(40));

        $answer = self::users()->handleTokenAuthentication($new);

        self::assertFalse($answer['token_updated'], 'Renewing now would end the old token at once');
        $row = self::stored();
        self::assertSame($new, $row['api_token']);
        self::assertSame('old-token', $row['api_token_previous']);
        self::assertTrue($row['week_left']);
    }

    #[RunInSeparateProcess]
    public function testNoRenewalWhileTheTokenBeforeHasDaysLeft(): void
    {
        self::setRenewalDays('3');
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        self::users()->handleTokenAuthentication($new);
        self::set('api_token_generated_datetime', self::daysAgo(5));

        self::assertFalse(self::users()->handleTokenAuthentication($new)['token_updated']);
        self::assertSame('old-token', self::stored()['api_token_previous']);

        // Once its week is over, the token is renewed again.
        self::set('api_token_previous_until', date('Y-m-d H:i:s', time() - 1));
        self::newRequest();
        $answer = self::users()->handleTokenAuthentication($new);
        self::assertTrue($answer['token_updated']);
        $row = self::stored();
        self::assertSame($new, $row['api_token_previous']);
        self::assertNull($row['api_token_previous_until'], 'The token before kept the old end');
        self::newRequest();
        self::assertTrue(self::users()->validateAuthToken($new));
    }

    #[RunInSeparateProcess]
    public function testSigningInDoesNotStartTheWeek(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];

        // A password sign-in passes the stored token, not one a phone sent.
        $signedIn = self::users()->handleTokenAuthentication($new, 'user-1');

        self::assertFalse($signedIn['token_updated']);
        self::assertSame($new, $signedIn['token']);
        self::assertNull(self::stored()['api_token_previous_until'], 'No phone has shown it has the new token');
        self::assertTrue(self::users()->validateAuthToken('old-token'));
    }

    #[RunInSeparateProcess]
    public function testANewTokenSetByHandEndsTheOneBefore(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];

        $columns = self::users()->newTokenColumns('typed-token');
        $db = LegacyAppHarness::db();
        $db->whereEq('user_id', 'user-1');
        $db->update('user_details', $columns);

        self::assertFalse(self::users()->validateAuthToken('old-token'));
        self::assertFalse(self::users()->validateAuthToken($new));
        self::assertTrue(self::users()->validateAuthToken('typed-token'));
        self::assertNull(self::stored()['api_token_previous']);
        self::assertBystanderUntouched();
    }

    #[RunInSeparateProcess]
    public function testTheOldTokenOfAnInactiveUserOpensNothing(): void
    {
        self::users()->handleTokenAuthentication('old-token');
        self::set('status', 'inactive');

        self::assertFalse(self::users()->validateAuthToken('old-token'));
    }

    #[RunInSeparateProcess]
    public function testThePagesNeverSeeTheOldToken(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];

        foreach (['old-token', $new] as $token) {
            $user = self::users()->findUserByApiToken($token);
            self::assertArrayNotHasKey('api_token_previous', $user);
            self::assertArrayNotHasKey('api_token_previous_until', $user);
            self::assertArrayNotHasKey('api_token_previous_last_used', $user);
        }
    }

    #[RunInSeparateProcess]
    public function testAnOldTokenNoOneUsesStopsAfterThirtyDays(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        self::assertSame(30, UsersService::PREVIOUS_TOKEN_IDLE_DAYS);

        self::set('api_token_previous_last_used', self::daysAgo(29));
        self::assertTrue(self::users()->validateAuthToken('old-token'), 'Stopped before 30 days without a call');

        self::newRequest();
        // Midnight 31 calendar days ago: before the cutoff on every day of the year.
        self::set('api_token_previous_last_used', date('Y-m-d', strtotime('today -31 days')) . ' 00:00:00');
        self::assertFalse(self::users()->validateAuthToken('old-token'));
        self::assertNull(self::users()->handleTokenAuthentication('old-token'));
        self::assertTrue(self::users()->validateAuthToken($new), 'The new token stopped too');
        self::assertBystanderUntouched();
    }

    #[RunInSeparateProcess]
    public function testAnOldTokenUsedThirtyDaysAgoWorksToTheEndOfThatDay(): void
    {
        self::users()->handleTokenAuthentication('old-token');
        // Only the day's first use is written: a later call that day is not seen.
        self::set('api_token_previous_last_used', date('Y-m-d', strtotime('today -30 days')) . ' 00:00:00');
        self::newRequest();

        self::assertTrue(self::users()->validateAuthToken('old-token'), 'Stopped before the 30th day was over');
    }

    #[RunInSeparateProcess]
    public function testTheThirtyDaysAreCalendarDaysAcrossAClockChange(): void
    {
        self::users()->handleTokenAuthentication('old-token');
        // New York's clocks went back an hour on 2026-11-01. 30 times 86400
        // seconds before 2026-11-10 23:30 is 2026-10-12 00:30 there, a day too
        // late. 30 calendar days before 2026-11-10 is 2026-10-11.
        date_default_timezone_set('America/New_York');
        Carbon::setTestNow(Carbon::parse('2026-11-10 23:30:00'));
        try {
            self::set('api_token_previous_last_used', '2026-10-11 00:00:00');
            self::newRequest();
            self::assertTrue(self::users()->validateAuthToken('old-token'), 'The 30th calendar day was cut short');

            self::set('api_token_previous_last_used', '2026-10-10 23:59:59');
            self::newRequest();
            self::assertFalse(self::users()->validateAuthToken('old-token'), 'The 31st day still worked');
        } finally {
            Carbon::setTestNow();
        }
    }

    #[RunInSeparateProcess]
    public function testADueTokenIsRenewedOnceTheOldOneHasGoneUnused(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        self::set('api_token_previous_last_used', self::daysAgo(40));
        self::set('api_token_generated_datetime', self::daysAgo(40));
        self::newRequest();

        $answer = self::users()->handleTokenAuthentication($new);

        self::assertTrue($answer['token_updated'], 'An old token that no longer works blocked the renewal');
        self::assertSame($new, self::stored()['api_token_previous']);
    }

    #[RunInSeparateProcess]
    public function testAClientThatKeepsCallingWithTheOldTokenKeepsItWorking(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        self::set('api_token_previous_last_used', self::daysAgo(20));
        self::newRequest();

        self::assertSame($new, self::users()->handleTokenAuthentication('old-token')['new_token']);

        $lastUsed = self::stored()['api_token_previous_last_used'];
        self::assertLessThan(60, abs(time() - strtotime($lastUsed)), 'The call was not written as a use');
        self::assertBystanderUntouched();
    }

    #[RunInSeparateProcess]
    public function testTheOldTokensUseIsWrittenOnceADay(): void
    {
        self::users()->handleTokenAuthentication('old-token');
        $earlierToday = date('Y-m-d') . ' 00:00:00';
        self::set('api_token_previous_last_used', $earlierToday);
        self::newRequest();

        self::users()->handleTokenAuthentication('old-token');

        self::assertSame($earlierToday, self::stored()['api_token_previous_last_used'], 'Written on every call');
    }

    #[RunInSeparateProcess]
    public function testTheNewTokensUseDoesNotKeepTheOldOneAlive(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        $longAgo = self::daysAgo(20);
        self::set('api_token_previous_last_used', $longAgo);
        self::newRequest();

        self::users()->handleTokenAuthentication($new);

        self::assertSame($longAgo, self::stored()['api_token_previous_last_used']);
    }

    #[RunInSeparateProcess]
    public function testBeforeTheIdleMigrationTheOldTokenStillWorks(): void
    {
        $new = self::users()->handleTokenAuthentication('old-token')['new_token'];
        LegacyAppHarness::db()->rawQuery('ALTER TABLE user_details DROP COLUMN api_token_previous_last_used');
        $logged = self::lookupErrorsLogged();
        self::newRequest();

        self::assertTrue(self::users()->validateAuthToken('old-token'), 'Locked out before the migration');
        self::assertSame($new, self::users()->handleTokenAuthentication('old-token')['new_token']);
        self::assertSame($logged, self::lookupErrorsLogged(), 'A missing column is no error to log');

        // A renewal before the migration still renews.
        self::newRequest();
        self::users()->handleTokenAuthentication($new);
        self::set('api_token_previous_until', date('Y-m-d H:i:s', time() - 1));
        self::set('api_token_generated_datetime', self::daysAgo(40));
        self::newRequest();
        self::assertTrue(self::users()->handleTokenAuthentication($new)['token_updated']);
    }
}
