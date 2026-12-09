<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

/**
 * The Other Lab Tests > Test Failure Reasons list, sorted and searched by its
 * code column.
 *
 * The page named that column test_reason_failure_code, but the table's column is
 * test_failure_reason_code. A click on the Code header, or any search, sent the
 * wrong name to MySQL and the list answered with a 500.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TestFailureReasonsListTest extends TestCase
{
    private const DATABASE = 'intelis_test_failure_reasons_list_test';

    private const PAGE = '/generic-tests/configuration/test-failure-reasons/get-test-failure-reason-helper.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), ListingSortProbe::tablesFor(self::PAGE));
        LegacyAppHarness::withSession(['roleId' => 1]);
        $db->rawQuery(
            "INSERT INTO r_generic_test_failure_reasons
                (test_failure_reason_code, test_failure_reason, test_failure_reason_status, updated_datetime)
             VALUES ('AAA1', 'Reagent expired', 'active', NOW()), ('ZZZ9', 'Power cut', 'active', NOW())"
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testTheListSortsByCode(): void
    {
        [$json, $body] = ListingSortProbe::post(self::PAGE, [
            'iSortCol_0' => 1, 'bSortable_1' => 'true', 'sSortDir_0' => 'desc', 'iSortingCols' => 1,
        ]);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertSame(['ZZZ9', 'AAA1'], array_column($json['aaData'], 1), $body);
    }

    #[RunInSeparateProcess]
    public function testASearchFindsTheReason(): void
    {
        [$json, $body] = ListingSortProbe::post(self::PAGE, [
            'sSearch' => 'Power', 'iSortCol_0' => 0, 'bSortable_0' => 'true', 'iSortingCols' => 1,
        ]);

        self::assertIsArray($json, "Page did not return JSON: $body");
        self::assertSame(['ZZZ9'], array_column($json['aaData'], 1), $body);
    }
}
