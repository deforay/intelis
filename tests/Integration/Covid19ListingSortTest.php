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
 * The COVID-19 symptoms list, sent a sort on a column it does not have.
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
final class Covid19ListingSortTest extends TestCase
{
    private const DATABASE = 'intelis_covid19_listing_sort_test';

    private const PAGE = '/covid-19/reference/get-covid19-symptom-details.php';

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
            'r_covid19_symptoms',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);
        $db->rawQuery("INSERT INTO r_covid19_symptoms (symptom_name, symptom_status) VALUES ('SORTPROBE', 'active')");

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
                '/covid-19/reference/get-covid19-qc-test-kits-helper.php',
                '/covid-19/reference/get-covid19-results-helper.php',
                '/covid-19/reference/get-covid19-comorbidities-details.php',
                '/covid-19/reference/get-covid19-symptom-details.php',
                '/covid-19/reference/get-covid19-test-reasons-details.php',
                '/covid-19/results/covid-19-samples-for-manual-result-entry.php',
                '/covid-19/results/get-covid-19-result-status.php',
                '/covid-19/results/get-covid19-qc-data-list.php',
                '/covid-19/results/get-failed-results.php',
                '/covid-19/results/get-record-confirmatory-tests.php',
                '/covid-19/results/get-results-for-print.php',
                '/covid-19/results/get-confirm-manifest-in-grid-helper.php',
            ],
            [
                '/covid-19/results/get-failed-results.php',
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
