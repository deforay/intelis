<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

/**
 * The General Config list, sent a sort on a column it does not have.
 *
 * The page built ORDER BY in its own loop. Column 99, marked sortable, read an
 * undefined key and sent "ORDER BY  ASC" to MySQL. DataTableUtility::buildOrder()
 * skips that column, so the page lists its rows as if no sort was asked for.
 *
 * testEveryListPageAnswersASort() sends every list page of the module a sort it
 * cannot do and a sort on its first column, and expects its normal JSON for both.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class GlobalConfigListingSortTest extends TestCase
{
    private const DATABASE = 'intelis_global_config_listing_sort_test';

    private const PAGE = '/global-config/get-global-config-details.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testASortOnAColumnThatDoesNotExistListsTheRows(): void
    {
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'activity_log', 'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);
        LegacyAppHarness::seedDefaults('global_config');

        [$json, $body] = ListingSortProbe::post(self::PAGE);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertGreaterThan(0, (int) $json['iTotalRecords'], $body);
        self::assertNotEmpty($json['aaData'], $body);
    }

    /** The list is open to every user with the settings page. */
    #[RunInSeparateProcess]
    public function testTheListHoldsNoSecretTheLabsShare(): void
    {
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'user_details', 'activity_log', 'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);
        LegacyAppHarness::seedDefaults('global_config');
        $db->rawQuery("UPDATE global_config SET value = 'secret-value' WHERE name = 'key'");
        $db->insert('global_config', [
            'display_name' => 'Replaced keys', 'name' => 'key_replaced', 'value' => 'secret-value',
            'status' => 'active',
        ]);
        $settings = (int) $db->rawQueryOne("SELECT COUNT(*) AS n FROM global_config WHERE status = 'active'")['n'];
        $secrets = (int) $db->rawQueryOne(
            "SELECT COUNT(*) AS n FROM global_config
                WHERE status = 'active' AND name IN ('key', 'key_replaced', 'smart_connect_enrollment_key')"
        )['n'];

        [$json, $body] = ListingSortProbe::post(self::PAGE);

        self::assertGreaterThan(0, $secrets);
        self::assertSame($settings - $secrets, (int) $json['iTotalRecords']);
        self::assertStringNotContainsString('secret-value', $body);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function listPages(): iterable
    {
        return ListingSortProbe::cases(
            [
                '/global-config/get-global-config-details.php',
            ]
        );
    }

    /**
     * Every list page of the module, with no rows: a sort it cannot do lists
     * nothing instead of failing, and a sort it can do still works.
     */
    #[RunInSeparateProcess]
    #[DataProvider('listPages')]
    public function testEveryListPageAnswersASort(string $page, array $post): void
    {
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), ListingSortProbe::tablesFor($page));
        LegacyAppHarness::withSession(['roleId' => 1]);

        [$json, $body] = ListingSortProbe::post($page, $post);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertArrayHasKey('aaData', $json, $body);
    }
}
