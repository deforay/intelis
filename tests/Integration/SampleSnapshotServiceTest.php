<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Services\DatabaseService;
use App\Services\SampleSnapshotService;
use App\Services\TestAttemptService;
use App\Services\TestsService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A lab's answer to the STS's sample-history command holds the record now and every
 * result replaced before it, for this lab's samples only, and no patient details.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleSnapshotServiceTest extends TestCase
{
    private const LAB = 5;

    private DatabaseService $db;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->db = LegacyAppHarness::boot(TestRun::database('intelis_sample_snapshot_test'), [
            'system_config', 'global_config', 'facility_details', 'roles', 'user_details', 'r_sample_status',
            'form_vl', 'form_eid', 'form_cd4',
            'form_covid19', 'form_hepatitis', 'form_tb', 'form_generic', 'test_result_attempts',
        ]);
        $this->db->rawQuery(
            "INSERT IGNORE INTO r_sample_status (status_id, status_name, status) VALUES (7, 'Accepted', 'active')"
        );
        $this->db->insert('user_details', ['user_id' => 'u-1', 'user_name' => 'Lab Tech', 'status' => 'active']);
        $this->db->insert('system_config', [
            'display_name' => 'Lab', 'name' => 'sc_testing_lab_id', 'value' => (string) self::LAB,
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function sample(string $code, int $lab = self::LAB, array $extra = []): int
    {
        $this->db->insert('form_vl', $extra + [
            'unique_id' => "u-$code-$lab", 'sample_code' => $code, 'remote_sample_code' => "R$code-$lab",
            'lab_id' => $lab, 'vlsm_instance_id' => 'i', 'vlsm_country_id' => 1, 'result_status' => 7,
            'patient_first_name' => 'Secretname', 'patient_art_no' => 'SECRET-ART',
        ]);
        return (int) $this->db->getInsertId();
    }

    /** Runs the command as the lab's courier does. */
    private static function answer(array $params): array
    {
        return (static function (array $params): array {
            return require ROOT_PATH . '/app/tasks/remote/command-handlers/sample-history.php';
        })($params);
    }

    public function testAReplacedResultComesBackWithItsFileDatesAndUser(): void
    {
        $id = $this->sample('VL1', self::LAB, [
            'result' => '384587', 'sample_tested_datetime' => '2026-11-12 19:58:00',
            'import_machine_file_name' => 'run-1.txt', 'last_modified_by' => 'u-1',
            'last_modified_datetime' => '2026-11-12 20:10:00',
        ]);
        (new TestAttemptService($this->db))->archive('vl', $id, TestAttemptService::BY_INTERFACE);
        $this->db->rawQuery(
            "UPDATE form_vl SET result = 'Not Detected', import_machine_file_name = 'run-2.txt',
                last_modified_by = 'gone'"
        );

        $answer = self::answer(['testType' => 'vl', 'codes' => ['VL1', 'RVL1-5']]);

        self::assertSame('completed', $answer['status']);
        self::assertCount(1, $answer['samples'], 'one sample asked for by both of its codes');
        [$before, $now] = $answer['samples'][0]['versions'];
        self::assertSame('interface', $before['replacedBy']);
        self::assertNotEmpty($before['replacedOn']);
        self::assertSame('384587', $before['fields']['result']);
        self::assertSame('run-1.txt', $before['fields']['import_machine_file_name']);
        self::assertSame('2026-11-12 19:58:00', $before['fields']['sample_tested_datetime']);
        self::assertSame('2026-11-12 20:10:00', $before['fields']['last_modified_datetime']);
        self::assertSame('Lab Tech', $before['fields']['last_modified_by']);
        self::assertSame('Accepted', $before['fields']['result_status']);
        self::assertNull($now['replacedOn']);
        self::assertSame('Not Detected', $now['fields']['result']);
        self::assertSame('gone', $now['fields']['last_modified_by'], 'a user the lab no longer has keeps their id');
    }

    public function testEarlierResultsRunFromTheOldest(): void
    {
        $id = $this->sample('VL1', self::LAB, ['result' => 'third']);
        // Saved out of order, so that only the attempt number gives the order.
        foreach ([2 => 'second', 1 => 'first'] as $number => $result) {
            $this->db->insert('test_result_attempts', [
                'test_type' => 'vl', 'form_table' => 'form_vl', 'record_id' => $id, 'attempt_number' => $number,
                'superseded_by' => 'interface', 'attempt_data' => json_encode(['row' => ['result' => $result]]),
            ]);
        }

        $versions = self::answer(['testType' => 'vl', 'codes' => ['VL1']])['samples'][0]['versions'];

        self::assertSame(['first', 'second', 'third'], array_column(array_column($versions, 'fields'), 'result'));
    }

    public function testTwoUsersWithOneNameAreToldApart(): void
    {
        $this->db->insert('user_details', ['user_id' => 'u-2', 'user_name' => 'Lab Tech', 'status' => 'active']);
        $this->sample('VL1', self::LAB, ['tested_by' => 'u-1', 'last_modified_by' => 'u-2']);

        $fields = self::answer(['testType' => 'vl', 'codes' => ['VL1']])['samples'][0]['versions'][0]['fields'];

        self::assertSame('Lab Tech (u-1)', $fields['tested_by']);
        self::assertSame('Lab Tech (u-2)', $fields['last_modified_by']);
    }

    public function testNoPatientDetailLeavesTheLab(): void
    {
        $id = $this->sample('VL1', self::LAB, ['result' => '40']);
        (new TestAttemptService($this->db))->archive('vl', $id, TestAttemptService::BY_INTERFACE);

        $answer = self::answer(['testType' => 'vl', 'codes' => ['VL1']]);

        self::assertCount(2, $answer['samples'][0]['versions']);
        self::assertStringNotContainsStringIgnoringCase('secret', (string) json_encode($answer));
        self::assertSame([], preg_grep('/patient|child|mother|phone|address|dob|name$/', array_diff(
            SampleSnapshotService::FIELDS,
            ['import_machine_file_name']
        )));
    }

    public function testAnotherLabsSampleWithTheSameCodeIsLeftOut(): void
    {
        $this->sample('VL1', 6, ['result' => '999']);

        self::assertSame([], self::answer(['testType' => 'vl', 'codes' => ['VL1']])['samples']);
    }

    /** @return iterable<string, array{string, string, string}> test type, table, result column */
    public static function eachTestType(): iterable
    {
        yield 'VL' => ['vl', 'form_vl', 'result'];
        yield 'EID' => ['eid', 'form_eid', 'result'];
        yield 'COVID-19' => ['covid19', 'form_covid19', 'result'];
        yield 'Hepatitis' => ['hepatitis', 'form_hepatitis', 'hbv_vl_count'];
        yield 'TB' => ['tb', 'form_tb', 'result'];
        yield 'CD4' => ['cd4', 'form_cd4', 'cd4_result'];
        yield 'Custom Tests' => ['generic-tests', 'form_generic', 'result'];
    }

    #[DataProvider('eachTestType')]
    public function testEveryTestTypeAnswersWithBothResults(string $testType, string $table, string $column): void
    {
        $this->db->insert($table, [
            'unique_id' => 'u-1', 'sample_code' => 'S1', 'lab_id' => self::LAB, 'vlsm_instance_id' => 'i',
            'vlsm_country_id' => 1, 'result_status' => 7, $column => '500',
        ]);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $id = (int) $this->db->rawQueryOne("SELECT $primaryKey AS id FROM $table")['id'];
        $this->db->insert('test_result_attempts', [
            'test_type' => $testType, 'form_table' => $table, 'record_id' => $id, 'attempt_number' => 1,
            'superseded_by' => 'retest', 'attempt_data' => json_encode(['row' => [$column => '40']]),
        ]);

        $versions = self::answer(['testType' => $testType, 'codes' => ['S1']])['samples'][0]['versions'];

        self::assertSame(['40', '500'], array_column(array_column($versions, 'fields'), $column));
    }

    public function testResultsLeftOutAreCounted(): void
    {
        $id = $this->sample('VL1');
        foreach (range(1, 22) as $number) {
            $this->db->insert('test_result_attempts', [
                'test_type' => 'vl', 'form_table' => 'form_vl', 'record_id' => $id, 'attempt_number' => $number,
                'superseded_by' => 'interface', 'attempt_data' => json_encode(['row' => ['result' => "r$number"]]),
            ]);
        }

        $sample = self::answer(['testType' => 'vl', 'codes' => ['VL1']])['samples'][0];

        self::assertSame(2, $sample['omitted']);
        self::assertCount(21, $sample['versions']);
        self::assertSame('r3', $sample['versions'][0]['fields']['result']);
    }

    public function testABadRequestIsRefused(): void
    {
        self::assertSame('failed', self::answer(['testType' => 'user_details', 'codes' => ['VL1']])['status']);
        self::assertSame('failed', self::answer(['testType' => 'vl', 'codes' => []])['status']);
        self::assertSame('failed', self::answer(['testType' => 'vl', 'codes' => [['VL1']]])['status']);
        self::assertSame('failed', self::answer(['testType' => 'vl', 'codes' => array_fill(0, 401, 'x')])['status']);
    }
}
