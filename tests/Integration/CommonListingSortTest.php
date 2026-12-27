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
 * The funding sources list, sent a sort on a column it does not have.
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
final class CommonListingSortTest extends TestCase
{
    private const DATABASE = 'intelis_common_listing_sort_test';

    private const PAGE = '/common/reference/get-funding-sources-helper.php';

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
            'r_funding_sources',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);
        $db->rawQuery(
            "INSERT INTO r_funding_sources (funding_source_name, funding_source_status)
             VALUES ('SORTPROBE', 'active')"
        );

        [$json, $body] = ListingSortProbe::post(self::PAGE);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertSame(1, (int) $json['iTotalRecords'], $body);
        self::assertSame('SORTPROBE', $json['aaData'][0][0], $body);
    }

    /** @return iterable<string, array{0: string, 1: array<string, mixed>}> */
    public static function listPages(): iterable
    {
        return ListingSortProbe::cases(
            [
                '/common/reference/get-corrective-actions-helper.php',
                '/common/reference/get-funding-sources-helper.php',
                '/common/reference/get-implementation-partners-helper.php',
                '/common/reference/get-lab-storage-helper.php',
            ],
            [],
            // The corrective actions screen always says which test type it lists.
            ['/common/reference/get-corrective-actions-helper.php' => ['testType' => 'vl']]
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

    /** @return iterable<string, array{string, string, array<string, string>, string}> */
    public static function searches(): iterable
    {
        $lists = [
            'corrective actions of one test' => [
                '/common/reference/get-corrective-actions-helper.php',
                "INSERT INTO r_recommended_corrective_actions (recommended_corrective_action_name, test_type, status)
                 VALUES ('Repeat with a new sample', 'vl', 'active'), ('Repeat with a new sample', 'eid', 'active'),
                    ('Repeat the test', 'vl', 'inactive'), ('Repeat the test', 'eid', 'inactive')",
                ['testType' => 'vl'],
            ],
            'VL results, joined with the instruments' => [
                '/vl/reference/get-vl-results-helper.php',
                "INSERT INTO r_vl_results (result, status) VALUES ('Repeat with a new sample', 'active'),
                    ('Repeat the test', 'inactive')",
                [],
            ],
        ];
        foreach ($lists as $name => [$page, $rows, $post]) {
            yield "$name, by name" => [$page, $rows, $post + ['sSearch' => 'new sample'], 'Repeat with a new sample'];
            yield "$name, by status" => [$page, $rows, $post + ['sSearch' => 'inactive'], 'Repeat the test'];
        }
    }

    /** @param array<string, string> $post */
    #[RunInSeparateProcess]
    #[DataProvider('searches')]
    public function testASearchListsTheRowsThatMatch(string $page, string $rows, array $post, string $found): void
    {
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ListingSortProbe::tablesFor($page));
        LegacyAppHarness::withSession(['roleId' => 1]);
        $db->rawQuery($rows);

        [$json, $body] = ListingSortProbe::post($page, $post);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertSame(1, (int) $json['iTotalRecords'], $body);
        self::assertStringContainsString($found, $body);
    }
}
