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
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * A report such as "positive results only" finds its samples by code, and a sample
 * outside the report whose code starts with the text does not hide the ones in it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FixedFilterReportSearchTest extends TestCase
{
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
        $reports = [
            '/cd4/management/get-cd4-below-200-results.php' =>
                ['form_cd4', ['cd4_result' => '150'], [['cd4_result' => '600'], $waiting]],
            '/cd4/management/get-result-not-available.php' =>
                ['form_cd4', $waiting, [['cd4_result' => '150'], $badStatus]],
            '/covid-19/management/get-positive-covid-19-result-details.php' =>
                ['form_covid19', ['result' => 'positive'], [$waiting]],
            '/covid-19/management/get-result-not-available.php' =>
                ['form_covid19', $waiting, [['result' => 'positive'], $badStatus]],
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
            '/hepatitis/management/get-positive-hepatitis-result-details.php' =>
                ['form_hepatitis', ['hbv_vl_count' => 'positive'], [['hbv_vl_count' => 'negative'], $waiting]],
            '/hepatitis/management/get-result-not-available.php' =>
                ['form_hepatitis', $waiting, [['hcv_vl_count' => 'positive'], $badStatus]],
            '/tb/management/get-result-not-available.php' =>
                ['form_tb', $waiting, [['result' => 'positive'], $badStatus]],
            '/vl/program-management/get-high-vl-result-details.php' =>
                ['form_vl', ['result' => '5000', 'vl_result_category' => 'not suppressed'], [
                    ['vl_result_category' => 'suppressed'], ['reason_for_vl_testing' => 9999], $noLab, $noClinic,
                    $badLab, $badClinic,
                ]],
            '/vl/program-management/get-result-not-available.php' =>
                ['form_vl', $waiting, [['result' => '5000'], $noLab, $badLab]],
            '/vl/program-management/get-vl-monitoring-result-details.php' =>
                ['form_vl', ['result' => '5000'], [['result' => ''], ['reason_for_vl_testing' => 9999]]],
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
        yield 'VL' => ['/vl/program-management/get-vl-sample-tat-details.php', 'form_vl'];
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

    /** @return list<string> the codes the report lists */
    private static function found(string $page, string $text): array
    {
        [$json, $body] = ListingSortProbe::post(
            $page,
            ['sSearch' => $text] + ListingSortProbe::FIRST_COLUMN_SORT
        );
        self::assertIsArray($json, "Page did not return JSON: $body");
        return array_column($json['aaData'], 0);
    }
}
