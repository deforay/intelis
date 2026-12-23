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

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The VL monitoring export counts each result in the age row its patient belongs to.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class VlMonitoringExportAgeRowsTest extends TestCase
{
    private const string PAGE = '/vl/program-management/vl-monitoring-export-in-excel.php';

    /** Years, months, suppressed results, other results. */
    private const array PATIENTS = [
        [0, null, 1, 2],
        [0, 0, 1, 0],
        [0, 7, 1, 0],
        [null, 11, 1, 1],
        [null, 12, 1, 0],
        [1, null, 1, 0],
        // The years win when both are filled in
        [9, 3, 1, 0],
        [10, null, 1, 0],
        [14, null, 1, 1],
        [15, null, 3, 2],
        [19, null, 1, 0],
        [20, null, 1, 0],
        [25, null, 1, 0],
        [null, null, 2, 1],
    ];

    /** Row label, suppressed results, other results. */
    private const array EXPECTED = [
        ['<1', 4, 3],
        ['1-9', 3, 0],
        ['10-14', 2, 1],
        ['<15(Subtotal)', 9, 4],
        ['15-19', 4, 2],
        ['20-24', 1, 0],
        ['15-24', 5, 2],
        ['25+', 1, 0],
        ['Not Specified', 2, 1],
    ];

    #[RunInSeparateProcess]
    public function testEachResultIsInTheRowOfItsAge(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_vl_monitoring_export_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'modules' => ['vl' => true]]);
        }
        $db = LegacyAppHarness::boot($database, [
            'r_sample_status', 'form_vl', 'facility_details', 'r_vl_sample_type', 'instruments',
            'roles', 'user_details', 'geographical_divisions', 'system_config', 'global_config',
        ]);
        try {
            LegacyAppHarness::seedDefaults('r_sample_status');
            LegacyAppHarness::withSession([
                'userId' => 'u-1', 'roleId' => 1, 'vlMonitoringResultQuery' => 'SELECT * FROM form_vl',
            ]);
            $db->insert('facility_details', ['facility_id' => 1, 'facility_name' => 'Clinic', 'status' => 'active']);
            $id = 0;
            foreach (self::PATIENTS as [$years, $months, $suppressed, $not]) {
                $categories = [
                    ...array_fill(0, $suppressed, 'suppressed'),
                    ...array_fill(0, $not, 'not suppressed'),
                ];
                foreach ($categories as $category) {
                    $id++;
                    self::assertNotFalse($db->insert('form_vl', [
                        'vl_sample_id' => $id, 'unique_id' => "u$id", 'sample_code' => "VL$id", 'facility_id' => 1,
                        'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1, 'result_status' => ACCEPTED,
                        'patient_age_in_years' => $years, 'patient_age_in_months' => $months,
                        'result' => '20', 'vl_result_category' => $category,
                        'sample_collection_date' => '2026-11-10 10:00:00',
                        'sample_tested_datetime' => '2026-11-12 10:00:00',
                    ]), $db->getLastError());
                }
            }

            $request = LegacyAppHarness::withPost(
                ['sampleCollectionDate' => '01-Nov-2026 to 30-Nov-2026'],
                self::PAGE
            );
            $handler = new LegacyRequestHandler($db, ContainerRegistry::get(CommonService::class));
            $rows = self::ageRows((string) $handler->handle($request)->getBody());

            self::assertSame(self::EXPECTED, $rows);
        } finally {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return list<array{string, int, int}> the age rows of the exported sheet */
    private static function ageRows(string $token): array
    {
        $file = DownloadTokenUtility::resolve(trim($token), $reason);
        self::assertNotNull($file, "no file behind the export's token ($reason): $token");
        $reader = new Reader();
        $reader->open($file);
        $rows = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $filled = array_filter($row->toArray(), static fn($v): bool => $v !== '' && $v !== null);
                    $values = array_values($filled);
                    $from = array_search('<1', $values, true);
                    if ($rows === [] && $from === false) {
                        continue;
                    }
                    $values = array_slice($values, (int) $from);
                    $rows[] = [(string) $values[0], (int) $values[1], (int) $values[2]];
                    if ($values[0] === 'Not Specified') {
                        break 2;
                    }
                }
            }
        } finally {
            $reader->close();
            unlink($file);
        }

        return $rows;
    }
}
