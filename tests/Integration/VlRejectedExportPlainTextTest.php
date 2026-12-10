<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\DownloadTokenUtility;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\REJECTED;

/**
 * The VL rejected-samples export writes stored text as the lab typed it.
 *
 * The web forms store < > & as &lt; &gt; &amp;. The export wrote those values
 * straight into the sheet, so a cell read "Below &lt;LDL &amp; repeat".
 *
 * Driven the way the page drives it: the listing stores its query in the
 * session, then the export replays that query into a workbook.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class VlRejectedExportPlainTextTest extends TestCase
{
    private const DATABASE = 'intelis_vl_rejected_export_test';

    private const STORED = 'Below &lt;LDL &amp; repeat';

    private const TYPED = 'Below <LDL & repeat';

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

        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (4, 'Rejected')");
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type, status)
             VALUES (1, 'Riverside Clinic', 1, 'active'), (2, 'Central Lab', 2, 'active')"
        );
        $db->insert('r_vl_sample_rejection_reasons', [
            'rejection_reason_id' => 3,
            'rejection_reason_name' => 'Haemolysed sample',
            'rejection_type' => 'general',
            'rejection_reason_status' => 'active',
        ]);
        // The sheet has no lab comments column, so the same stored text also goes
        // in the corrective action, which the sheet does write.
        $db->insert('r_recommended_corrective_actions', [
            'recommended_corrective_action_id' => 1,
            'test_type' => 'vl',
            'recommended_corrective_action_name' => self::STORED,
            'status' => 'active',
        ]);
        $db->insert('form_vl', [
            'unique_id' => 'u-rej-1',
            'sample_code' => 'REJ-1',
            'facility_id' => 1,
            'lab_id' => 2,
            'is_sample_rejected' => 'yes',
            'result_status' => REJECTED,
            'reason_for_sample_rejection' => 3,
            'recommended_corrective_action' => 1,
            'lab_tech_comments' => self::STORED,
            'sample_collection_date' => '2026-10-01 09:00:00',
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function drive(string $page, array $post): string
    {
        $request = LegacyAppHarness::withPost($post, $page);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));

        return (string) $handler->handle($request)->getBody();
    }

    /** @return list<list<mixed>> every row of the first sheet */
    private static function readSheet(string $file): array
    {
        $reader = new Reader();
        $reader->open($file);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
            break;
        }
        $reader->close();

        return $rows;
    }

    #[RunInSeparateProcess]
    public function testTheExportWritesStoredTextAsTyped(): void
    {
        $this->drive('/vl/program-management/get-sample-rejection-report.php', [
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 1, 'sSearch' => '',
            'rjtSampleCollectionDate' => '',
        ]);
        self::assertNotEmpty($_SESSION['rejectedViralLoadResult'] ?? '', 'the listing stored no query');

        $token = trim($this->drive(
            '/vl/program-management/vl-rejected-result-export-in-excel.php',
            ['patientInfo' => 'no']
        ));
        $file = DownloadTokenUtility::resolve($token, $reason);
        self::assertNotNull($file, "no file behind the export's token ($reason): $token");

        try {
            $rows = self::readSheet($file);
        } finally {
            unlink($file);
        }

        self::assertCount(2, $rows, 'a heading row and one sample');
        [$headings, $sample] = $rows;
        $cell = $sample[array_search('Recommended Corrective Action', $headings, true)];
        self::assertSame(self::TYPED, $cell);
        self::assertNotContains(self::STORED, $sample);
    }
}
