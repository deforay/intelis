<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use App\Services\TestsService;
use App\Utilities\TestedSampleRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The SQL rule run against real sample rows: it picks the samples a lab tested,
 * and the samples set aside without a result, and agrees with the PHP twin that
 * reads a record as a lab sends it.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class TestedSampleRuleSqlTest extends TestCase
{
    private const DATABASE = 'intelis_tested_sample_rule_sql';

    /**
     * Every column a lab writes a result into. Kept here, apart from the rule,
     * so a column dropped from the rule fails a test instead of losing its case.
     */
    private const LAB_RESULT_COLUMNS = [
        'vl' => [
            'result', 'result_value_absolute', 'result_value_absolute_decimal', 'result_value_text',
            'result_value_log', 'result_value_hiv_detection', 'cphl_vl_result', 'failed_vl_result',
        ],
        'eid' => [
            'result', 'test_1_result', 'test_2_result',
            'pcr_1_test_result', 'pcr_2_test_result', 'pcr_3_test_result',
        ],
        'covid19' => ['result'],
        'hepatitis' => [
            'result', 'hcv_vl_result', 'hbv_vl_result', 'hbsag_result', 'anti_hcv_result',
            'hcv_vl_count', 'hbv_vl_count',
        ],
        'tb' => [
            'result', 'xpert_mtb_result', 'tb_lam_result', 'culture_result',
            'identification_result', 'drug_mgit_result', 'drug_lpa_result',
        ],
        'cd4' => ['cd4_result', 'cd4_result_percentage', 'crag_test_results'],
        'generic-tests' => ['result', 'final_result_interpretation'],
    ];

    /** Request-side history on each table: not a test. */
    private const REQUEST_HISTORY = [
        'vl' => ['last_viral_load_result' => '1200', 'last_vl_result_routine' => '40'],
        'eid' => ['mother_vl_result' => '1000', 'previous_pcr_result' => 'negative'],
        'cd4' => ['last_cd4_result' => '300'],
    ];

    /** Test rows: table, column naming the sample, a column holding a result. */
    private const TEST_ROWS = [
        'covid19' => ['covid19_tests', 'covid19_id', ['result']],
        'tb' => ['tb_tests', 'tb_id', ['test_result', 'actual_no']],
        'generic-tests' => [
            'generic_test_results', 'generic_id', ['result', 'final_result', 'final_result_interpretation'],
        ],
    ];

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'form_vl', 'form_eid', 'form_covid19', 'covid19_tests', 'form_hepatitis',
            'form_tb', 'tb_tests', 'form_cd4', 'form_generic', 'generic_test_results',
        ]);
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES
                (4, 'Rejected'), (5, 'Failed'), (6, 'Received at lab'), (7, 'Accepted'), (8, 'Awaiting Approval'),
                (9, 'Received at clinic'), (11, 'No result'), (12, 'Cancelled')"
        );
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @return array<string, array{string}> */
    public static function eachTestType(): array
    {
        $types = [];
        foreach (array_keys(self::LAB_RESULT_COLUMNS) as $testType) {
            $types[$testType] = [$testType];
        }
        return $types;
    }

    /** @param array<string, mixed> $columns */
    private static function sample(DatabaseService $db, string $testType, string $label, array $columns): int
    {
        $db->insert(TestsService::getTestTableName($testType), $columns + [
            'unique_id' => "$testType-$label",
            'vlsm_instance_id' => 'test',
            'sample_code' => $label,
            'facility_id' => 1,
            'lab_id' => 1,
            'result_status' => 6,
        ]);
        return (int) $db->getInsertId();
    }

    /** @param array<string, mixed> $columns */
    private static function testRow(DatabaseService $db, string $testType, int $sampleId, array $columns): void
    {
        [$table, $parent] = self::TEST_ROWS[$testType];
        $db->insert($table, $columns + [$parent => $sampleId]);
    }

    /**
     * The labels of the samples the SQL picks.
     *
     * @return list<string>
     */
    private static function picked(DatabaseService $db, string $testType, string $where): array
    {
        $table = TestsService::getTestTableName($testType);
        $rows = $db->rawQuery("SELECT t.sample_code FROM `$table` t WHERE $where ORDER BY t.sample_code");
        return array_column($rows, 'sample_code');
    }

    /**
     * Each sample row, read back, run through the PHP twin.
     *
     * @return array<string, array{bool, bool}> label => [tested, set aside]
     */
    private static function phpVerdicts(DatabaseService $db, string $testType): array
    {
        $table = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $verdicts = [];
        foreach ($db->rawQuery("SELECT * FROM `$table`") as $row) {
            $rows = null;
            if (isset(self::TEST_ROWS[$testType])) {
                [$testTable, $parent] = self::TEST_ROWS[$testType];
                $rows = $db->rawQuery("SELECT * FROM `$testTable` WHERE $parent = ?", [$row[$primaryKey]]);
            }
            $verdicts[$row['sample_code']] = [
                TestedSampleRule::isTested($testType, $row, $rows),
                TestedSampleRule::isSetAside($testType, $row, $rows),
            ];
        }
        return $verdicts;
    }

    #[DataProvider('eachTestType')]
    #[RunInSeparateProcess]
    public function testTheSqlPicksTheTestedSamplesAndTheSetAsideOnes(string $testType): void
    {
        $db = LegacyAppHarness::db();
        $tested = [];
        foreach (self::LAB_RESULT_COLUMNS[$testType] as $column) {
            // A numeric column takes a number; '1' reads as one everywhere.
            self::sample($db, $testType, "r-$column", [$column => '1']);
            $tested[] = "r-$column";
        }
        self::sample($db, $testType, 'decided-accepted', ['result_status' => 7]);
        self::sample($db, $testType, 'decided-no-result', ['result_status' => 11]);
        self::sample($db, $testType, 'test-date', ['sample_tested_datetime' => '2026-09-17 08:00:00']);
        self::sample($db, $testType, 'rejected-after-test', [
            'result_status' => 4, 'sample_tested_datetime' => '2026-09-17 08:00:00',
        ]);
        array_push($tested, 'decided-accepted', 'decided-no-result', 'test-date', 'rejected-after-test');

        self::sample($db, $testType, 'untested', []);
        self::sample($db, $testType, 'blank-result', [self::LAB_RESULT_COLUMNS[$testType][0] => '  ']);
        self::sample($db, $testType, 'request-history', self::REQUEST_HISTORY[$testType] ?? []);
        self::sample($db, $testType, 'cancelled', ['result_status' => 12]);
        self::sample($db, $testType, 'rejected', ['result_status' => 4]);
        $tested[] = 'rejected';

        sort($tested);
        self::assertSame($tested, self::picked($db, $testType, TestedSampleRule::sql($testType, 't')));
        self::assertSame(
            ['cancelled', 'rejected'],
            self::picked($db, $testType, TestedSampleRule::setAsideSql($testType, 't'))
        );

        // The PHP twin reads the same rows the same way.
        $verdicts = self::phpVerdicts($db, $testType);
        foreach ($verdicts as $label => [$isTested, $isSetAside]) {
            self::assertSame(in_array($label, $tested, true), $isTested, "$testType $label tested");
            $setAside = in_array($label, ['cancelled', 'rejected'], true);
            self::assertSame($setAside, $isSetAside, "$testType $label set aside");
        }
    }

    /** @return array<string, array{string, string}> */
    public static function eachTestRowColumn(): array
    {
        $cases = [];
        foreach (self::TEST_ROWS as $testType => [, , $columns]) {
            foreach ($columns as $column) {
                $cases["$testType $column"] = [$testType, $column];
            }
        }
        return $cases;
    }

    /** A result on a test row makes the sample tested, and a blank test row does not. */
    #[DataProvider('eachTestRowColumn')]
    #[RunInSeparateProcess]
    public function testAResultOnATestRowIsATest(string $testType, string $column): void
    {
        $db = LegacyAppHarness::db();
        $withResult = self::sample($db, $testType, 'row-result', []);
        self::testRow($db, $testType, $withResult, [$column => '3']);
        $blank = self::sample($db, $testType, 'row-blank', []);
        self::testRow($db, $testType, $blank, [$column => ' ']);
        $rejected = self::sample($db, $testType, 'row-rejected', ['result_status' => 4]);
        self::testRow($db, $testType, $rejected, [$column => '3']);
        // Another sample's test row says nothing about this one.
        self::sample($db, $testType, 'row-none', []);

        self::assertSame(
            ['row-rejected', 'row-result'],
            self::picked($db, $testType, TestedSampleRule::sql($testType, 't'))
        );
        self::assertSame([], self::picked($db, $testType, TestedSampleRule::setAsideSql($testType, 't')));

        $verdicts = self::phpVerdicts($db, $testType);
        self::assertSame([true, false], $verdicts['row-result']);
        self::assertSame([false, false], $verdicts['row-blank']);
        self::assertSame([true, false], $verdicts['row-rejected'], 'rejected after testing is not set aside');
        self::assertSame([false, false], $verdicts['row-none']);
    }
}
