<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\STS\SetupKeyService;
use App\Services\STS\TokensService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Setup keys on the STS (SetupKeyService) and what connecting with one does to
 * a lab's token (TokensService::connectLab()). A key is 16 random digits that
 * work once, for 7 days, and only the newest key for a lab works.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsSetupKeyTest extends TestCase
{
    private const DATABASE = 'intelis_sts_setup_key_test';
    private const LAB = 11;

    protected function setUp(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') === '' || (string) getenv('INTELIS_TEST_DB_USER') === '') {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'system_config', 'global_config', 'facility_details', 'sts_setup_keys',
        ]);
        LegacyAppHarness::db()->insert('facility_details', [
            'facility_id' => self::LAB, 'facility_name' => 'Lab Eleven', 'facility_type' => 2, 'status' => 'active',
            'sts_token' => 'old-token', 'sts_token_expiry' => date('Y-m-d H:i:s', strtotime('+10 days')),
        ]);
    }

    protected function tearDown(): void
    {
        if ((string) getenv('INTELIS_TEST_DB_HOST') !== '') {
            LegacyAppHarness::shutdown();
        }
    }

    private static function keys(): SetupKeyService
    {
        return ContainerRegistry::get(SetupKeyService::class);
    }

    private static function tokens(): TokensService
    {
        return ContainerRegistry::get(TokensService::class);
    }

    /** @return array<string, mixed> */
    private static function attributes(): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT facility_attributes FROM facility_details WHERE facility_id = ?',
            [self::LAB]
        );
        return json_decode((string) ($row['facility_attributes'] ?? '{}'), true) ?: [];
    }

    public function testAKeyIsSixteenDigitsInFourGroupsAndOnlyItsHashIsStored(): void
    {
        $key = self::keys()->create(self::LAB, 'user:admin');

        self::assertMatchesRegularExpression('/^\d{4}-\d{4}-\d{4}-\d{4}$/D', $key);
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM sts_setup_keys');
        self::assertSame(hash('sha256', str_replace('-', '', $key)), $row['key_hash']);
        self::assertStringNotContainsString(str_replace('-', '', $key), json_encode($row));
        self::assertSame('user:admin', $row['created_by']);
        // 7 days, give or take the test's own run.
        self::assertEqualsWithDelta(strtotime('+7 days'), strtotime($row['expires_at']), 60);
        self::assertSame($row['expires_at'], self::keys()->waitingKeyExpiry(self::LAB));
    }

    public function testKeysDiffer(): void
    {
        $seen = [];
        for ($i = 0; $i < 20; $i++) {
            $seen[self::keys()->create(self::LAB, 'user:admin')] = true;
        }
        self::assertCount(20, $seen);
    }

    /** @return iterable<string, array{0: callable(string): string}> */
    public static function typings(): iterable
    {
        yield 'as shown' => [static fn(string $key): string => $key];
        yield 'without hyphens' => [static fn(string $key): string => str_replace('-', '', $key)];
        yield 'with spaces' => [static fn(string $key): string => ' ' . str_replace('-', ' ', $key) . ' '];
        yield 'with dots' => [static fn(string $key): string => str_replace('-', '.', $key)];
    }

    #[DataProvider('typings')]
    public function testTheKeyWorksHoweverItIsTyped(callable $typed): void
    {
        $key = self::keys()->create(self::LAB, 'user:admin');

        self::assertSame(self::LAB, self::keys()->redeem($typed($key)));
    }

    public function testAKeyWorksOnce(): void
    {
        $key = self::keys()->create(self::LAB, 'user:admin');

        self::assertSame(self::LAB, self::keys()->redeem($key));
        self::assertNull(self::keys()->redeem($key));
        // Also once it was used a while ago, and marking it used again would change the row.
        LegacyAppHarness::db()->rawQuery("UPDATE sts_setup_keys SET used_at = '2026-01-01 00:00:00'");
        self::assertNull(self::keys()->redeem($key));
        self::assertNull(self::keys()->waitingKeyExpiry(self::LAB));
    }

    public function testANewKeyReplacesTheOneBefore(): void
    {
        $first = self::keys()->create(self::LAB, 'user:admin');
        $second = self::keys()->create(self::LAB, 'user:admin');

        self::assertNull(self::keys()->redeem($first));
        self::assertSame(self::LAB, self::keys()->redeem($second));
    }

    public function testACancelledKeyStopsWorking(): void
    {
        $key = self::keys()->create(self::LAB, 'user:admin');

        self::assertSame(1, self::keys()->revoke(self::LAB));
        self::assertNull(self::keys()->redeem($key));
        self::assertNull(self::keys()->waitingKeyExpiry(self::LAB));
    }

    public function testAnExpiredKeyStopsWorking(): void
    {
        $key = self::keys()->create(self::LAB, 'user:admin');
        LegacyAppHarness::db()->rawQuery(
            'UPDATE sts_setup_keys SET expires_at = ?',
            [date('Y-m-d H:i:s', strtotime('-1 minute'))]
        );

        self::assertNull(self::keys()->redeem($key));
        self::assertNull(self::keys()->waitingKeyExpiry(self::LAB));
    }

    /** @return iterable<string, array{0: string}> */
    public static function notKeys(): iterable
    {
        yield 'empty' => [''];
        yield '15 digits' => ['482109375562104'];
        yield '17 digits' => ['48210937556210481'];
        yield 'a letter' => ['4821-0937-5562-104A'];
        yield 'a letter added' => ['4821-0937-5562-1048x'];
        yield 'a hyphen too many' => ['4821-0937-5562-1048-1'];
    }

    #[DataProvider('notKeys')]
    public function testWhatIsNotSixteenDigitsIsNoKey(string $presented): void
    {
        self::assertNull(SetupKeyService::normalize($presented));
        self::assertNull(self::keys()->redeem($presented));
    }

    public function testANewLineTypedAfterTheKeyIsDropped(): void
    {
        // A trailing new line is white space: dropped, like any other.
        self::assertSame('4821093755621048', SetupKeyService::normalize("4821-0937-5562-1048\n"));
    }

    public function testConnectingGivesANewTokenAndNoOldTokenRenews(): void
    {
        // The old token had itself replaced one: neither renews after connecting.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET facility_attributes = JSON_OBJECT(?, ?, ?, ?) WHERE facility_id = ?",
            [TokensService::PREVIOUS_TOKEN_KEY, hash('sha256', 'older-token'),
                TokensService::REFUSED_KEY, '2026-12-01 00:00:00', self::LAB]
        );

        $token = self::tokens()->connectLab(self::LAB);

        self::assertNotSame('old-token', $token);
        self::assertTrue(self::tokens()->validateToken($token, self::LAB));
        self::assertFalse(self::tokens()->tokenHeldByFacility('old-token', self::LAB));
        self::assertFalse(self::tokens()->tokenHeldByFacility('older-token', self::LAB));
        self::assertTrue(self::tokens()->isConnected(self::LAB));
        self::assertArrayNotHasKey(TokensService::REFUSED_KEY, self::attributes());
    }

    public function testShowingItsTokenConnectsALabAndKeepsTheFirstDate(): void
    {
        self::assertFalse(self::tokens()->isConnected(self::LAB));

        self::tokens()->recordTokenShown(self::LAB);
        $first = self::attributes()[TokensService::CONNECTED_KEY];
        LegacyAppHarness::db()->rawQuery(
            'UPDATE facility_details SET facility_attributes = JSON_SET(facility_attributes, ?, ?)'
                . ' WHERE facility_id = ?',
            ['$.' . TokensService::CONNECTED_KEY, '2026-01-01 00:00:00', self::LAB]
        );
        self::tokens()->recordTokenShown(self::LAB);
        // Also when it clears a refusal, which writes the row.
        self::tokens()->recordRefusal(self::LAB);
        self::tokens()->recordTokenShown(self::LAB);

        self::assertTrue(self::tokens()->isConnected(self::LAB));
        self::assertNotEmpty($first);
        self::assertSame('2026-01-01 00:00:00', self::attributes()[TokensService::CONNECTED_KEY]);
    }

    public function testARefusedLabIsListedUntilItShowsItsTokenAgain(): void
    {
        self::tokens()->recordTokenShown(self::LAB);
        self::tokens()->recordRefusal(self::LAB);

        $listed = self::tokens()->labsNeedingSetupKey();
        self::assertSame([self::LAB], array_column($listed, 'facility_id'));
        self::assertSame('Lab Eleven', $listed[0]['facility_name']);

        self::tokens()->recordTokenShown(self::LAB);

        self::assertSame([], self::tokens()->labsNeedingSetupKey());
        self::assertTrue(self::tokens()->isConnected(self::LAB));
    }

    public function testALabThatSyncedSinceItWasRefusedIsNotListed(): void
    {
        LegacyAppHarness::db()->rawQuery(
            "UPDATE facility_details SET facility_attributes = JSON_OBJECT(?, ?, ?, ?) WHERE facility_id = ?",
            [TokensService::REFUSED_KEY, '2026-12-01 10:00:00',
                TokensService::LAST_TOKEN_SYNC_KEY, '2026-12-01 11:00:00', self::LAB]
        );
        self::assertSame([], self::tokens()->labsNeedingSetupKey());

        LegacyAppHarness::db()->rawQuery(
            'UPDATE facility_details SET facility_attributes = JSON_SET(facility_attributes, ?, ?)'
                . ' WHERE facility_id = ?',
            ['$.' . TokensService::REFUSED_KEY, '2026-12-01 12:00:00', self::LAB]
        );
        self::assertSame([self::LAB], array_column(self::tokens()->labsNeedingSetupKey(), 'facility_id'));
    }
}
