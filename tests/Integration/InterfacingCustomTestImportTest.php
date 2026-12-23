<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\InterfacingService;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const COUNTRY\RWANDA;

/**
 * Analyzer results reaching Custom Test samples: each run is added as one test of
 * the sample, and never touches a result on record, the final interpretation or
 * the sample's status.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfacingCustomTestImportTest extends TestCase
{
    private const DATABASE = 'intelis_interfacing_custom_test';
    private const HPV = 31;
    private const OTHER = 32;

    private static function booted(): bool
    {
        return (string) getenv('INTELIS_TEST_DB_HOST') !== '' && (string) getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'form_vl', 'form_tb', 'form_generic', 'generic_test_results', 'r_test_types',
            'r_generic_test_methods', 'r_generic_test_result_units', 'generic_test_result_units_map',
            'roles', 'user_details', 'instruments', 'instrument_machines', 'test_result_attempts',
        ]);
        $db = LegacyAppHarness::db();
        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Lab Technician', 'active')");
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name)
            VALUES (4,'Rejected'),(6,'Received'),(7,'Accepted')");
        $db->rawQuery("INSERT INTO r_generic_test_methods (test_method_id, test_method_name, test_method_status)
            VALUES (1,'HPV 16','active'),(2,'HPV 18/45','active'),(3,'Load','active')");
        $db->rawQuery("INSERT INTO r_generic_test_result_units (unit_id, unit_name, unit_status)
            VALUES (5,'IU/mL','active')");
        $answers = ['1' => 'Positive', '2' => 'Negative'];
        $values = ['1' => 'POS, DETECTED', '2' => 'NEG, NOT DETECTED'];
        $this->seedTestType(self::HPV, [
            'sub_test_name' => ['1' => 'HPV 16', '2' => 'HPV 18/45', '3' => 'Load'],
            'methods' => ['1' => [1], '2' => [2], '3' => [3]],
            'result_type' => ['1' => 'qualitative', '2' => 'qualitative', '3' => 'quantitative'],
            'analyzer_names' => ['1' => 'HPV16', '2' => 'HPV18_45', '3' => 'LOAD'],
            'qualitative' => [
                'expectedResult' => ['1' => $answers, '2' => $answers],
                'analyzerValues' => ['1' => $values, '2' => $values],
            ],
        ]);
        $db->insert('generic_test_result_units_map', ['unit_id' => 5, 'test_type_id' => self::HPV]);
        $this->seedTestType(self::OTHER, [
            'sub_test_name' => ['1' => 'Other'], 'methods' => ['1' => [1]], 'result_type' => ['1' => 'qualitative'],
            'qualitative' => ['expectedResult' => ['1' => $answers]],
        ]);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** The assay in the analyzer's message selects the test by its name as sent. */
    #[RunInSeparateProcess]
    public function testAnAssayNameWithATagSelectsItsTest(): void
    {
        $this->seedTestType(77, [
            'sub_test_name' => ['1' => 'Load'], 'methods' => ['1' => [1]],
            'result_type' => ['1' => 'quantitative'], 'analyzer_names' => ['1' => 'HPV<B'],
        ]);
        $id = $this->seedSample(['test_type' => 77]);

        $this->import(['test_type' => 'ALL', 'results' => '1250', 'raw_text' => implode("\r", [
            'H|\^&|||m2000^8.1.9.0^275000001^H1P1O1R1C1L1|||||||P|1|20260112122248',
            'P|1',
            'O|1|0733|0733^HIV120126A^F7|^^^HPV<B^HPV<B|||||||||||||||||||||F',
            'R|1|^^^HPV<B^HPV<B^395139^10004558^^F|1250|Copies / mL||||F||admin||20260112122150|275000001',
            'L|1',
        ])]);

        self::assertSame(['1250'], array_column($this->tests($id), 'result'));
    }

    /** @param array<string, mixed> $config */
    private function seedTestType(int $id, array $config, string $status = 'active'): void
    {
        LegacyAppHarness::db()->insert('r_test_types', [
            'test_type_id' => $id, 'test_standard_name' => "Test $id",
            'test_results_config' => json_encode($config), 'test_status' => $status,
        ]);
    }

    /** @param array<string, mixed> $columns */
    private function seedSample(array $columns = []): int
    {
        static $key = 0;
        $key++;
        LegacyAppHarness::db()->insert('form_generic', $columns + [
            'vlsm_instance_id' => 'test', 'test_type' => self::HPV,
            'sample_code' => "CT-$key", 'sample_code_key' => $key,
            'lab_assigned_code' => '0733', 'sample_collection_date' => '2026-09-15 09:00:00',
            'sample_received_at_lab_datetime' => '2026-09-16 10:00:00', 'facility_id' => 1, 'lab_id' => 1,
            'request_created_by' => 'u1', 'result_status' => 6, 'data_sync' => 1,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** @param array<string, mixed> $columns */
    private function seedTest(int $sampleId, array $columns): int
    {
        LegacyAppHarness::db()->insert('generic_test_results', $columns + [
            'generic_id' => $sampleId, 'test_name' => 'HPV 16', 'result' => '', 'lab_id' => 1,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    private function service(): InterfacingService
    {
        /** @var InterfacingService $service */
        $service = ContainerRegistry::get(InterfacingService::class);
        $reflection = new ReflectionClass(InterfacingService::class);
        $reflection->getProperty('activeModules')->setValue(
            $service,
            ['vl_sample_id' => 'form_vl', 'tb_id' => 'form_tb', 'sample_id' => 'form_generic']
        );
        $reflection->getProperty('formId')->setValue($service, RWANDA);
        return $service;
    }

    /**
     * @param array<string, mixed> $changes
     * @return array{synced: bool, updated: bool, table: ?string, reason: string}
     */
    private function import(array $changes = [], bool $scopeToLab = false): array
    {
        $testedAt = $changes['at'] ?? '2026-09-18 19:34:31';
        unset($changes['at']);

        return $this->service()->importResult($changes + [
            'id' => 1, 'order_id' => '0733', 'test_id' => '0733', 'test_type' => '^^^HPV16', 'test_unit' => '',
            'results' => 'POS', 'notes' => '', 'tested_by' => 'Example Operator', 'machine_used' => 'GeneXpert',
            'analysed_date_time' => $testedAt, 'result_accepted_date_time' => $testedAt, 'authorised_date_time' => null,
        ], 1, scopeToLab: $scopeToLab);
    }

    private function fromAnotherConnection(string $query): void
    {
        $other = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) getenv('INTELIS_TEST_DB_PASS'),
            TestRun::database(self::DATABASE),
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $other->query($query);
        $other->close();
    }

    /** @return list<array<string, mixed>> */
    private function tests(int $sampleId): array
    {
        return LegacyAppHarness::db()->rawQuery(
            'SELECT * FROM generic_test_results WHERE generic_id = ? ORDER BY test_id',
            [$sampleId]
        );
    }

    /** @return array<string, mixed> */
    private function sample(int $sampleId): array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM form_generic WHERE sample_id = ?', [$sampleId]);
    }

    #[RunInSeparateProcess]
    public function testEachResultOfAPanelIsAddedAsItsOwnTestAndNothingIsInterpreted(): void
    {
        $sampleId = $this->seedSample();

        self::assertSame('updated', $this->import()['reason']);
        self::assertSame('updated', $this->import(['test_type' => 'HPV18_45', 'results' => 'not detected'])['reason']);
        self::assertSame('updated', $this->import(['test_type' => 'LOAD', 'results' => '1500 IU/mL'])['reason']);

        $tests = $this->tests($sampleId);
        self::assertSame(
            [['HPV 16', 'Positive', null], ['HPV 18/45', 'Negative', null], ['Load', '1500', 5]],
            array_map(static fn(array $t): array => [
                $t['test_name'], $t['result'], $t['result_unit'] === null ? null : (int) $t['result_unit'],
            ], $tests)
        );
        self::assertSame('2026-09-18 19:34:31', $tests[0]['sample_tested_datetime']);
        self::assertSame('no', $tests[0]['is_sample_rejected']);
        self::assertSame('GeneXpert', $tests[0]['testing_platform']);
        self::assertNotEmpty($tests[0]['tested_by']);

        $sample = $this->sample($sampleId);
        self::assertNull($sample['result']);
        self::assertNull($sample['final_result_interpretation']);
        self::assertSame(6, (int) $sample['result_status']);
        self::assertSame('2026-09-18 19:34:31', $sample['sample_tested_datetime']);
        self::assertSame('no', $sample['manual_result_entry']);
        self::assertSame('0', (string) $sample['data_sync']);
    }

    #[RunInSeparateProcess]
    public function testTheSameRunIsAddedOnceAndTheLabsChangeToItStands(): void
    {
        $sampleId = $this->seedSample();
        $this->import();
        LegacyAppHarness::db()->rawQuery(
            "UPDATE generic_test_results SET result = 'Negative', sample_tested_datetime = '2026-09-18 19:34:00'"
        );

        $again = $this->import();

        self::assertSame(['already_up_to_date', true, false], [$again['reason'], $again['synced'], $again['updated']]);
        self::assertSame(['Negative'], array_column($this->tests($sampleId), 'result'));
        self::assertSame('newer_result_on_record', $this->import(['at' => '2026-09-17 08:00:00'])['reason']);
        self::assertSame('updated', $this->import(['at' => '2026-09-19 08:00:00'])['reason']);
        self::assertSame(['Negative', 'Positive'], array_column($this->tests($sampleId), 'result'));
    }

    #[RunInSeparateProcess]
    public function testATestTheLabOpenedForTheMethodIsFilledIn(): void
    {
        $sampleId = $this->seedSample();
        $otherMethod = $this->seedTest($sampleId, ['test_name' => 'HPV 18/45']);
        $open = $this->seedTest($sampleId, ['comments' => 'kept']);

        self::assertSame('updated', $this->import()['reason']);

        $tests = array_column($this->tests($sampleId), null, 'test_id');
        self::assertCount(2, $tests);
        self::assertSame(['Positive', 'kept'], [$tests[$open]['result'], $tests[$open]['comments']]);
        self::assertSame('', $tests[$otherMethod]['result']);
    }

    #[RunInSeparateProcess]
    public function testATestOfAnotherLabOrARejectedTestIsNotFilledIn(): void
    {
        $sampleId = $this->seedSample();
        $this->seedTest($sampleId, ['lab_id' => 2]);
        $this->seedTest($sampleId, ['is_sample_rejected' => 'yes']);

        $this->import();

        self::assertSame(['', '', 'Positive'], array_column($this->tests($sampleId), 'result'));
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, string}> */
    public static function refused(): iterable
    {
        yield 'final interpretation' => [['result' => 'Positive'], [], 'result_finalized'];
        yield 'accepted' => [['result_status' => 7], [], 'result_finalized'];
        yield 'rejected' => [['is_sample_rejected' => 'yes'], [], 'sample_rejected'];
        yield 'rejected by status' => [['result_status' => 4], [], 'sample_rejected'];
        yield 'an answer the test does not have' => [[], ['results' => 'Failed'], 'result_not_on_form'];
        $inLog = ['test_type' => 'LOAD', 'results' => '3', 'test_unit' => 'log'];
        yield 'another unit' => [[], $inLog, 'unit_not_on_form'];
        yield 'no tested time' => [[], ['at' => null], 'no_test_datetime'];
        yield 'a locked sample' => [['locked' => 'yes'], [], 'sample_locked'];
        yield 'a name no test lists' => [[], ['test_type' => 'HPV99'], 'custom_test_not_set_up'];
        yield 'a name of another test' => [['test_type' => self::OTHER], [], 'no_matching_sample'];
    }

    /**
     * @param array<string, mixed> $sample
     * @param array<string, mixed> $row
     */
    #[RunInSeparateProcess]
    #[DataProvider('refused')]
    public function testWhatIsNotClearIsLeftForTheLab(array $sample, array $row, string $reason): void
    {
        $sampleId = $this->seedSample($sample);
        $before = $this->sample($sampleId);

        $outcome = $this->import(array_key_exists('at', $row) ? ['at' => ''] + $row : $row);

        self::assertSame([$reason, false], [$outcome['reason'], $outcome['synced']]);
        self::assertSame([], $this->tests($sampleId));
        self::assertSame($before, $this->sample($sampleId));
    }

    #[RunInSeparateProcess]
    public function testALockedSamplesResultNeverLandsOnAViralLoadSampleWithTheSameCode(): void
    {
        $this->seedSample(['locked' => 'yes']);
        LegacyAppHarness::db()->insert('form_vl', [
            'vlsm_instance_id' => 'test', 'sample_code' => 'VL-1', 'lab_assigned_code' => '0733',
            'facility_id' => 1, 'lab_id' => 1, 'result_status' => 6,
        ]);

        self::assertSame('sample_locked', $this->import()['reason']);
        self::assertNull(LegacyAppHarness::db()->rawQueryOne('SELECT result FROM form_vl')['result']);
    }

    #[RunInSeparateProcess]
    public function testTheResultGoesToTheCustomTestAndNotToAViralLoadSampleWithTheSameCode(): void
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'vlsm_instance_id' => 'test', 'sample_code' => 'VL-1', 'lab_assigned_code' => '0733',
            'facility_id' => 1, 'lab_id' => 1, 'result_status' => 6,
        ]);
        $this->seedSample(['test_type' => self::OTHER]);
        $sampleId = $this->seedSample();

        self::assertSame(['updated', 'form_generic'], [($o = $this->import())['reason'], $o['table']]);
        self::assertCount(1, $this->tests($sampleId));
        self::assertNull(LegacyAppHarness::db()->rawQueryOne('SELECT result FROM form_vl')['result']);
    }

    #[RunInSeparateProcess]
    public function testACodeTwoSamplesOfTheTestCarryMatchesNeither(): void
    {
        $first = $this->seedSample();
        $second = $this->seedSample();

        self::assertSame('ambiguous_sample', $this->import()['reason']);
        self::assertSame([], [...$this->tests($first), ...$this->tests($second)]);
    }

    #[RunInSeparateProcess]
    public function testOverTheApiOnlyTheLabsOwnSamplesAreReached(): void
    {
        $sampleId = $this->seedSample(['lab_id' => 2]);

        self::assertSame('no_matching_sample', $this->import(scopeToLab: true)['reason']);
        self::assertSame([], $this->tests($sampleId));
    }

    #[RunInSeparateProcess]
    public function testAnAssayTheTbImportReadsCanBeACustomTest(): void
    {
        $this->seedTestType(33, [
            'sub_test_name' => ['1' => 'XDR'], 'methods' => ['1' => [1]], 'result_type' => ['1' => 'qualitative'],
            'analyzer_names' => ['1' => 'MTBXDR'], 'qualitative' => ['expectedResult' => ['1' => ['1' => 'Resistant']]],
        ]);
        $sampleId = $this->seedSample(['test_type' => 33]);

        self::assertSame('updated', $this->import(['test_type' => 'MTBXDR', 'results' => 'RESISTANT'])['reason']);
        self::assertSame(['Resistant'], array_column($this->tests($sampleId), 'result'));
    }

    #[RunInSeparateProcess]
    public function testAnEarlierRunOfAnotherMethodLeavesTheSamplesLatestTest(): void
    {
        $sampleId = $this->seedSample(['lab_id' => 3]);
        $this->import();
        $this->import(['test_type' => 'HPV18_45', 'at' => '2026-09-17 08:00:00', 'machine_used' => 'Other']);

        $sample = $this->sample($sampleId);
        self::assertSame(
            ['2026-09-18 19:34:31', 'GeneXpert', 3],
            [$sample['sample_tested_datetime'], $sample['test_platform'], (int) $sample['lab_id']]
        );
        self::assertCount(2, $this->tests($sampleId));
    }

    #[RunInSeparateProcess]
    public function testAnUnknownAnalyzersNameIsKeptAsPlainText(): void
    {
        $sampleId = $this->seedSample();
        $this->import(['machine_used' => '<img src="http://example.org/x">Example <b>One</b>']);

        self::assertSame('Example One', $this->tests($sampleId)[0]['testing_platform']);
        self::assertSame('Example One', $this->sample($sampleId)['test_platform']);
    }

    #[RunInSeparateProcess]
    public function testFillingAnOpenTestKeepsWhatTheLabEnteredAndTheRunDoesNotSay(): void
    {
        $sampleId = $this->seedSample(['test_platform' => 'Bench 2']);
        // Opened with a later tested time, which is not a result on record.
        $this->seedTest($sampleId, [
            'tested_by' => 'u7', 'testing_platform' => 'Bench 2', 'kit_lot_no' => 'LOT-9',
            'kit_expiry_date' => '2027-01-31', 'sample_tested_datetime' => '2026-09-19 08:00:00',
        ]);

        self::assertSame('updated', $this->import(['tested_by' => '', 'machine_used' => ''])['reason']);

        $test = $this->tests($sampleId)[0];
        self::assertSame(
            ['Positive', 'u7', 'Bench 2', 'LOT-9', '2027-01-31'],
            [
                $test['result'], $test['tested_by'], $test['testing_platform'],
                $test['kit_lot_no'], $test['kit_expiry_date'],
            ]
        );
        self::assertSame('Bench 2', $this->sample($sampleId)['test_platform']);
    }

    #[RunInSeparateProcess]
    public function testACodeALockedAndAnOpenSampleCarryMatchesNeither(): void
    {
        $this->seedSample(['locked' => 'yes']);
        $open = $this->seedSample();

        self::assertSame('ambiguous_sample', $this->import()['reason']);
        self::assertSame([], $this->tests($open));
    }

    /** @return iterable<string, array{string, string}> */
    public static function changedMeanwhile(): iterable
    {
        yield 'moved to another lab' => ['UPDATE form_generic SET lab_id = 2', 'no_matching_sample'];
        yield 'given another code' => [
            "UPDATE form_generic SET lab_assigned_code = '0734'", 'no_matching_sample',
        ];
        yield 'locked' => ["UPDATE form_generic SET locked = 'yes'", 'sample_locked'];
        yield 'the same run recorded by another import' => [
            "INSERT INTO generic_test_results (generic_id, test_name, result, lab_id, sample_tested_datetime)
                SELECT sample_id, 'HPV 16', 'Positive', 1, '2026-09-18 19:34:31' FROM form_generic",
            'already_up_to_date',
        ];
    }

    /** Another connection commits after this import's transaction took its view of the data. */
    #[RunInSeparateProcess]
    #[DataProvider('changedMeanwhile')]
    public function testAChangeCommittedDuringTheImportIsSeen(string $change, string $reason): void
    {
        $sampleId = $this->seedSample();
        $db = LegacyAppHarness::db();
        $db->beginTransaction();
        $this->sample($sampleId);
        $this->fromAnotherConnection($change);

        $outcome = $this->import(scopeToLab: true);
        $db->commitTransaction();

        self::assertSame($reason, $outcome['reason']);
        self::assertCount($reason === 'already_up_to_date' ? 1 : 0, $this->tests($sampleId));
    }

    #[RunInSeparateProcess]
    public function testAResultIsStillRecordedWhenOnlyAnotherCodeOfTheSampleChanged(): void
    {
        // MySQL finds this code by "E733" too, so the check under the lock has to as well.
        $sampleId = $this->seedSample(['lab_assigned_code' => "\u{00C9}733"]);
        $db = LegacyAppHarness::db();
        $db->beginTransaction();
        $this->sample($sampleId);
        $this->fromAnotherConnection("UPDATE form_generic SET remote_sample_code = 'R-1'");

        self::assertSame('updated', $this->import(['order_id' => 'E733', 'test_id' => 'E733'])['reason']);
        $db->commitTransaction();
    }

    /** A code can repeat between tests, so the listed name decides which samples are looked at. */
    #[RunInSeparateProcess]
    public function testAResultWithNoSampleOfItsTestNeverLandsOnAViralLoadSample(): void
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'vlsm_instance_id' => 'test', 'sample_code' => 'VL-1', 'lab_assigned_code' => '0733',
            'facility_id' => 1, 'lab_id' => 1, 'result_status' => 6,
        ]);

        self::assertSame('no_matching_sample', $this->import()['reason']);
        self::assertSame('no_matching_sample', $this->import(scopeToLab: true)['reason']);
        self::assertNull(LegacyAppHarness::db()->rawQueryOne('SELECT result FROM form_vl')['result']);
    }

    #[RunInSeparateProcess]
    public function testAResultThatIsNotRecordedAddsNoUser(): void
    {
        $this->seedSample(['locked' => 'yes']);

        self::assertSame('sample_locked', $this->import()['reason']);
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT user_id FROM user_details'));
    }

    #[RunInSeparateProcess]
    public function testALogValueIsDroppedOnlyBesideACopiesValueOfTheSameTest(): void
    {
        $row = static fn(int $id, string $test, string $unit): array => [
            'id' => $id, 'order_id' => '0733', 'test_id' => '0733', 'test_type' => $test, 'test_unit' => $unit,
        ];
        $kept = fn(array ...$rows): array => array_column($this->service()->filterDuplicateUnits($rows), 'id');

        self::assertSame([1, 2], $kept($row(1, 'HPV16', 'copies/mL'), $row(2, 'LOAD', 'log IU/mL')));
        self::assertSame([1, 2], $kept($row(1, 'HPV16', 'copies/mL'), $row(2, 'OTHER', 'log')));
        self::assertSame([1], $kept($row(1, 'LOAD', 'copies/mL'), $row(2, 'LOAD', 'log')));
        self::assertSame([1], $kept($row(1, 'VL', 'copies/mL'), $row(2, 'VLLOG', 'log')));
    }
}
