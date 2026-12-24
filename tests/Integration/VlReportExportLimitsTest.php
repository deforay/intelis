<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\DownloadTokenUtility;
use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * The VL monitoring export and the weekly VL export count only the samples the
 * filters ask for and the user may see, as the lists on their pages do.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class VlReportExportLimitsTest extends TestCase
{
    private const string FOLDER = '/vl/program-management/';

    private const string LIST = 'get-vl-monitoring-result-details.php';

    private const string PERIOD = '05-Mar-2026 to 20-Mar-2026';

    /** Clinic, lab, samples. Each sum of these counts names its groups. A sample is tested after that many days. */
    private const array GROUPS = [[1, 5, 1], [1, 6, 2], [2, 5, 4], [2, 6, 8]];

    private const array LAB_USER = [
        'roleId' => 4, 'accessType' => 'testing-lab', 'labId' => 5, 'instance' => ['type' => 'remoteuser'],
    ];

    private static int $listed = 0;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_vl_export_limits_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'modules' => ['vl' => true]]);
        }
        $list = ListingSortProbe::tablesFor(self::FOLDER . self::LIST);
        $db = LegacyAppHarness::boot($database, [...$list, 'geographical_divisions']);
        LegacyAppHarness::seedDefaults('r_sample_status');
        $db->insert('r_vl_sample_type', ['sample_id' => 1, 'sample_name' => 'Plasma', 'status' => 'active']);
        foreach ([10 => 'North', 11 => 'South', 20 => 'Hill', 21 => 'Lake'] as $id => $name) {
            $db->insert('geographical_divisions', ['geo_id' => $id, 'geo_name' => $name]);
        }
        $facilities = [[1, 'Clinic A', 10, 20], [2, 'Clinic B', 11, 21], [5, 'Lab A', 10, 20], [6, 'Lab B', 10, 20]];
        foreach ($facilities as [$id, $name, $state, $district]) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => $name, 'facility_code' => "F$id", 'status' => 'active',
                'facility_state_id' => $state, 'facility_district_id' => $district,
            ]);
        }
        $id = 0;
        // Two samples outside the period, in its month: one before it and one after it
        $groups = [...self::GROUPS, [1, 5, 1, '2026-03-04'], [2, 6, 1, '2026-03-21']];
        foreach ($groups as $group) {
            [$clinic, $lab, $count] = $group;
            $collected = $group[3] ?? '2026-03-10';
            $tested = [
                'result' => '5', 'vl_result_category' => 'suppressed',
                'sample_tested_datetime' => date('Y-m-d', strtotime("$collected +$count days")) . ' 10:00:00',
            ];
            foreach ([...array_fill(0, $count, $tested), ...array_fill(0, $count, [])] as $result) {
                $id++;
                self::assertNotFalse($db->insert('form_vl', $result + [
                    'vl_sample_id' => $id, 'unique_id' => "u$id", 'sample_code' => "VL$id", 'facility_id' => $clinic,
                    'lab_id' => $lab, 'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1,
                    'result_status' => ACCEPTED, 'specimen_type' => 1, 'patient_age_in_years' => 30,
                    'sample_collection_date' => "$collected 10:00:00",
                ]), $db->getLastError());
            }
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    #[RunInSeparateProcess]
    public function testTheMonitoringListShowsThePatientsName(): void
    {
        LegacyAppHarness::withSession(['roleId' => 1]);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET patient_first_name = '<b>Ama</b>', patient_middle_name = 'K',
                patient_last_name = 'Doe &amp; Son', patient_art_no = '<i>P1</i>'"
        );

        [$json, $body] = ListingSortProbe::post(
            self::FOLDER . self::LIST,
            ListingSortProbe::FIRST_COLUMN_SORT
        );

        self::assertIsArray($json, $body);
        self::assertNotEmpty($json['aaData']);
        self::assertSame(['&lt;i&gt;P1&lt;/i&gt;'], array_values(array_unique(array_column($json['aaData'], 2))));
        self::assertSame(
            ['&lt;b&gt;Ama&lt;/b&gt; K Doe &amp; Son'],
            array_values(array_unique(array_column($json['aaData'], 3)))
        );
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, int, int}> */
    public static function monitoring(): iterable
    {
        // Session, filters, samples counted, average days to the test
        yield 'everything' => [['roleId' => 1], [], 15, 6];
        yield 'one lab' => [['roleId' => 1], ['facilityName' => '6'], 10, 7];
        yield 'one province' => [['roleId' => 1], ['state' => '10'], 3, 2];
        yield 'one district' => [['roleId' => 1], ['district' => '21'], 12, 7];
        yield 'a user of some facilities' => [['roleId' => 4, 'facilityMap' => '1'], [], 3, 2];
        yield 'a user of one lab' => [self::LAB_USER, [], 5, 3];
    }

    #[RunInSeparateProcess]
    #[DataProvider('monitoring')]
    public function testEveryQuestionOfTheMonitoringExport(array $session, array $filters, int $count, int $days): void
    {
        $rows = self::monitoringExport($session, $filters);

        $answers = [];
        foreach ($rows as $row) {
            $cells = array_values(array_filter($row, static fn($v): bool => $v !== '' && $v !== null));
            $question = (string) ($cells[0] ?? '');
            if (in_array($question, ['Q1', '25+', 'Q2', 'Q2.1', 'Q3', 'Q7'], true)) {
                // The answer is the first number of the row
                $numbers = array_values(array_filter($cells, is_int(...)));
                $answers[$question] = $numbers[0] ?? null;
            }
        }

        $expected = ['Q1' => $count, '25+' => $count, 'Q2' => $count, 'Q2.1' => $count, 'Q3' => $days, 'Q7' => $count];
        self::assertSame($expected, $answers);
        self::assertSame($count, self::$listed, 'the rows of the list');
    }

    #[RunInSeparateProcess]
    public function testTheMonitoringExportNamesTheProvinceAndTheDistrict(): void
    {
        $rows = self::monitoringExport(['roleId' => 1], ['state' => '10', 'district' => '20']);

        $text = implode(' ', array_filter(array_merge(...$rows), is_string(...)));
        self::assertStringContainsString('Region/Province/State:North', $text);
        self::assertStringContainsString('District/County:Hill', $text);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, array<string, int>}> */
    public static function weekly(): iterable
    {
        yield 'everything' => [['roleId' => 1], [], ['Clinic A' => 3, 'Clinic B' => 12]];
        yield 'one lab' => [['roleId' => 1], ['lab' => '6'], ['Clinic A' => 2, 'Clinic B' => 8]];
        yield 'a user of some facilities' => [['roleId' => 4, 'facilityMap' => '1'], [], ['Clinic A' => 3]];
        yield 'a user of one lab' => [self::LAB_USER, [], ['Clinic A' => 1, 'Clinic B' => 4]];
    }

    #[RunInSeparateProcess]
    #[DataProvider('weekly')]
    public function testTheWeeklyExport(array $session, array $filters, array $expected): void
    {
        $rows = self::export('generate-vl-weekly-report-excel.php', $session, $filters + [
            'reportedDate' => '11-Mar-2026 to 18-Mar-2026',
        ]);

        $suppressed = [];
        foreach ($rows as $row) {
            if (str_starts_with((string) ($row[3] ?? ''), 'Clinic')) {
                $suppressed[$row[3]] = ($suppressed[$row[3]] ?? 0) + (int) $row[16];
            }
        }
        ksort($suppressed);

        self::assertSame($expected, $suppressed);
    }

    #[RunInSeparateProcess]
    public function testTheMonitoringListShowsAResultAsText(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE form_vl SET result = '<b>5</b>' WHERE lab_id = 5");
        $db->rawQuery("UPDATE form_vl SET result = '&lt; 20' WHERE lab_id = 6");
        LegacyAppHarness::withSession(['roleId' => 1]);
        [$shown] = ListingSortProbe::post(self::FOLDER . self::LIST, ListingSortProbe::FIRST_COLUMN_SORT);

        $results = array_values(array_unique(array_column($shown['aaData'], 8)));
        sort($results);
        self::assertSame(['&lt; 20', '&lt;b&gt;5&lt;/b&gt;'], $results);
    }

    /** @return list<list<mixed>> the export of what the list shows: Q1 counts the rows of the list */
    private static function monitoringExport(array $session, array $filters): array
    {
        $post = $filters + ['sampleCollectionDate' => self::PERIOD];
        LegacyAppHarness::withSession($session + ['userId' => 'u-1']);
        [$shown] = ListingSortProbe::post(self::FOLDER . self::LIST, $post + ListingSortProbe::FIRST_COLUMN_SORT);
        self::assertSame(['5'], array_values(array_unique(array_column($shown['aaData'], 8))), 'the Result column');
        self::$listed = (int) $shown['iTotalRecords'];

        return self::export('vl-monitoring-export-in-excel.php', $_SESSION, $post);
    }

    /** @return list<list<mixed>> the rows of every sheet of the exported file */
    private static function export(string $page, array $session, array $post): array
    {
        LegacyAppHarness::withSession($session + ['userId' => 'u-1']);
        $request = LegacyAppHarness::withPost($post, self::FOLDER . $page);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        $token = trim((string) $handler->handle($request)->getBody());
        $file = DownloadTokenUtility::resolve($token, $reason);
        self::assertNotNull($file, "no file behind the export's token ($reason): $token");

        $reader = new Reader();
        $reader->open($file);
        $rows = [];
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $rows[] = $row->toArray();
                }
            }
        } finally {
            $reader->close();
            unlink($file);
        }

        return $rows;
    }
}
