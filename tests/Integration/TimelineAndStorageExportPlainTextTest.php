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

/**
 * The Patient Test History and VL storage exports write stored text as the lab
 * typed it: decoded once, never twice, never not at all.
 *
 * The web forms store < > & as &lt; &gt; &amp;. A lab that typed "&lt;20" has
 * "&amp;lt;20" stored. Decoded once it reads "&lt;20" again. The timeline
 * export decoded the result in PatientTimelineUtility and then again in the
 * sheet, so it wrote "<20". The storage export did not decode at all, so a
 * sample ID typed "LAB&1" read "LAB&amp;1". Rack, box and position are integer
 * columns, so only the sample ID and status there can hold such text.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TimelineAndStorageExportPlainTextTest extends TestCase
{
    private const DATABASE = 'intelis_timeline_storage_export_test';

    private const PATIENT = 'ART-PLAIN-1';

    // What the lab typed, and what the forms stored.
    private const RESULT_TYPED = '&lt;20 copies';
    private const RESULT_STORED = '&amp;lt;20 copies';
    private const FACILITY_TYPED = 'Smith & Sons <North>';
    private const FACILITY_STORED = 'Smith &amp; Sons &lt;North&gt;';
    private const CODE_TYPED = 'LAB&1 <A>';
    private const CODE_STORED = 'LAB&amp;1 &lt;A&gt;';

    private static function database(): string
    {
        return TestRun::database(self::DATABASE);
    }

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'database' => ['db' => self::database()],
                'modules' => ['vl' => true],
            ]);
        }
        $db = LegacyAppHarness::boot(self::database(), [
            'r_sample_status', 'form_vl', 'facility_details', 'r_vl_sample_type', 'r_vl_test_reasons',
            'r_vl_sample_rejection_reasons', 'lab_storage', 'lab_storage_history', 'roles', 'user_details',
            'system_config', 'global_config',
        ]);
        LegacyAppHarness::withSession(['userId' => 'u-1', 'roleId' => 1]);

        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name, status) VALUES (7, 'Accepted', 'active')");
        $db->insert('facility_details', [
            'facility_id' => 1, 'facility_name' => self::FACILITY_STORED, 'facility_type' => 1, 'status' => 'active',
        ]);
        $db->insert('facility_details', [
            'facility_id' => 2, 'facility_name' => 'Central Lab', 'facility_type' => 2, 'status' => 'active',
        ]);
        $db->insert('form_vl', [
            'unique_id' => 'u-plain-1',
            'sample_code' => self::CODE_STORED,
            'patient_art_no' => self::PATIENT,
            'facility_id' => 1,
            'lab_id' => 2,
            'result_status' => 7,
            'result' => self::RESULT_STORED,
            'sample_collection_date' => date('Y-m-d H:i:s', strtotime('-2 days')),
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

    /** @return list<list<mixed>> every row of the first sheet of the file behind the token */
    private static function sheetBehind(string $token): array
    {
        $file = DownloadTokenUtility::resolve(trim($token), $reason);
        self::assertNotNull($file, "no file behind the export's token ($reason): $token");

        $reader = new Reader();
        $reader->open($file);
        $rows = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
                break;
            }
        } finally {
            $reader->close();
            unlink($file);
        }

        return $rows;
    }

    #[RunInSeparateProcess]
    public function testTheTimelineExportDecodesTheResultOnce(): void
    {
        // The export runs at once only when the tab has counted this patient.
        $_SESSION['patientTimelineCounts'] = [self::PATIENT => 1];

        $rows = self::sheetBehind($this->drive('/reports/patient-timeline-export.php', ['patientId' => self::PATIENT]));

        $headingAt = array_search('Test History', array_column($rows, 0), true);
        self::assertNotFalse($headingAt, 'no test history in the sheet');
        [$headings, $sample] = [$rows[$headingAt + 1], $rows[$headingAt + 2]];

        self::assertSame(self::RESULT_TYPED, $sample[array_search('Result', $headings, true)]);
        self::assertSame(self::FACILITY_TYPED, $sample[array_search('Facility', $headings, true)]);
        self::assertSame(self::CODE_TYPED, $sample[array_search('Sample ID', $headings, true)]);
        self::assertSame(self::FACILITY_TYPED, $rows[1][array_search('Facilities', $rows[0], true)]);
    }

    #[RunInSeparateProcess]
    public function testTheTimelinePageShowsTheResultAsTyped(): void
    {
        // The page escapes what it shows, so it gets the result decoded once too.
        $json = json_decode($this->drive('/reports/get-patient-timeline.php', [
            'action' => 'timeline', 'patientId' => self::PATIENT,
        ]), true);

        self::assertSame(self::RESULT_TYPED, $json['events'][0]['result'] ?? null);
        self::assertSame('HIV Viral Load', $json['types']['vl'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testTheStorageExportWritesTheSampleIdAsTyped(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('lab_storage', [
            'storage_id' => 'fr-1', 'storage_code' => 'FREEZER-1', 'lab_id' => 2, 'storage_status' => 'active',
        ]);
        $db->insert('lab_storage_history', [
            'sample_unique_id' => 'u-plain-1',
            'freezer_id' => 'fr-1',
            'volume' => 1,
            'rack' => 3,
            'box' => 4,
            'position' => 5,
            'sample_status' => 'Added',
            'updated_datetime' => date('Y-m-d H:i:s'),
        ]);

        $this->drive('/vl/program-management/get-storage-report-details.php', [
            'reportType' => 'storageData', 'freezerId' => 'fr-1',
            'iDisplayStart' => 0, 'iDisplayLength' => 25, 'sEcho' => 1, 'sSearch' => '',
        ]);
        self::assertNotEmpty($_SESSION['storageDataQuery'] ?? '', 'the listing stored no query');

        $rows = self::sheetBehind($this->drive('/vl/program-management/storage-data-to-excel.php', []));

        self::assertCount(2, $rows, 'a heading row and one sample');
        [$headings, $sample] = $rows;
        self::assertSame(self::CODE_TYPED, $sample[array_search('Sample ID', $headings, true)]);
        self::assertSame(3, $sample[array_search('Rack', $headings, true)]);
    }
}
