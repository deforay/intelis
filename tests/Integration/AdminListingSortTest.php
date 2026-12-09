<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Services\CommonService;
use App\Registries\ContainerRegistry;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The admin Test Results Report listing, sent a sort on a column it does not have.
 *
 * The page used to build ORDER BY in its own loop. A column number past the end
 * of the list, marked sortable, read an undefined key and sent "ORDER BY  ASC"
 * to MySQL. DataTableUtility::buildOrder() skips that column, so the page lists
 * its rows as if no sort was asked for.
 *
 * LegacyRequestHandler requires a page with require_once, so a process can drive
 * it once: every test runs in its own process and drives exactly once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AdminListingSortTest extends TestCase
{
    private const DATABASE = 'intelis_admin_listing_sort_test';

    private const TEST_RESULTS_REPORT = '/admin/monitoring/get-test-results-report.php';

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        // Referenced tables first: form_vl carries a foreign key to r_sample_status.
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'roles', 'facility_details', 'r_sample_status', 'batch_details', 'user_details',
            'r_vl_sample_rejection_reasons', 'instruments', 'form_vl',
            'activity_log', 'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['roleId' => 1]);

        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (7, 'Accepted')");
        $db->rawQuery(
            "INSERT INTO form_vl
                (vlsm_instance_id, unique_id, sample_code, result, result_status, sample_tested_datetime)
             VALUES ('test', '" . bin2hex(random_bytes(8)) . "', 'VLSORT01', '40', 7, NOW())"
        );
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testASortOnAColumnThatDoesNotExistListsTheRowsUnsorted(): void
    {
        $request = LegacyAppHarness::withPost([
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
            'testType' => 'vl',
            'iSortCol_0' => 99, 'bSortable_99' => 'true', 'iSortingCols' => 1,
        ], self::TEST_RESULTS_REPORT);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();

        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");
        self::assertSame(1, $json['iTotalRecords'], $body);
        self::assertSame('VLSORT01', $json['aaData'][0][0], $body);
    }

    /**
     * Column 11 is Rejection Reason. The page named it vl.rs.rejection_reason_name,
     * which MySQL reads as database vl, table rs: a click on that header gave a 500.
     */
    #[RunInSeparateProcess]
    public function testASortOnRejectionReasonListsTheRowsByReason(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "INSERT INTO r_vl_sample_rejection_reasons (rejection_reason_id, rejection_reason_name)
             VALUES (1, 'Alpha reason'), (2, 'Zeta reason')"
        );
        foreach (['VLREJ-A' => 1, 'VLREJ-Z' => 2] as $code => $reasonId) {
            $db->rawQuery(
                "INSERT INTO form_vl
                    (vlsm_instance_id, unique_id, sample_code, result_status, sample_tested_datetime,
                     is_sample_rejected, reason_for_sample_rejection)
                 VALUES ('test', '" . bin2hex(random_bytes(8)) . "', '$code', 7, NOW(), 'yes', $reasonId)"
            );
        }

        $request = LegacyAppHarness::withPost([
            'sEcho' => 1, 'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sSearch' => '',
            'testType' => 'vl',
            'iSortCol_0' => 11, 'bSortable_11' => 'true', 'sSortDir_0' => 'desc', 'iSortingCols' => 1,
        ], self::TEST_RESULTS_REPORT);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $body = (string) $handler->handle($request)->getBody();

        $json = json_decode($body, true);
        self::assertIsArray($json, "Endpoint did not return JSON: $body");
        self::assertSame(3, $json['iTotalRecords'], $body);
        self::assertSame(['VLREJ-Z', 'VLREJ-A', 'VLSORT01'], array_column($json['aaData'], 0), $body);
    }
}
