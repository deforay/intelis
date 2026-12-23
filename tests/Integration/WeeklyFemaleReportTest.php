<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The weekly VL report for women counts a result once: as suppressed, or as not
 * suppressed. Its export runs the same query.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class WeeklyFemaleReportTest extends TestCase
{
    private const string PAGE = '/vl/program-management/get-vl-weekly-female-report.php';

    #[RunInSeparateProcess]
    public function testEachResultIsInOneOfTheTwoColumns(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(
            TestRun::database('intelis_weekly_female_test'),
            ListingSortProbe::tablesFor(self::PAGE)
        );
        try {
            LegacyAppHarness::seedDefaults('r_sample_status');
            LegacyAppHarness::withSession(['roleId' => 1]);
            $db->insert('facility_details', ['facility_id' => 1, 'facility_name' => 'Clinic', 'status' => 'active']);
            // Each group of women the report has, with its suppressed and other results.
            $groups = [
                [['patient_age_in_years' => 30, 'is_patient_pregnant' => 'yes'], 3, 1],
                [['patient_age_in_years' => 30, 'is_patient_breastfeeding' => 'yes'], 4, 2],
                // A baby's age is known: it is 0.
                [['patient_age_in_years' => 0], 5, 3],
                [['patient_age_in_years' => null], 6, 4],
            ];
            $id = 0;
            foreach ($groups as [$group, $suppressed, $not]) {
                $categories = [
                    ...array_fill(0, $suppressed, 'suppressed'),
                    ...array_fill(0, $not, 'not suppressed'),
                ];
                foreach ($categories as $category) {
                    $id++;
                    $db->insert('form_vl', $group + [
                        'vl_sample_id' => $id, 'unique_id' => "u$id", 'sample_code' => "VL$id", 'facility_id' => 1,
                        'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1, 'result_status' => ACCEPTED,
                        'patient_gender' => 'female', 'result' => '20', 'vl_result_category' => $category,
                        'sample_tested_datetime' => '2026-12-01 10:00:00',
                        'last_modified_datetime' => '2026-12-01 10:00:00',
                    ]);
                }
            }

            ListingSortProbe::post(self::PAGE, ListingSortProbe::FIRST_COLUMN_SORT);
            $row = $db->rawQueryOne($_SESSION['vlStatisticsFemaleQuery']);

            $expected = [
                'pregSuppressed' => 3, 'pregNotSuppressed' => 1,
                'bfsuppressed' => 4, 'bfNotSuppressed' => 2,
                'gt15suppressedF' => 7, 'gt15NotSuppressedF' => 3,
                'lt15suppressed' => 5, 'lt15NotSuppressed' => 3,
                'ltUnKnownAgesuppressed' => 6, 'ltUnKnownAgeNotSuppressed' => 4,
            ];
            self::assertEquals($expected, array_map(intval(...), array_intersect_key($row, $expected)));
        } finally {
            LegacyAppHarness::shutdown();
        }
    }
}
