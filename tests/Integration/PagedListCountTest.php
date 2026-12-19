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
 * The list pages that counted their rows with SQL_CALC_FOUND_ROWS and
 * FOUND_ROWS() count through getDataAndCount(), which builds its own count
 * query from the page's. Each page still answers, and its count query runs:
 * a count it could not build would fail the page or report a total that is
 * not a number.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class PagedListCountTest extends TestCase
{
    private const DATABASE = 'intelis_paged_list_count_test';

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

    /** @return iterable<string, array{string}> */
    public static function pages(): iterable
    {
        $pages = [
            '/cd4/management/get-cd4-below-200-results.php',
            '/cd4/management/get-result-not-available.php',
            '/covid-19/management/get-covid-19-sample-tat-details.php',
            '/covid-19/management/get-positive-covid-19-result-details.php',
            '/covid-19/management/get-result-not-available.php',
            '/covid-19/management/get-sample-rejection-report.php',
            '/covid-19/reference/get-covid19-symptom-details.php',
            '/covid-19/reference/get-covid19-test-reasons-details.php',
            '/covid-19/results/covid-19-samples-for-manual-result-entry.php',
            '/covid-19/results/get-covid-19-result-status.php',
            '/covid-19/results/get-covid19-qc-data-list.php',
            '/covid-19/results/get-failed-results.php',
            '/eid/management/get-result-not-available.php',
            '/eid/management/get-sample-rejection-report.php',
            '/eid/reference/get-eid-test-reasons-helper.php',
            '/eid/results/eid-samples-for-manual-result-entry.php',
            '/eid/results/get-eid-result-status.php',
            '/eid/results/get-failed-results.php',
            '/facilities/get-facility-details.php',
            '/generic-tests/program-management/get-sample-tat-details.php',
            '/generic-tests/results/get-generic-failed-results-details.php',
            '/hepatitis/management/get-hepatitis-sample-tat-details.php',
            '/hepatitis/management/get-result-not-available.php',
            '/hepatitis/reference/get-hepatitis-comorbidities-details.php',
            '/hepatitis/reference/get-hepatitis-risk-factor-helper.php',
            '/hepatitis/reference/get-hepatitis-test-reasons-helper.php',
            '/hepatitis/results/get-failed-results.php',
        ];
        foreach ($pages as $page) {
            yield $page => [$page];
        }
    }

    #[RunInSeparateProcess]
    #[DataProvider('pages')]
    public function testEachPageCountsItsRows(string $page): void
    {
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), ListingSortProbe::tablesFor($page));
        LegacyAppHarness::withSession(['roleId' => 1]);

        [$json, $body] = ListingSortProbe::post($page, ListingSortProbe::FIRST_COLUMN_SORT);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertIsArray($json['aaData'] ?? null, $body);
        self::assertIsNumeric($json['iTotalRecords'] ?? null, $body);
        self::assertSame(count($json['aaData']), (int) $json['iTotalRecords'], $body);
        self::assertSame((int) $json['iTotalRecords'], (int) $json['iTotalDisplayRecords'], $body);
    }
}
