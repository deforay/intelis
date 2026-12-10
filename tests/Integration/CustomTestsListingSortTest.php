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
 * The Other Lab Tests test categories list, sent a sort on a column it does not have.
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
final class CustomTestsListingSortTest extends TestCase
{
    private const DATABASE = 'intelis_customs_listing_sort_test';

    private const PAGE = '/generic-tests/configuration/test-categories/get-test-categories-helper.php';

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
            'r_generic_test_categories',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);
        $db->rawQuery(
            "INSERT INTO r_generic_test_categories (test_category_name, test_category_status, updated_datetime)
             VALUES ('SORTPROBE', 'active', NOW())"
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
                '/generic-tests/configuration/get-test-type-details.php',
                '/generic-tests/configuration/sample-rejection-reasons/get-generic-sample-rejection-reasons-helper.php',
                '/generic-tests/configuration/sample-types/get-generic-sample-type-helper.php',
                '/generic-tests/configuration/symptoms/get-symptoms-helper.php',
                '/generic-tests/configuration/test-categories/get-test-categories-helper.php',
                '/generic-tests/configuration/test-failure-reasons/get-test-failure-reason-helper.php',
                '/generic-tests/configuration/test-methods/get-test-methods-helper.php',
                '/generic-tests/configuration/test-result-units/get-test-result-units-helper.php',
                '/generic-tests/configuration/testing-reasons/get-testing-reason-helper.php',
                '/generic-tests/results/get-generic-failed-results-details.php',
                '/generic-tests/results/get-generic-results-for-approval.php',
                '/generic-tests/results/get-generic-referral-details.php',
            ],
            [
                '/generic-tests/results/get-generic-failed-results-details.php',
                '/generic-tests/results/get-generic-referral-details.php',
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
