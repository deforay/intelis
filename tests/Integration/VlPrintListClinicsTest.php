<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The VL print list of a user with few clinics starts from those clinics. In date
 * order, MySQL passed a million samples of other clinics to fill one page. A user
 * with many clinics keeps the date order, which fills a page at once.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class VlPrintListClinicsTest extends TestCase
{
    private const string PAGE = '/vl/results/get-results-for-print.php';

    /** @return array<string, array{string, bool, list<string>}> */
    public static function clinicLists(): array
    {
        return [
            'one clinic' => ['1', true, ['VL0003', 'VL0001']],
            '30 clinics' => [implode(',', range(1, 30)), true, ['VL0003', 'VL0002', 'VL0001']],
            '31 clinics' => [implode(',', range(1, 31)), false, ['VL0003', 'VL0002', 'VL0001']],
            'all clinics' => ['', false, ['VL0004', 'VL0003', 'VL0002', 'VL0001']],
        ];
    }

    /** @param list<string> $codes the newest sample first */
    #[RunInSeparateProcess]
    #[DataProvider('clinicLists')]
    public function testOnlyAUserWithFewClinicsStartsFromTheClinics(
        string $clinics,
        bool $startsThere,
        array $codes
    ): void {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(
            TestRun::database('intelis_vl_print_list_clinics_test'),
            [...ListingSortProbe::tablesFor(self::PAGE), 'instruments']
        );
        try {
            LegacyAppHarness::seedDefaults('r_sample_status');
            LegacyAppHarness::withSession(['roleId' => 1, 'facilityMap' => $clinics]);
            foreach ([1 => 1, 2 => 2, 3 => 1, 4 => 99] as $id => $clinic) {
                $db->insert('form_vl', [
                    'vl_sample_id' => $id, 'unique_id' => "u$id", 'sample_code' => "VL000$id", 'result' => '20',
                    'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1, 'result_status' => ACCEPTED,
                    'facility_id' => $clinic, 'last_modified_datetime' => "2026-12-0$id 10:00:00",
                ]);
            }
            [$json, $body] = ListingSortProbe::post(self::PAGE, [
                'countLater' => '1', 'iDisplayLength' => '10', 'sColumns' => 'last_modified',
            ] + ListingSortProbe::FIRST_COLUMN_SORT);
            $page = $db->getLastQuery();
            self::assertIsArray($json, "Page did not return JSON: $body");

            preg_match_all('/VL000\d/', (string) json_encode($json['aaData']), $shown);
            self::assertSame($codes, array_values(array_unique($shown[0])));

            self::assertStringEndsWith('LIMIT 0,10', $page);
            self::assertSame($startsThere, str_contains($page, 'NO_ORDER_INDEX(vl last_modified_datetime)'));
            // MySQL ignores a hint that it cannot read, with a warning only.
            $db->mysqli()->query("EXPLAIN $page");
            $warnings = array_column($db->mysqli()->query('SHOW WARNINGS')->fetch_all(MYSQLI_ASSOC), 'Message', 'Code');
            // 1003 is the query as MySQL rewrote it. It names only the hints in effect.
            self::assertSame($startsThere, str_contains((string) $warnings[1003], 'NO_ORDER_INDEX('));
            self::assertStringContainsString('JOIN_PREFIX(', (string) $warnings[1003]);
            unset($warnings[1003]);
            self::assertSame([], $warnings);
        } finally {
            LegacyAppHarness::shutdown();
        }
    }
}
