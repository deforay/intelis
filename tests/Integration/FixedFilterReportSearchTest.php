<?php

declare(strict_types=1);

namespace Tests\Integration;

use OpenSpout\Reader\XLSX\Reader;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\ListingSortProbe;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * A report such as "positive results only" finds its samples by code, and a sample
 * outside the report whose code starts with the text does not hide the ones in it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FixedFilterReportSearchTest extends TestCase
{
    private const string VL_TAT = '/vl/program-management/get-vl-sample-tat-details.php';
    private const string VL_TAT_EXPORT = '/vl/program-management/vl-sample-tat-details-export-in-excel.php';

    /** The lists whose first column is a check box. */
    private const array CHECK_BOX_FIRST = [
        '/covid-19/results/get-results-for-print.php', '/eid/results/get-eid-result-status.php',
    ];

    private const int LAB = 801;
    private const int CLINIC = 802;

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

    /**
     * Each report with its table, what puts a sample in it, and what keeps one out.
     *
     * @return iterable<string, array{string, string, array<string, mixed>, list<array<string, mixed>>}>
     */
    public static function reports(): iterable
    {
        $noLab = ['lab_id' => null];
        $noClinic = ['facility_id' => null];
        // An id that names nothing, as MySQL stores an empty value outside strict mode.
        $badLab = ['lab_id' => 0];
        $badClinic = ['facility_id' => 0];
        $badStatus = ['result_status' => 0];
        $waiting = ['result_status' => RECEIVED_AT_TESTING_LAB];
        $rejected = ['is_sample_rejected' => 'yes'];
        $printed = ['result' => 'positive', 'result_printed_datetime' => '2026-03-06 09:00:00'];
        $reports = [
            '/cd4/management/get-cd4-below-200-results.php' =>
                ['form_cd4', ['cd4_result' => '150'], [['cd4_result' => '600'], $waiting]],
            '/cd4/management/get-result-not-available.php' =>
                ['form_cd4', $waiting, [['cd4_result' => '150'], $badStatus]],
            '/covid-19/management/get-positive-covid-19-result-details.php' =>
                ['form_covid19', ['result' => 'positive'], [$waiting]],
            '/covid-19/results/get-results-for-print.php' =>
                ['form_covid19', $printed, [$noLab, $noClinic, $badLab, $badClinic, $badStatus]],
            '/covid-19/management/get-result-not-available.php' =>
                ['form_covid19', $waiting, [['result' => 'positive'], $badStatus]],
            '/eid/management/get-data-export.php' =>
                ['form_eid', ['result' => 'positive'], [$noLab, $noClinic, $badLab, $badClinic, $waiting]],
            '/eid/management/get-sample-rejection-report.php' =>
                ['form_eid', $rejected, [['is_sample_rejected' => 'no'], $noLab, $badLab]],
            '/eid/management/get-positive-eid-result-details.php' =>
                ['form_eid', ['result' => 'positive'], [
                    ['result' => 'negative'], $noLab, $noClinic, $badLab, $badClinic,
                ]],
            '/eid/management/get-eid-sample-tat-details.php' =>
                ['form_eid', ['result' => 'positive'], [
                    ['result' => ''], ['sample_tested_datetime' => null], $badStatus,
                ]],
            '/eid/management/get-result-not-available.php' =>
                ['form_eid', $waiting, [['result' => 'positive'], $noLab, $badLab, $badStatus]],
            '/eid/results/get-eid-result-status.php' =>
                ['form_eid', ['result' => 'positive'], [['result' => ''], $noClinic, $badClinic, $badStatus]],
            '/hepatitis/management/get-positive-hepatitis-result-details.php' =>
                ['form_hepatitis', ['hbv_vl_count' => 'positive'], [['hbv_vl_count' => 'negative'], $waiting]],
            '/hepatitis/management/get-result-not-available.php' =>
                ['form_hepatitis', $waiting, [['hcv_vl_count' => 'positive'], $badStatus]],
            '/tb/management/get-result-not-available.php' =>
                ['form_tb', $waiting, [['result' => 'positive'], $badStatus]],
            '/vl/program-management/get-data-export.php' =>
                ['form_vl', ['result' => '5000'], [['reason_for_vl_testing' => 9999], $noLab, $badLab, $waiting]],
            '/vl/program-management/get-sample-rejection-report.php' =>
                ['form_vl', $rejected, [
                    ['is_sample_rejected' => 'no'], ['reason_for_vl_testing' => 9999], $noLab, $badLab,
                ]],
            '/vl/program-management/get-high-vl-result-details.php' =>
                ['form_vl', ['result' => '5000', 'vl_result_category' => 'not suppressed'], [
                    ['vl_result_category' => 'suppressed'], ['reason_for_vl_testing' => 9999], $noLab, $noClinic,
                    $badLab, $badClinic,
                ]],
            '/vl/program-management/get-result-not-available.php' =>
                ['form_vl', $waiting, [['result' => '5000'], $noLab, $badLab]],
            '/vl/program-management/get-vl-monitoring-result-details.php' =>
                ['form_vl', ['result' => '5000'], [['result' => ''], ['reason_for_vl_testing' => 9999]]],
            self::VL_TAT =>
                ['form_vl', ['result' => '5000'], [['result' => ''], ['sample_tested_datetime' => null]]],
        ];
        foreach ($reports as $page => $report) {
            yield $page => [$page, ...$report];
        }
    }

    /**
     * @param array<string, mixed> $inside
     * @param list<array<string, mixed>> $outside
     */
    #[RunInSeparateProcess]
    #[DataProvider('reports')]
    public function testASampleOutsideTheReportHidesNone(
        string $page,
        string $table,
        array $inside,
        array $outside
    ): void {
        self::boot($page);
        self::sample($table, 'X123', $inside);
        foreach ($outside as $i => $columns) {
            self::sample($table, "1234$i", $columns + $inside);
        }

        self::assertSame(['X123'], self::found($page, '123'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function turnaroundLists(): iterable
    {
        yield 'EID' => ['/eid/management/get-eid-sample-tat-details.php', 'form_eid'];
        yield 'VL' => [self::VL_TAT, 'form_vl'];
    }

    /**
     * These lists also search the External Sample ID.
     * Another sample whose code starts with the text must not hide the one asked for.
     */
    #[RunInSeparateProcess]
    #[DataProvider('turnaroundLists')]
    public function testAnExternalSampleIdIsFoundNextToACodeThatStartsTheSame(string $page, string $table): void
    {
        self::boot($page);
        self::sample($table, 'S1', ['result' => '5000', 'external_sample_code' => '10025']);
        self::sample($table, '100257', ['result' => '5000']);

        self::assertEqualsCanonicalizing(['S1', '100257'], self::found($page, '10025'));
    }

    /** @return iterable<string, array{array<string, array<string, mixed>>, string, string}> */
    public static function turnaroundExports(): iterable
    {
        $noBatch = ['sample_batch_id' => null];
        $notTestedYet = ['sample_tested_datetime' => '2099-01-01 00:00:00'];
        yield 'found by the start of its code' => [['12345' => [], 'X123' => [], '12346' => $noBatch], '123', '12345'];
        yield 'a date the table leaves out' => [['12345' => $notTestedYet, 'X123' => []], '123', 'X123'];
        yield 'a date the table leaves out, without a search' => [
            ['12345' => $notTestedYet, 'X123' => []], '', 'X123',
        ];
    }

    /**
     * The table binds the values of its filters, and the quick search needs them too.
     * Its export has the sample the table shows.
     *
     * @param array<string, array<string, mixed>> $samples
     */
    #[RunInSeparateProcess]
    #[DataProvider('turnaroundExports')]
    public function testTheVlTurnaroundExportHasTheSampleOnTheScreen(
        array $samples,
        string $text,
        string $shown
    ): void {
        self::boot(self::VL_TAT);
        LegacyAppHarness::db()->insert('batch_details', [
            'batch_id' => 7, 'batch_code' => 'BT2026', 'test_type' => 'vl', 'machine' => '',
            'request_created_datetime' => '2026-03-02 09:00:00',
        ]);
        foreach ($samples as $code => $columns) {
            self::sample('form_vl', (string) $code, $columns + ['result' => '5000', 'sample_batch_id' => 7]);
        }
        $filters = [
            'batchCode' => 'BT2026', 'labName' => self::LAB, 'sampleCollectionDate' => '01-Mar-2026 to 31-Mar-2026',
        ];

        self::assertSame([$shown], self::found(self::VL_TAT, $text, $filters));

        [, $file] = ListingSortProbe::post(self::VL_TAT_EXPORT, ['sSearch' => $text] + $filters);
        self::assertSame([$shown], self::codesIn(TEMP_PATH . '/' . urldecode($file), array_keys($samples)));
    }

    /**
     * @param list<int|string> $codes
     * @return list<string> those of the codes in the first column of the workbook
     */
    private static function codesIn(string $file, array $codes): array
    {
        self::assertFileExists($file);
        $reader = new Reader();
        $reader->open($file);
        $column = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $column[] = (string) ($row->toArray()[0] ?? '');
            }
        }
        $reader->close();
        unlink($file);
        return array_values(array_intersect($column, array_map(strval(...), $codes)));
    }

    private static function boot(string $page): void
    {
        $db = LegacyAppHarness::boot(
            TestRun::database('intelis_fixed_filter_report_test'),
            array_values(array_unique([...ListingSortProbe::tablesFor($page), 'r_sample_status', 'batch_details']))
        );
        LegacyAppHarness::seedDefaults('r_sample_status');
        LegacyAppHarness::withSession(['roleId' => 1]);
        foreach ([self::LAB => 2, self::CLINIC => 1] as $id => $type) {
            $db->insert('facility_details', [
                'facility_id' => $id, 'facility_name' => "Site $id", 'facility_type' => $type, 'status' => 'active',
                'vlsm_instance_id' => 'probe',
            ]);
        }
    }

    /** @param array<string, mixed> $columns */
    private static function sample(string $table, string $code, array $columns): void
    {
        LegacyAppHarness::db()->insert($table, $columns + ($table === 'form_tb' ? ['sample_code_key' => 1] : []) + [
            'sample_code' => $code, 'unique_id' => "u$code", 'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1,
            'facility_id' => self::CLINIC, 'lab_id' => self::LAB, 'result_status' => ACCEPTED,
            'sample_collection_date' => '2026-03-02 09:00:00', 'sample_tested_datetime' => '2026-03-05 09:00:00',
        ]);
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<string> the codes the report lists
     */
    private static function found(string $page, string $text, array $filters = []): array
    {
        [$json, $body] = ListingSortProbe::post(
            $page,
            ['sSearch' => $text] + $filters + ListingSortProbe::FIRST_COLUMN_SORT
        );
        self::assertIsArray($json, "Page did not return JSON: $body");
        return array_column($json['aaData'], in_array($page, self::CHECK_BOX_FIRST, true) ? 1 : 0);
    }
}
