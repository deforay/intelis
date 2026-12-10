<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\SampleRejectionUtility;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;

/**
 * The VL Sample Rejection report's listing, driven the way the page drives it.
 *
 * The incident: the listing INNER JOINed the reason table, so a rejection whose
 * reason id the STS had never seen vanished from the table while the chart above
 * it still counted it. 28 rows were shown under a total of 417.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class VlSampleRejectionListingTest extends TestCase
{
    private const DATABASE = 'intelis_vl_rejection_listing_test';

    private const PAGE = '/vl/program-management/get-sample-rejection-report.php';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'form_vl', 'facility_details', 'r_vl_sample_type', 'batch_details', 'r_vl_art_regimen',
            'r_vl_sample_rejection_reasons', 'r_recommended_corrective_actions', 'r_implementation_partners',
            'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['userId' => 'u-1', 'roleId' => 1]);

        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES (4, 'Rejected'), (7, 'Accepted')"
        );
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type, status)
             VALUES (1, 'Riverside Clinic', 1, 'active'), (2, 'Central Lab', 2, 'active')"
        );
        $db->rawQuery(
            "INSERT INTO r_vl_sample_rejection_reasons
                (rejection_reason_id, rejection_reason_name, rejection_type, rejection_reason_status)
             VALUES (3, 'Haemolysed sample', 'general', 'active')"
        );

        $rows = [
            // A rejection with a reason this server knows.
            ['REJ-KNOWN', 'yes', REJECTED, 3],
            // A reason id minted by a lab, which this server has no row for.
            ['REJ-UNKNOWN', 'yes', REJECTED, 9999],
            // Not a rejection: must not be listed.
            ['ACCEPTED', 'no', ACCEPTED, null],
        ];
        foreach ($rows as $i => [$code, $flag, $status, $reason]) {
            $db->insert('form_vl', [
                'vl_sample_id' => $i + 1,
                'unique_id' => "u-$code",
                'sample_code' => $code,
                'facility_id' => 1,
                'lab_id' => 2,
                'is_sample_rejected' => $flag,
                'result_status' => $status,
                'reason_for_sample_rejection' => $reason,
                'sample_collection_date' => '2026-10-01 09:00:00',
            ]);
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testARejectionWhoseReasonIsUnknownIsListedAndLabelled(): void
    {
        $request = LegacyAppHarness::withPost([
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 1, 'sSearch' => '',
            'rjtSampleCollectionDate' => '',
        ], self::PAGE);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $json = json_decode((string) $handler->handle($request)->getBody(), true, 512, JSON_THROW_ON_ERROR);

        // Both rejections listed, the accepted sample not. The total matches the rows.
        $codes = array_column($json['aaData'], 0);
        sort($codes);
        self::assertSame(['REJ-KNOWN', 'REJ-UNKNOWN'], $codes);
        self::assertSame(2, (int) $json['iTotalRecords']);

        // The reason column: the known reason by name, the unknown one named rather than blank.
        $reasonByCode = array_column(
            array_map(static fn(array $row): array => [$row[0], $row[7]], $json['aaData']),
            1,
            0
        );
        self::assertSame('Haemolysed sample', $reasonByCode['REJ-KNOWN']);
        self::assertSame(SampleRejectionUtility::reasonLabel(null), $reasonByCode['REJ-UNKNOWN']);
        self::assertNotSame('', trim((string) $reasonByCode['REJ-UNKNOWN']));
    }
}
