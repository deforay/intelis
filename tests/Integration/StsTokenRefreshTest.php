<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\STS\TokensService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The STS token a lab syncs with (TokensService::createToken(), validateToken()).
 * A valid token is handed out again unchanged. An expired or missing one is
 * replaced. The replacement is written only while the stored token is still
 * the one that was read, so two requests refreshing at once cannot leave the
 * lab holding a token that was overwritten.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsTokenRefreshTest extends TestCase
{
    private const DATABASE = 'intelis_sts_token_refresh_test';

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 'facility_details',
        ]);
    }

    protected function tearDown(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') !== '') {
            LegacyAppHarness::shutdown();
        }
    }

    private static function lab(?string $token, ?string $expiry): void
    {
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Lab Eleven', 'facility_type' => 2, 'status' => 'active',
            'sts_token' => $token, 'sts_token_expiry' => $expiry,
        ]);
    }

    /** @return array<string, mixed> */
    private static function stored(): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT sts_token, sts_token_expiry FROM facility_details WHERE facility_id = 11'
        );
    }

    private static function tokens(): TokensService
    {
        return ContainerRegistry::get(TokensService::class);
    }

    public function testAValidTokenIsHandedOutAgainUnchanged(): void
    {
        self::lab('valid-token', date('Y-m-d H:i:s', strtotime('+10 days')));

        self::assertSame('valid-token', self::tokens()->createToken(11));
        self::assertSame('valid-token', self::stored()['sts_token']);
    }

    public function testAnExpiredTokenIsReplacedAndTheNewOneStored(): void
    {
        self::lab('old-token', date('Y-m-d H:i:s', strtotime('-1 day')));

        $token = self::tokens()->createToken(11);

        self::assertNotSame('old-token', $token);
        self::assertSame($token, self::stored()['sts_token']);
        self::assertGreaterThan(time(), strtotime((string) self::stored()['sts_token_expiry']));
        self::assertTrue(self::tokens()->validateToken($token, 11));
    }

    public function testABlankTokenWithAFutureExpiryIsReplaced(): void
    {
        self::lab('', date('Y-m-d H:i:s', strtotime('+10 days')));

        $token = self::tokens()->createToken(11);

        self::assertNotSame('', $token);
        self::assertSame($token, self::stored()['sts_token']);
    }

    public function testALabWithNoTokenGetsOne(): void
    {
        self::lab(null, null);

        $token = self::tokens()->createToken(11);

        self::assertNotSame('', $token);
        self::assertSame($token, self::stored()['sts_token']);
    }

    /**
     * A real race. A second connection locks the lab's row, then stores a
     * winner's token. This request reads the expired token meanwhile, as reads
     * are not blocked, and its write waits on the lock. Once the winner
     * commits, the write matches nothing, and the lab must get the winner's
     * token, not the expired one it read.
     */
    /** @return iterable<string, array{?string}> */
    public static function tokensToReplace(): iterable
    {
        yield 'an expired token' => ['old-token'];
        yield 'a blank token' => [''];
        yield 'no token' => [null];
    }

    #[DataProvider('tokensToReplace')]
    public function testARefreshThatLosesTheRaceReturnsTheWinnersToken(?string $storedToken): void
    {
        self::lab($storedToken, date('Y-m-d H:i:s', strtotime('-1 day')));
        $database = (string) LegacyAppHarness::db()->rawQueryOne('SELECT DATABASE() AS db')['db'];
        $winner = <<<'PHP'
            $db = new mysqli(getenv('INTELIS_TEST_DB_HOST'), getenv('INTELIS_TEST_DB_USER'),
                (string) getenv('INTELIS_TEST_DB_PASS'), $argv[1], (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306));
            $db->begin_transaction();
            $db->query('SELECT sts_token FROM facility_details WHERE facility_id = 11 FOR UPDATE');
            echo "locked\n";
            usleep(300000);
            $db->query("UPDATE facility_details SET sts_token = 'winner-token',
                sts_token_expiry = NOW() + INTERVAL 90 DAY WHERE facility_id = 11");
            $db->commit();
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $winner, $database], [1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        try {
            self::assertSame("locked\n", fgets($pipes[1]), 'the second connection holds the row');
            $started = hrtime(true);
            $token = self::tokens()->createToken(11);
            $waited = (hrtime(true) - $started) / 1e9;
        } finally {
            fclose($pipes[1]);
            proc_close($process);
        }
        // Without the wait, the read came after the winner's commit, and the
        // race this test is about did not happen.
        self::assertGreaterThan(0.15, $waited, 'the write waited on the lock');
        self::assertSame('winner-token', $token);
        self::assertSame('winner-token', self::stored()['sts_token']);
    }

    public function testOnlyTheLabAskedForGetsANewToken(): void
    {
        self::lab(null, null);
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 12, 'facility_name' => 'Lab Twelve', 'facility_type' => 2, 'status' => 'active',
            'sts_token' => '', 'sts_token_expiry' => null,
        ]);

        self::tokens()->createToken(11);

        $other = LegacyAppHarness::db()->rawQueryOne('SELECT sts_token FROM facility_details WHERE facility_id = 12');
        self::assertSame('', $other['sts_token']);
    }

    public function testNoTokenIsMadeUpForALabThatDoesNotExist(): void
    {
        self::assertSame('', self::tokens()->createToken(99));
    }

    public function testAReplacedTokenStillProvesTheLab(): void
    {
        self::lab('old-token', date('Y-m-d H:i:s', strtotime('-1 day')));

        $token = self::tokens()->createToken(11);

        self::assertTrue(self::tokens()->tokenHeldByFacility($token, 11));
        self::assertTrue(self::tokens()->tokenHeldByFacility('old-token', 11), 'the token it replaced');
        self::assertFalse(self::tokens()->tokenBelongsToFacility('old-token', 11), 'but it is not the stored one');
        self::assertFalse(self::tokens()->validateToken('old-token', 11), 'nor does it sync');
    }

    /** @return iterable<string, array{?string, int}> */
    public static function tokensThatProveNothing(): iterable
    {
        yield 'a made-up token' => ['made-up-token', 11];
        yield 'no token' => [null, 11];
        yield 'an empty token' => ['', 11];
        yield 'the token before, for another lab' => ['old-token', 8];
        yield 'the token before, for no lab' => ['old-token', 0];
    }

    #[DataProvider('tokensThatProveNothing')]
    public function testOtherTokensProveNothing(?string $token, int $labId): void
    {
        self::lab('old-token', date('Y-m-d H:i:s', strtotime('-1 day')));
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => 8, 'facility_name' => 'Lab Eight', 'facility_type' => 2, 'status' => 'active',
        ]);
        self::tokens()->createToken(11);

        self::assertFalse(self::tokens()->tokenHeldByFacility($token, $labId));
    }

    public function testATokenHandedOutAgainLeavesTheOneBeforeAlone(): void
    {
        self::lab('old-token', date('Y-m-d H:i:s', strtotime('-1 day')));
        $current = self::tokens()->createToken(11);
        self::assertTrue(self::tokens()->tokenHeldByFacility('old-token', 11));

        self::assertSame($current, self::tokens()->createToken(11));

        self::assertTrue(self::tokens()->tokenHeldByFacility('old-token', 11), 'still the token before');
    }

    public function testAFirstTokenHasNoneBefore(): void
    {
        self::lab(null, null);

        self::tokens()->createToken(11);

        self::assertFalse(self::tokens()->tokenHeldByFacility('', 11));
        self::assertNull(LegacyAppHarness::db()->rawQueryOne(
            'SELECT facility_attributes FROM facility_details WHERE facility_id = 11'
        )['facility_attributes']);
    }

    private static function lastTokenSync(): ?string
    {
        return LegacyAppHarness::db()->rawQueryOne(
            "SELECT facility_attributes->>'$.lastTokenSync' AS at FROM facility_details WHERE facility_id = 11"
        )['at'];
    }

    public function testAValidTokenRecordsThatTheLabSynced(): void
    {
        self::lab('valid-token', date('Y-m-d H:i:s', strtotime('+10 days')));

        self::assertTrue(self::tokens()->validateToken('valid-token', 11));

        self::assertNotNull(self::lastTokenSync());
        self::assertGreaterThan(time() - 60, strtotime((string) self::lastTokenSync()));
    }

    public function testTheSyncIsRecordedAtMostOnceAnHour(): void
    {
        self::lab('valid-token', date('Y-m-d H:i:s', strtotime('+10 days')));
        $set = static fn(string $at) => LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET facility_attributes = JSON_OBJECT('lastTokenSync', ?, 'other', 'kept')
                WHERE facility_id = 11",
            [$at]
        );

        $recent = date('Y-m-d H:i:s', strtotime('-50 minutes'));
        $set($recent);
        self::tokens()->validateToken('valid-token', 11);
        self::assertSame($recent, self::lastTokenSync(), 'within the hour: not written again');

        $set(date('Y-m-d H:i:s', strtotime('-70 minutes')));
        self::tokens()->validateToken('valid-token', 11);
        self::assertGreaterThan(time() - 60, strtotime((string) self::lastTokenSync()));
        self::assertSame('kept', LegacyAppHarness::db()->rawQueryOne(
            "SELECT facility_attributes->>'$.other' AS other FROM facility_details WHERE facility_id = 11"
        )['other']);
    }

    /** @return iterable<string, array{string, string}> */
    public static function requestsThatProveNoSync(): iterable
    {
        yield 'a wrong token' => ['valid-token', 'wrong-token'];
        yield 'an expired token' => ['expired', 'expired'];
    }

    #[DataProvider('requestsThatProveNoSync')]
    public function testOnlyAValidTokenRecordsASync(string $stored, string $sent): void
    {
        $expiry = $stored === 'expired' ? '-1 day' : '+10 days';
        self::lab($stored, date('Y-m-d H:i:s', strtotime($expiry)));

        self::assertFalse(self::tokens()->validateToken($sent, 11));

        self::assertNull(self::lastTokenSync());
    }
}
