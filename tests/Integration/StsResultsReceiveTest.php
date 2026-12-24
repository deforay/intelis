<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\STS\ResultsService;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The STS saving the results a lab sends (remote/v2/results.php).
 *
 * What the STS returns is what the lab marks synced and never sends again, so
 * the rule every test here checks is: a result is acknowledged only if it is
 * committed, and a bad record costs only itself. Rows are read back through a
 * second connection, because the saving connection sees its own uncommitted
 * work and would hide a transaction left open.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsResultsReceiveTest extends TestCase
{
    private const LAB = 7;

    private bool $booted = false;

    private string $database = '';

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(): mixed
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $this->database = TestRun::database('intelis_sts_results_receive_test');
        // getTableFieldsAsArray() reads columns from SYSTEM_CONFIG's database.
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'database' => ['db' => $this->database],
                'modules' => ['vl' => true, 'tb' => true, 'covid19' => true],
            ]);
        }
        $db = LegacyAppHarness::boot($this->database, [
            'system_config', 'global_config', 's_vlsm_instance', 'r_sample_status', 'form_vl', 'form_tb', 'form_eid',
            'r_eid_sample_rejection_reasons',
            'tb_tests', 'roles', 'user_details', 'r_vl_sample_rejection_reasons', 'r_tb_sample_rejection_reasons',
            'facility_details', 'geographical_divisions', 'form_generic', 'generic_test_results',
            'r_generic_sample_rejection_reasons', 'specimen_manifests', 'form_covid19', 'covid19_tests', 'audit_log',
        ]);
        $this->booted = true;
        LegacyAppHarness::withAuditTriggers(['tb_tests' => 'tb_test_id']);
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (6, 'Registered'), (7, 'Accepted')");
        return $db;
    }

    private static function sts(): ResultsService
    {
        return ContainerRegistry::get(ResultsService::class);
    }

    /** A request the STS sent to the lab, waiting for its result. */
    private static function stsRequest($db, string $table, string $uniqueId, array $extra = []): void
    {
        $db->insert($table, $extra + [
            'unique_id' => $uniqueId, 'remote_sample_code' => "R-$uniqueId", 'lab_id' => self::LAB,
            'facility_id' => 1, 'vlsm_instance_id' => 'sts-instance', 'result_status' => 6,
            'last_modified_datetime' => '2026-09-01 10:00:00', 'data_sync' => 1,
        ]);
    }

    /** The lab's copy of that request, now with a result. */
    private static function vlResult(string $uniqueId, array $extra = []): array
    {
        return $extra + [
            'unique_id' => $uniqueId, 'remote_sample_code' => "R-$uniqueId", 'sample_code' => "L-$uniqueId",
            'lab_id' => self::LAB, 'facility_id' => 1, 'vlsm_instance_id' => 'lab-instance',
            'result' => '40', 'result_status' => 7,
        ];
    }

    private static function payload(array $results): array
    {
        return ['labId' => self::LAB, 'results' => $results];
    }

    /**
     * What another connection sees: only committed rows.
     *
     * @return array<string, array<string, mixed>> keyed by unique_id
     */
    private function committed(string $table, string $columns = '*'): array
    {
        $mysqli = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            $this->database,
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $rows = $mysqli->query("SELECT $columns FROM `$table` ORDER BY unique_id")->fetch_all(MYSQLI_ASSOC);
        $mysqli->close();
        return array_column($rows, null, 'unique_id');
    }

    #[RunInSeparateProcess]
    public function testAResultForARequestTheStsSentIsSavedOnThatRequest(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1]);

        // The lab's own row id means nothing on the STS and must not move the row.
        $ack = self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', ['vl_sample_id' => 999])]));

        self::assertSame(['L-u-1'], $ack);
        $rows = $this->committed('form_vl');
        self::assertCount(1, $rows, 'updated in place, not inserted again');
        self::assertSame('1', (string) $rows['u-1']['vl_sample_id']);
        self::assertSame('40', $rows['u-1']['result']);
        self::assertSame('L-u-1', $rows['u-1']['sample_code']);
        self::assertSame('1', (string) $rows['u-1']['data_sync']);
        self::assertFalse($db->isTransactionActive());
    }

    /** @return iterable<string, array{string, string, array<string, ?string>, list<?string>}> */
    public static function answersFromTheLab(): iterable
    {
        $kept = ['ART-1', 'Example', 'Middle', 'Name'];
        $sent = ['patient_art_no' => 'ART-1', 'patient_first_name' => 'Example', 'patient_middle_name' => 'Middle',
            'patient_last_name' => 'Name'];

        yield 'changed to yes' => ['4', 'no', ['is_encrypted' => 'yes'], [null, null, null, null]];
        yield 'still no' => ['4', 'no', ['is_encrypted' => 'no'], $kept];
        yield 'answer not sent' => ['4', 'no', [], $kept];
        yield 'registered on the STS' => ['4', 'yes', ['is_encrypted' => 'yes'], $kept];
        yield 'an older lab that still sends them' => ['4', 'no', ['is_encrypted' => 'yes'] + $sent, $kept];
        yield 'another sample with the same code' => [
            '4', 'no', ['is_encrypted' => 'yes', 'unique_id' => 'u-other'], $kept,
        ];
        yield 'a form without the promise' => ['7', 'no', ['is_encrypted' => 'yes'], $kept];
    }

    /**
     * A name that reached the STS before the lab changed the answer to "Yes" is erased there.
     *
     * @param array<string, ?string> $fromLab
     * @param list<?string> $expected
     */
    #[DataProvider('answersFromTheLab')]
    #[RunInSeparateProcess]
    public function testTheStsErasesANameTheLabNowWithholds(
        string $form,
        string $registeredOnSts,
        array $fromLab,
        array $expected
    ): void {
        $db = $this->boot();
        $db->insert('global_config', ['display_name' => 'Form', 'name' => 'vl_form', 'value' => $form]);
        self::stsRequest($db, 'form_vl', 'u-1', [
            'remote_sample' => $registeredOnSts, 'is_encrypted' => 'no', 'patient_art_no' => 'ART-1',
            'patient_first_name' => 'Example', 'patient_middle_name' => 'Middle', 'patient_last_name' => 'Name',
            'form_attributes' => '{"duplicateDetection":{"searchCriteria":{"patientId":"ART-1"}},"kept":1}',
        ]);

        self::sts()->receiveResults('vl', self::payload([
            self::vlResult('u-1', $fromLab + ['remote_sample' => 'no', 'form_attributes' => '{"sent":2}']),
        ]));
        // The next upload is judged as the first: neither can change whose sample it is.
        self::sts()->receiveResults('vl', self::payload([
            self::vlResult('u-1', $fromLab + ['form_attributes' => '{"sent":3}', 'reason_for_vl_testing' => 2]),
        ]));

        $row = array_values($this->committed('form_vl'))[0];
        if ($expected[0] === null) {
            self::assertStringNotContainsString('ART-1', (string) $row['form_attributes']);
        }
        self::assertStringContainsString('kept', (string) $row['form_attributes']);
        self::assertSame($expected, [
            $row['patient_art_no'], $row['patient_first_name'], $row['patient_middle_name'], $row['patient_last_name'],
        ]);
        self::assertSame('40', $row['result'], 'the result is saved all the same');
    }

    /** @return array<string, mixed> the saved row after these uploads, each with these values */
    private function afterUploads(array $saved, array $uploads): array
    {
        $db = $this->boot();
        $db->insert('global_config', ['display_name' => 'Form', 'name' => 'vl_form', 'value' => '4']);
        if ($saved !== []) {
            self::stsRequest($db, 'form_vl', 'u-1', $saved);
        }
        foreach ($uploads as $upload) {
            self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', $upload)]));
        }
        return array_values($this->committed('form_vl'))[0];
    }

    /** The lab's flag came with "No", so the answer "Yes" meets a row that says where it was registered. */
    #[RunInSeparateProcess]
    public function testASampleRegisteredOnTheStsKeepsItsNameWhateverTheLabSentBefore(): void
    {
        $row = $this->afterUploads(
            ['remote_sample' => 'yes', 'patient_first_name' => 'Example'],
            [['remote_sample' => 'no', 'is_encrypted' => 'no'], ['remote_sample' => 'no', 'is_encrypted' => 'yes']]
        );

        self::assertSame(['yes', 'Example'], [$row['remote_sample'], $row['patient_first_name']]);
    }

    #[RunInSeparateProcess]
    public function testOnlyTheSamplesOwnLabErasesAName(): void
    {
        $row = $this->afterUploads(
            ['remote_sample' => 'no', 'patient_first_name' => 'Example', 'lab_id' => self::LAB + 50],
            [['is_encrypted' => 'yes']]
        );

        self::assertSame('Example', $row['patient_first_name']);
    }

    /** The version before this one leaves out the name and ID, but not the copy in the attributes. */
    #[RunInSeparateProcess]
    public function testANewSampleBringsNoCopyInItsAttributes(): void
    {
        $row = $this->afterUploads([], [[
            'is_encrypted' => 'yes', 'remote_sample' => 'no',
            'form_attributes' => '{"duplicateDetection":{"searchCriteria":{"patientId":"ART-1"}},"kept":1}',
        ]]);

        self::assertStringNotContainsString('ART-1', (string) $row['form_attributes']);
        self::assertStringContainsString('kept', (string) $row['form_attributes']);
    }

    /** A retry must not bring the sample back to the top of the lists. */
    #[RunInSeparateProcess]
    public function testARepeatedUploadLeavesAnErasedRowAsItIs(): void
    {
        $upload = ['is_encrypted' => 'yes', 'lab_id' => (string) self::LAB];
        $this->afterUploads(['remote_sample' => 'no', 'patient_first_name' => 'Example'], [$upload]);
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-01-01 00:00:00'");
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM form_vl');

        self::sts()->receiveResults('vl', self::payload([array_intersect_key($row, self::vlResult('u-1', $upload))]));

        self::assertSame('2026-01-01 00:00:00', $this->committed('form_vl')['u-1']['last_modified_datetime']);
    }

    /**
     * Batch ids are local to each install. The lab's batch number names an
     * unrelated STS batch with the same number, so the STS keeps its own.
     */
    #[RunInSeparateProcess]
    public function testTheLabsBatchNumberDoesNotPutTheSampleInAnStsBatch(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1, 'sample_batch_id' => '7']);

        self::sts()->receiveResults('vl', self::payload([
            self::vlResult('u-1', ['sample_batch_id' => '801']),
            self::vlResult('u-new', ['remote_sample_code' => null, 'sample_batch_id' => '801']),
        ]));

        $rows = $this->committed('form_vl');
        self::assertSame('7', (string) $rows['u-1']['sample_batch_id'], "the STS's own batch is kept");
        self::assertNull($rows['u-new']['sample_batch_id'], 'a new sample from a lab comes in with no batch');
        self::assertSame('40', $rows['u-1']['result'], 'the rest of the result is taken');
    }

    /**
     * What the STS stores, what the lab sends, and what the STS keeps.
     *
     * @return array<string, array{array{?string, ?float}, array{mixed, mixed}, array{?string, ?float}}>
     */
    public static function wholeNumbers(): array
    {
        return [
            'text, and a rounded weight' => [['TELE (TDF+TC+EFV)', 3.5], [0, 4], ['TELE (TDF+TC+EFV)', 3.5]],
            'text that starts with a number' => [['3TC+AZT', 2.5], [3, 2], ['3TC+AZT', 2.5]],
            'text corrected on the STS since' => [['3TC+AZT', 3.5], [0, 4], ['3TC+AZT', 3.5]],
            'the number of an older text' => [['Nothing', 3.5], [3, 4], ['Nothing', 3.5]],
            'a zero over a number' => [['3', 3.5], [0, 4], ['3', 3.5]],
            'sent as text' => [['Nothing', 3.4], ['0', '3'], ['Nothing', 3.4]],
            "the lab's own change" => [['Nothing', 3.5], ['ABC+3TC', 5], ['ABC+3TC', 5.0]],
            'a decimal weight' => [['Nothing', 3.5], ['Nothing', 3.7], ['Nothing', 3.7]],
            'another number' => [['3', 3.0], [4, 4], ['4', 4.0]],
            'cleared by the lab' => [['Nothing', 3.5], [null, null], [null, null]],
            'nothing stored yet' => [[null, null], ['Nothing', 4], ['Nothing', 4.0]],
        ];
    }

    /** @return array<string, array{array{?int, ?string}, array{int, ?string}}> what the lab sent, what is kept */
    public static function outreachDistricts(): array
    {
        return [
            'none, from a lab that never had the columns' => [[null, null], [12, 'Market']],
            'one merged here, not yet known to the lab' => [[14, 'School'], [12, 'School']],
            'one the lab corrected' => [[13, 'School'], [13, 'School']],
        ];
    }

    #[RunInSeparateProcess]
    #[DataProvider('outreachDistricts')]
    public function testALabsOldDistrictDoesNotReplaceAnOutreachSamplesOwn(array $sent, array $kept): void
    {
        $db = $this->boot();
        foreach ([12 => 'active', 13 => 'active', 14 => 'inactive'] as $id => $status) {
            $db->insert('geographical_divisions', [
                'geo_id' => $id, 'geo_name' => "District $id", 'geo_parent' => '1', 'geo_status' => $status,
            ]);
        }
        self::stsRequest($db, 'form_generic', 'u-1', [
            'sample_id' => 1, 'test_type' => 1, 'collection_district_id' => 12, 'collection_place' => 'Market',
        ]);

        self::sts()->receiveResults('generic-tests', self::payload([[
            'form_data' => self::vlResult('u-1', [
                'result' => 'positive', 'test_type' => 1,
                'collection_district_id' => $sent[0], 'collection_place' => $sent[1],
            ]),
            'data_from_tests' => [],
        ]]));

        $row = $this->committed('form_generic')['u-1'];
        self::assertSame('positive', $row['result'], 'the rest of the result is taken');
        self::assertSame($kept, [(int) $row['collection_district_id'], $row['collection_place']]);
    }

    /** A lab without the two columns sends neither, so the STS clears them itself. */
    #[RunInSeparateProcess]
    public function testAnOlderLabGivesAnOutreachSampleAClinic(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_generic', 'u-1', [
            'sample_id' => 1, 'test_type' => 1, 'facility_id' => 90,
            'collection_district_id' => 12, 'collection_place' => 'Market',
        ]);

        self::sts()->receiveResults('generic-tests', self::payload([[
            'form_data' => self::vlResult('u-1', ['result' => 'positive', 'test_type' => 1, 'facility_id' => 11]),
            'data_from_tests' => [],
        ]]));

        $row = $this->committed('form_generic')['u-1'];
        self::assertSame(11, (int) $row['facility_id']);
        self::assertSame([null, null], [$row['collection_district_id'], $row['collection_place']]);
    }

    /** Before 5.9.30 a lab kept both as whole numbers, and still sends what it kept. */
    #[RunInSeparateProcess]
    #[DataProvider('wholeNumbers')]
    public function testALabsWholeNumbersDoNotReplaceWhatTheyLost(array $stored, array $sent, array $kept): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_eid', 'u-1', [
            'eid_id' => 1, 'mother_arv_protocol' => $stored[0], 'child_weight' => $stored[1],
        ]);

        self::sts()->receiveResults('eid', self::payload([self::vlResult('u-1', [
            'result' => 'negative', 'mother_arv_protocol' => $sent[0], 'child_weight' => $sent[1],
        ])]));

        $row = $this->committed('form_eid')['u-1'];
        self::assertSame('negative', $row['result'], 'the rest of the result is taken');
        self::assertSame($kept[0], $row['mother_arv_protocol']);
        self::assertSame($kept[1], $row['child_weight'] === null ? null : (float) $row['child_weight']);
    }

    /** @return array<string, array{int, int}> the country form, and the age the STS stores */
    public static function lateAges(): array
    {
        return ['the corrected country form' => [3, 2], 'another one' => [7, 9]];
    }

    /** A lab can send an age counted to the day of typing long after the STS corrected its own. */
    #[RunInSeparateProcess]
    #[DataProvider('lateAges')]
    public function testALateAgeIsCountedToTheCollection(int $form, int $stored): void
    {
        $db = $this->boot();
        $db->insert('global_config', ['display_name' => 'Form', 'name' => 'vl_form', 'value' => (string) $form]);
        self::stsRequest($db, 'form_eid', 'u-1', ['eid_id' => 1, 'child_age' => 2]);
        $dates = ['child_dob' => '2026-01-15', 'sample_collection_date' => '2026-03-15 10:00:00', 'child_age' => 9];

        self::sts()->receiveResults('eid', self::payload([
            self::vlResult('u-1', ['result' => 'negative'] + $dates),
            self::vlResult('u-2', ['result' => 'negative'] + $dates),
        ]));

        $rows = $this->committed('form_eid');
        self::assertSame(['negative', 'negative'], [$rows['u-1']['result'], $rows['u-2']['result']]);
        self::assertSame([$stored, $stored], [(int) $rows['u-1']['child_age'], (int) $rows['u-2']['child_age']]);
    }

    #[RunInSeparateProcess]
    public function testAMoveIsNotUndoneByTheLabsOldCopy(): void
    {
        $db = $this->boot();
        // Move Manifest gave the sample to this lab, but the lab's copy, pulled
        // while it belonged to lab 5, still names lab 5.
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1]);

        $ack = self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', ['lab_id' => 5])]));

        self::assertSame(['L-u-1'], $ack, 'the rest of the result is still taken');
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame((string) self::LAB, (string) $row['lab_id']);
        self::assertSame('40', $row['result']);
    }

    #[RunInSeparateProcess]
    public function testALabCannotHandASampleItDoesNotHoldToAnotherLab(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1, 'lab_id' => 5]);

        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', ['lab_id' => 9])]));

        self::assertSame('5', (string) $this->committed('form_vl')['u-1']['lab_id']);
    }

    #[RunInSeparateProcess]
    public function testALabStillTakesOnASampleItTested(): void
    {
        $db = $this->boot();
        // Sent to lab 5, but it reached this lab and was tested here.
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1, 'lab_id' => 5]);

        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1')]));

        self::assertSame((string) self::LAB, (string) $this->committed('form_vl')['u-1']['lab_id']);
    }

    #[RunInSeparateProcess]
    public function testANewSampleFromALabIsThatLabs(): void
    {
        $this->boot();

        $result = self::vlResult('u-lab', ['remote_sample_code' => null, 'lab_id' => 5]);
        self::sts()->receiveResults('vl', self::payload([$result]));

        self::assertSame((string) self::LAB, (string) $this->committed('form_vl')['u-lab']['lab_id']);
    }

    #[RunInSeparateProcess]
    public function testAResultWithNoLabDoesNotClearTheStoredLab(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1]);

        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', ['lab_id' => null])]));

        self::assertSame((string) self::LAB, (string) $this->committed('form_vl')['u-1']['lab_id']);
    }

    #[RunInSeparateProcess]
    public function testTheLabATbSampleWasReferredToLeavesItsTestingLabAlone(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1, 'referred_to_lab_id' => 8]);

        // Lab 8 sends its result on the referring lab's sample.
        self::sts()->receiveResults('tb', ['labId' => 8, 'results' => [self::tbRecord([self::tbTest('MTB')])]]);

        $row = $this->committed('form_tb')['t-1'];
        self::assertSame((string) self::LAB, (string) $row['lab_id']);
        self::assertSame('8', (string) $row['referred_to_lab_id']);
        self::assertSame(['MTB'], self::tbResults($db));
    }

    #[RunInSeparateProcess]
    public function testALabASampleWasMovedAwayFromCannotTakeItBackUntested(): void
    {
        $db = $this->boot();
        // Move Manifest gave this lab's sample to lab 9.
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1, 'lab_id' => 9, 'referring_lab_id' => self::LAB]);

        // The lab received its copy before it heard, and sends it.
        $ack = self::sts()->receiveResults('vl', self::payload([
            self::vlResult('u-1', ['result' => null, 'result_status' => 6]),
        ]), ackByUniqueId: true);

        self::assertSame(['u-1'], $ack, 'acknowledged, so the lab stops sending it');
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('9', (string) $row['lab_id']);
        self::assertNull($row['sample_code'], 'nothing of the copy is saved');
        self::assertFalse($db->isTransactionActive());
    }

    #[RunInSeparateProcess]
    public function testALabASampleWasMovedAwayFromCannotRejectItBack(): void
    {
        $db = $this->boot();
        // Rejected here, then sent on by Move Manifest to be tested at lab 9.
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1, 'lab_id' => 9, 'referring_lab_id' => self::LAB]);

        $ack = self::sts()->receiveResults('vl', self::payload([
            self::vlResult('u-1', ['result' => null, 'result_status' => 4, 'is_sample_rejected' => 'yes']),
        ]), ackByUniqueId: true);

        self::assertSame(['u-1'], $ack, 'acknowledged, so the lab stops sending it');
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('9', (string) $row['lab_id'], 'the move stands');
        self::assertNotSame('4', (string) $row['result_status'], 'the old rejection is not taken');
    }

    /**
     * A rejection with a test behind it is a decision about a tested sample, not a
     * sample set aside: the result is the lab's, and the move gives way to it.
     */
    #[RunInSeparateProcess]
    public function testALabASampleWasMovedAwayFromKeepsItIfItRejectedItAfterTesting(): void
    {
        $db = $this->boot();
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (4, 'Rejected')");
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1, 'lab_id' => 9, 'referring_lab_id' => self::LAB]);

        $ack = self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', [
            'result' => null, 'result_status' => 4, 'is_sample_rejected' => 'yes',
            'sample_tested_datetime' => '2026-09-02 08:00:00',
        ])]));

        self::assertSame(['L-u-1'], $ack);
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame((string) self::LAB, (string) $row['lab_id'], 'the tested sample is the lab\'s');
        self::assertSame('4', (string) $row['result_status']);
        self::assertSame('2026-09-02 08:00:00', $row['sample_tested_datetime']);
    }

    /** The same when the only result is on a test row the lab sent with it. */
    #[RunInSeparateProcess]
    public function testALabATbSampleWasMovedAwayFromKeepsItIfItsTestRowHasAResult(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1, 'lab_id' => 9, 'referring_lab_id' => self::LAB]);

        self::sts()->receiveResults('tb', self::payload([self::tbRecord(
            [self::tbTest('MTB')],
            ['result' => null, 'result_status' => 4, 'is_sample_rejected' => 'yes']
        )]));

        $row = $this->committed('form_tb')['t-1'];
        self::assertSame((string) self::LAB, (string) $row['lab_id'], 'the tested sample is the lab\'s');
        self::assertSame(['MTB'], self::tbResults($db));
    }

    /** A TB rejection with an empty test row is still set aside: the move stands. */
    #[RunInSeparateProcess]
    public function testALabATbSampleWasMovedAwayFromCannotRejectItBackWithAnEmptyTestRow(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1, 'lab_id' => 9, 'referring_lab_id' => self::LAB]);

        $ack = self::sts()->receiveResults('tb', self::payload([self::tbRecord(
            [['tb_test_id' => 9, 'tb_id' => 55, 'test_result' => null, 'test_type' => 'Smear Microscopy']],
            ['result' => null, 'result_status' => 4, 'is_sample_rejected' => 'yes']
        )]), ackByUniqueId: true);

        self::assertSame(['t-1'], $ack, 'acknowledged, so the lab stops sending it');
        $row = $this->committed('form_tb')['t-1'];
        self::assertSame('9', (string) $row['lab_id'], 'the move stands');
        self::assertNotSame('4', (string) $row['result_status'], 'the old rejection is not taken');
        self::assertSame([], self::tbResults($db));
    }

    #[RunInSeparateProcess]
    public function testALabASampleWasMovedAwayFromKeepsItIfItTestedIt(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', ['vl_sample_id' => 1, 'lab_id' => 9, 'referring_lab_id' => self::LAB]);

        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1')]));

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame((string) self::LAB, (string) $row['lab_id'], 'the result is the lab\'s');
        self::assertSame('40', $row['result']);
    }

    #[RunInSeparateProcess]
    public function testAResultTheStsHasNeverSeenIsAdded(): void
    {
        $this->boot();

        // Registered at the lab itself, so the STS gets it first with its result.
        $result = self::vlResult('u-lab', ['remote_sample_code' => null]);
        $ack = self::sts()->receiveResults('vl', self::payload([$result]));

        self::assertSame(['L-u-lab'], $ack);
        self::assertSame('40', $this->committed('form_vl')['u-lab']['result'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testResendingTheSameResultChangesNothingAndIsStillAcknowledged(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1');
        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1')]));
        // Grids sort by this, so a resend must not bring the row back to the top.
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-09-02 08:00:00'");

        // A lab resends after losing the answer to a timeout.
        $ack = self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1')]));

        self::assertSame(['L-u-1'], $ack, 'else the lab keeps sending it');
        self::assertSame('2026-09-02 08:00:00', $this->committed('form_vl')['u-1']['last_modified_datetime']);
    }

    #[RunInSeparateProcess]
    public function testASilentResendKeepsTheStsTimestamp(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1');

        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', ['result' => '60'])]), true);

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('60', $row['result']);
        self::assertSame('2026-09-01 10:00:00', $row['last_modified_datetime']);
    }

    #[RunInSeparateProcess]
    public function testAnAssayAndLotFilledInLaterKeepTheStsTimestamp(): void
    {
        $db = $this->boot();
        LegacyAppHarness::addMigrationColumns('5.7.82', ['form_vl']);
        LegacyAppHarness::addMigrationColumns('5.7.85', ['form_vl']);
        self::stsRequest($db, 'form_vl', 'u-1');
        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1')]));
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-09-02 08:00:00'");

        // The lab filled them in from the analyzer's stored message and sent the row again.
        $ack = self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', [
            'assay_name' => 'HIV-1', 'lot_number' => '399444', 'lot_expiration_date' => '2026-02-14',
            'instrument_serial' => 'M01133', 'analyzer_readings' => '[{"name":"IC","value":"15.70","unit":"CN"}]',
        ])]));

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame(['L-u-1'], $ack);
        self::assertSame('HIV-1', $row['assay_name']);
        self::assertSame('399444', $row['lot_number']);
        self::assertSame('2026-02-14', $row['lot_expiration_date']);
        self::assertSame('M01133', $row['instrument_serial']);
        self::assertSame('2026-09-02 08:00:00', $row['last_modified_datetime']);
    }

    #[RunInSeparateProcess]
    public function testANewResultWithItsAssayStillMovesTheStsTimestamp(): void
    {
        $db = $this->boot();
        LegacyAppHarness::addMigrationColumns('5.7.82', ['form_vl']);
        self::stsRequest($db, 'form_vl', 'u-1');
        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1')]));
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-09-02 08:00:00'");

        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', [
            'result' => '60', 'assay_name' => 'HIV-1',
        ])]));

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('60', $row['result']);
        self::assertNotSame('2026-09-02 08:00:00', $row['last_modified_datetime']);
    }

    #[RunInSeparateProcess]
    public function testColumnsOnlyTheLabHasAreIgnoredAndStsOnlyColumnsAreKept(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', [
            'result_printed_on_sts_datetime' => '2026-09-01 12:00:00', 'sample_package_code' => 'PKG-1',
        ]);

        // A lab on a newer release sends a column this STS does not have yet, and
        // its own print and manifest details, which are not the STS's.
        $ack = self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', [
            'column_added_in_a_later_release' => 'x',
            'result_printed_on_sts_datetime' => null,
            'sample_package_code' => 'LAB-PKG',
        ])]));

        self::assertSame(['L-u-1'], $ack);
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('40', $row['result']);
        self::assertSame('2026-09-01 12:00:00', $row['result_printed_on_sts_datetime']);
        self::assertSame('PKG-1', $row['sample_package_code']);
    }

    /**
     * The STS is updated first, so it usually has columns its labs do not. The
     * payloads here are short on purpose: every column they leave out is one the
     * lab's release does not have.
     */
    #[RunInSeparateProcess]
    public function testALabOnAnOlderReleaseDoesNotBlankWhatItDoesNotHave(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', ['remote_sample' => 'yes', 'is_result_mail_sent' => 'yes']);

        self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1')]));

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('40', $row['result']);
        self::assertSame('yes', $row['remote_sample'], 'what the sync counts count on');
        self::assertSame('yes', $row['is_result_mail_sent'], 'else the result is emailed again');
    }

    #[RunInSeparateProcess]
    public function testANewResultFromALabOnAnOlderReleaseIsStillAdded(): void
    {
        $db = $this->boot();

        // is_result_mail_sent is NOT NULL: sent as NULL, MySQL refused the insert.
        $ack = self::sts()->receiveResults('vl', self::payload([self::vlResult('u-lab')]));

        self::assertSame(['L-u-lab'], $ack);
        $row = $this->committed('form_vl')['u-lab'];
        self::assertSame('40', $row['result']);
        self::assertSame('no', $row['is_result_mail_sent'], 'the column default, not a blank');
    }

    /** A lab can hold these empty. MySQL refused the result each time the lab sent it. */
    #[RunInSeparateProcess]
    public function testAnEmptyValueInAColumnThatNeedsOneDoesNotStopTheResult(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', [
            'remote_sample' => 'yes', 'is_result_mail_sent' => 'yes', 'patient_gender' => 'female',
        ]);
        $empty = ['is_result_mail_sent' => null, 'remote_sample' => '', 'patient_gender' => null];

        $ack = self::sts()->receiveResults('vl', self::payload([
            self::vlResult('u-1', $empty),
            self::vlResult('u-lab', $empty),
        ]));

        self::assertSame(['L-u-1', 'L-u-lab'], $ack);
        $rows = $this->committed('form_vl');
        self::assertSame('40', $rows['u-1']['result']);
        self::assertSame('yes', $rows['u-1']['is_result_mail_sent'], 'the STS keeps its own');
        self::assertSame('yes', $rows['u-1']['remote_sample']);
        self::assertNull($rows['u-1']['patient_gender'], 'a column that may be empty is still cleared');
        self::assertSame('40', $rows['u-lab']['result']);
        self::assertSame('no', $rows['u-lab']['is_result_mail_sent'], 'the column default');
        self::assertSame('no', $rows['u-lab']['remote_sample']);
    }

    #[RunInSeparateProcess]
    public function testAClearedTbResultIsNoLongerFinal(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 'u-1', ['result' => 'MTB detected', 'is_result_finalized' => 'yes']);

        self::sts()->receiveResults('tb', self::payload([['form_data' => self::vlResult('u-1', [
            'result' => null, 'result_status' => 6, 'is_result_finalized' => '',
        ])]]));

        $row = $this->committed('form_tb')['u-1'];
        self::assertNull($row['result']);
        self::assertSame('no', $row['is_result_finalized']);
    }

    /** It must not be saved under the approval of the result before it. */
    #[RunInSeparateProcess]
    public function testAChangedResultWithNoStatusIsNotSaved(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_vl', 'u-1', ['result' => '20', 'result_status' => 7]);

        $ack = self::sts()->receiveResults('vl', self::payload([self::vlResult('u-1', ['result_status' => null])]));

        self::assertSame([], $ack);
        self::assertSame('20', $this->committed('form_vl')['u-1']['result']);
    }

    #[RunInSeparateProcess]
    public function testARecordThatCannotBeSavedCostsOnlyItself(): void
    {
        $db = $this->boot();
        foreach (['u-1', 'u-2', 'u-3'] as $id) {
            self::stsRequest($db, 'form_vl', $id);
        }

        // u-2 is refused by MySQL: no such status (a foreign key, so strict mode or not).
        $ack = self::sts()->receiveResults('vl', self::payload([
            self::vlResult('u-1'),
            self::vlResult('u-2', ['result_status' => 99]),
            self::vlResult('u-3'),
        ]), false, true);

        self::assertSame(['u-1', 'u-3'], $ack, 'the failed one is not acknowledged, so the lab sends it again');
        $rows = $this->committed('form_vl');
        self::assertSame('40', $rows['u-1']['result']);
        self::assertNull($rows['u-2']['result'], 'nothing half-saved');
        self::assertSame('40', $rows['u-3']['result']);
        self::assertFalse($db->isTransactionActive());
    }

    #[RunInSeparateProcess]
    public function testARecordWithNothingToMatchOnIsNeitherSavedNorAcknowledged(): void
    {
        $db = $this->boot();

        $ack = self::sts()->receiveResults('vl', self::payload([
            ['sample_code' => 'NO-LAB', 'result' => '40', 'result_status' => 7],
            self::vlResult('u-ok', ['remote_sample_code' => null]),
        ]));

        self::assertSame(['L-u-ok'], $ack);
        self::assertSame(['u-ok'], array_keys($this->committed('form_vl')), 'no orphan row to duplicate next sync');
        self::assertFalse($db->isTransactionActive());
    }

    #[RunInSeparateProcess]
    public function testAPayloadThatIsNotUsableSavesNothing(): void
    {
        $db = $this->boot();

        self::assertSame([], self::sts()->receiveResults('vl', '{"labId": 7, "results": [ {"unique_'));
        self::assertSame([], self::sts()->receiveResults('vl', ['labId' => self::LAB]));
        self::assertSame([], self::sts()->receiveResults('vl', self::payload([null, [], ''])));
        self::assertSame([], $this->committed('form_vl'));
        self::assertFalse($db->isTransactionActive());
    }

    #[RunInSeparateProcess]
    public function testATbRecordWithoutFormDataDoesNotLoseTheRecordsAfterIt(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-2');

        $ack = self::sts()->receiveResults('tb', self::payload([
            ['data_from_tests' => []],
            ['form_data' => self::vlResult('t-2', ['result' => 'Positive']), 'data_from_tests' => []],
        ]));

        self::assertSame(['L-t-2'], $ack);
        self::assertFalse($db->isTransactionActive(), 'a skipped record left its transaction open');
        self::assertSame(
            'Positive',
            $this->committed('form_tb')['t-2']['result'] ?? null,
            'acknowledged, so it has to be committed: the lab will not send it again'
        );
    }

    #[RunInSeparateProcess]
    public function testTbTestRowsAreReplacedNotAddedOnResend(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1]);
        $record = static fn(array $tests): array => [
            'form_data' => self::vlResult('t-1', ['result' => 'Positive']),
            'data_from_tests' => $tests,
        ];
        $test = static fn(int $id, string $result): array => [
            'tb_test_id' => $id, 'tb_id' => 55, 'test_result' => $result, 'updated_datetime' => '2026-09-01 11:00:00',
        ];

        self::sts()->receiveResults('tb', self::payload([$record([$test(1, 'MTB'), $test(2, 'RIF')])]));
        // The lab re-tested: one test now, with a new result.
        self::sts()->receiveResults('tb', self::payload([$record([$test(3, 'MTB not detected')])]));

        $tests = $db->rawQuery('SELECT tb_id, test_result FROM tb_tests ORDER BY tb_test_id');
        self::assertSame([['tb_id' => 1, 'test_result' => 'MTB not detected']], array_map(
            static fn(array $row): array => ['tb_id' => (int) $row['tb_id'], 'test_result' => $row['test_result']],
            $tests
        ), 'on the STS row, not the lab row id');
    }

    /** A TB result with its test rows, as the lab sends it. */
    private static function tbRecord(?array $tests, array $form = []): array
    {
        $record = ['form_data' => self::vlResult('t-1', $form + ['result' => 'Positive'])];
        if ($tests !== null) {
            $record['data_from_tests'] = $tests;
        }
        return $record;
    }

    private static function tbTest(string $result): array
    {
        return [
            'tb_test_id' => 9, 'tb_id' => 55, 'test_result' => $result, 'updated_datetime' => '2026-09-01 11:00:00',
        ];
    }

    #[RunInSeparateProcess]
    public function testTbTestRowsTheLabRemovedAreRemovedOnTheSts(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1]);

        self::stsRequest($db, 'form_tb', 't-2', ['tb_id' => 2]);
        $db->insert('tb_tests', ['tb_id' => 2, 'test_result' => 'Negative']);

        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('MTB')])]));
        // The lab deleted its only test.
        self::sts()->receiveResults('tb', self::payload([self::tbRecord([])]));

        self::assertSame(
            [['tb_id' => 2, 'test_result' => 'Negative']],
            array_map(
                static fn(array $row): array => ['tb_id' => (int) $row['tb_id'], 'test_result' => $row['test_result']],
                $db->rawQuery('SELECT tb_id, test_result FROM tb_tests')
            ),
            'only the sample the lab sent loses its tests'
        );
    }

    #[RunInSeparateProcess]
    public function testTbTestRowsAreKeptWhenTheLabSentNone(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1]);

        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('MTB')])]));
        // No data_from_tests at all: the sender said nothing about test rows.
        self::sts()->receiveResults('tb', self::payload([self::tbRecord(null)]));

        self::assertSame(1, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM tb_tests')['n']);
    }

    #[RunInSeparateProcess]
    public function testALabThatReferredTheSampleAwayDoesNotClearTheTestRows(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1]);

        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('MTB')])]));
        // The sample is referred to lab 8, so lab 7 has no rows of its own.
        $db->rawQuery('UPDATE form_tb SET referred_to_lab_id = 8');
        self::sts()->receiveResults('tb', self::payload([self::tbRecord([], ['referred_to_lab_id' => 8])]));
        $db->rawQuery('UPDATE form_tb SET referred_to_lab_id = NULL');
        // A lab that is not the sample's testing lab cannot claim to be it.
        self::sts()->receiveResults('tb', ['labId' => 9, 'results' => [self::tbRecord([], ['lab_id' => 9])]]);

        self::assertSame(1, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM tb_tests')['n']);
    }

    /** @return list<string> */
    private static function tbResults($db): array
    {
        return array_column($db->rawQuery('SELECT test_result FROM tb_tests ORDER BY tb_test_id'), 'test_result');
    }

    #[RunInSeparateProcess]
    public function testTheReferringLabDoesNotReplaceTheReceivingLabsTests(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1, 'referred_to_lab_id' => 8]);

        self::sts()->receiveResults('tb', ['labId' => 8, 'results' => [self::tbRecord([self::tbTest('MTB')])]]);
        // Lab 7 referred the sample away and resends its older copy.
        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('Negative')])]));

        self::assertSame(['MTB'], self::tbResults($db));
    }

    #[RunInSeparateProcess]
    public function testTheReceivingLabCanClearItsTests(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1, 'referred_to_lab_id' => 8]);

        self::sts()->receiveResults('tb', ['labId' => 8, 'results' => [self::tbRecord([self::tbTest('MTB')])]]);
        self::sts()->receiveResults('tb', ['labId' => 8, 'results' => [self::tbRecord([])]]);

        self::assertSame([], self::tbResults($db));
    }

    #[RunInSeparateProcess]
    public function testResendingTheSameTestsKeepsTheRowsAndLogsNothing(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1]);

        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('MTB')])]));
        $id = $db->rawQueryOne('SELECT tb_test_id FROM tb_tests')['tb_test_id'];
        $logged = (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM audit_log')['n'];
        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('MTB')])]));

        self::assertSame($id, $db->rawQueryOne('SELECT tb_test_id FROM tb_tests')['tb_test_id']);
        self::assertSame($logged, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM audit_log')['n']);
    }

    #[RunInSeparateProcess]
    public function testReplacedTestRowsAreKeptInTheAuditLog(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1]);

        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('MTB')])]));
        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('Negative')])]));

        self::assertSame(['Negative'], self::tbResults($db));
        $kept = $db->rawQueryOne(
            "SELECT row_data FROM audit_log WHERE form_table = 'tb_tests' AND action = 'delete'"
        );
        self::assertSame('MTB', json_decode((string) $kept['row_data'], true)['test_result'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testClearedTestRowsAreKeptInTheAuditLog(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_tb', 't-1', ['tb_id' => 1]);

        self::sts()->receiveResults('tb', self::payload([self::tbRecord([self::tbTest('MTB')])]));
        self::sts()->receiveResults('tb', self::payload([self::tbRecord([])]));

        $kept = $db->rawQueryOne(
            "SELECT action, row_data FROM audit_log WHERE form_table = 'tb_tests' AND action = 'delete'"
        );
        self::assertSame('delete', $kept['action'] ?? null);
        self::assertSame('MTB', json_decode((string) $kept['row_data'], true)['test_result'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testCovid19TestRowsArriveWithTheirValues(): void
    {
        $db = $this->boot();
        self::stsRequest($db, 'form_covid19', 'c-1', ['covid19_id' => 1]);

        // The lab sends COVID-19 rows keyed by its own sample id, then by test id.
        self::sts()->receiveResults('covid19', self::payload([[
            'form_data' => self::vlResult('c-1', ['result' => 'negative']),
            'data_from_tests' => [55 => [
                3 => ['test_id' => 3, 'covid19_id' => 55, 'test_name' => 'PCR', 'result' => 'negative'],
                4 => ['test_id' => 4, 'covid19_id' => 55, 'test_name' => 'Antigen', 'result' => 'positive'],
            ]],
        ]]));

        $tests = $db->rawQuery('SELECT covid19_id, test_name, result FROM covid19_tests ORDER BY test_id');
        self::assertSame([
            ['covid19_id' => 1, 'test_name' => 'PCR', 'result' => 'negative'],
            ['covid19_id' => 1, 'test_name' => 'Antigen', 'result' => 'positive'],
        ], array_map(
            static fn(array $row): array => ['covid19_id' => (int) $row['covid19_id']] + $row,
            $tests
        ));
    }

    /** A referral manifest as a lab sends it with its TB results. */
    private static function manifest(string $code, array $values = []): array
    {
        return $values + [
            'manifest_id' => 77, 'manifest_code' => $code, 'manifest_type' => 'referral', 'module' => 'tb',
            'added_by' => 'lab-user', 'manifest_status' => 'pending', 'lab_id' => self::LAB,
            'number_of_samples' => 2, 'last_modified_datetime' => '2026-09-01 10:00:00',
        ];
    }

    #[RunInSeparateProcess]
    public function testReferralManifestsAreAddedUpdatedAndLeftAloneWhenUnchanged(): void
    {
        $db = $this->boot();
        self::sts()->receiveReferralManifests('tb', [self::manifest('REF-0')]);

        self::assertSame(
            ['inserted' => 1, 'updated' => 0, 'skipped' => 0, 'errors' => 0],
            self::sts()->receiveReferralManifests('tb', [self::manifest('REF-1')])
        );
        self::assertSame(
            ['inserted' => 0, 'updated' => 0, 'skipped' => 1, 'errors' => 0],
            self::sts()->receiveReferralManifests('tb', [self::manifest('REF-1')]),
            'sent again unchanged'
        );
        self::assertSame(
            ['inserted' => 0, 'updated' => 1, 'skipped' => 0, 'errors' => 0],
            self::sts()->receiveReferralManifests('tb', [self::manifest('REF-1', ['number_of_samples' => 3])])
        );

        $rows = $db->rawQuery("SELECT * FROM specimen_manifests WHERE manifest_code = 'REF-1'");
        self::assertCount(1, $rows);
        self::assertNotSame(77, (int) $rows[0]['manifest_id'], 'the lab row id is not the STS one');
        self::assertSame(3, (int) $rows[0]['number_of_samples']);
        self::assertSame(2, (int) $db->rawQueryOne(
            "SELECT number_of_samples FROM specimen_manifests WHERE manifest_code = 'REF-0'"
        )['number_of_samples'], 'another manifest is not changed');
    }

    #[RunInSeparateProcess]
    public function testOnlyReferralManifestsWithACodeAreTaken(): void
    {
        $db = $this->boot();

        $stats = self::sts()->receiveReferralManifests('tb', [
            self::manifest('COL-1', ['manifest_type' => 'collection']),
            self::manifest('', ['manifest_code' => null]),
            null,
            'junk',
            self::manifest('REF-1'),
        ]);

        self::assertSame(['inserted' => 1, 'updated' => 0, 'skipped' => 4, 'errors' => 0], $stats);
        $stored = array_column($db->rawQuery('SELECT manifest_code FROM specimen_manifests'), 'manifest_code');
        self::assertSame(['REF-1'], $stored);
    }

    #[RunInSeparateProcess]
    public function testAManifestCodeThatIsNotTextLeavesEveryManifestAlone(): void
    {
        $db = $this->boot();
        self::sts()->receiveReferralManifests('tb', [self::manifest('REF-1'), self::manifest('REF-2')]);

        $stats = self::sts()->receiveReferralManifests('tb', [
            self::manifest('', ['manifest_code' => true, 'number_of_samples' => 9]),
            self::manifest('', ['manifest_code' => ['REF-1'], 'number_of_samples' => 9]),
        ]);

        self::assertSame(['inserted' => 0, 'updated' => 0, 'skipped' => 2, 'errors' => 0], $stats);
        $stored = $db->rawQuery(
            'SELECT manifest_code, number_of_samples FROM specimen_manifests ORDER BY manifest_code'
        );
        self::assertSame(
            [['REF-1', 2], ['REF-2', 2]],
            array_map(static fn(array $row): array => [$row['manifest_code'], (int) $row['number_of_samples']], $stored)
        );
    }

    #[RunInSeparateProcess]
    public function testAManifestFromALabOnAnOlderReleaseDoesNotBlankWhatItDoesNotHave(): void
    {
        $db = $this->boot();
        self::sts()->receiveReferralManifests('tb', [self::manifest('REF-1')]);
        $db->rawQuery(
            "UPDATE specimen_manifests SET manifest_print_history = JSON_ARRAY('printed') WHERE manifest_code = 'REF-1'"
        );

        $older = self::manifest('REF-1', ['manifest_status' => 'received']);
        unset($older['manifest_print_history']);
        self::sts()->receiveReferralManifests('tb', [$older]);

        $row = $db->rawQueryOne("SELECT * FROM specimen_manifests WHERE manifest_code = 'REF-1'");
        self::assertSame('received', $row['manifest_status']);
        self::assertSame('["printed"]', $row['manifest_print_history']);
    }

    #[RunInSeparateProcess]
    public function testAManifestThatCannotBeSavedCostsOnlyItself(): void
    {
        $db = $this->boot();
        // Stands in for any failure saving a manifest.
        $db->rawQuery(
            "ALTER TABLE specimen_manifests ADD CONSTRAINT refuse_manifest CHECK (manifest_status <> 'refused')"
        );

        $stats = self::sts()->receiveReferralManifests('tb', [
            self::manifest('REF-1'),
            self::manifest('REF-2', ['manifest_status' => 'refused']),
            self::manifest('REF-3'),
        ]);

        self::assertSame(['inserted' => 2, 'updated' => 0, 'skipped' => 0, 'errors' => 1], $stats);
        $stored = $db->rawQuery('SELECT manifest_code FROM specimen_manifests ORDER BY manifest_code');
        self::assertSame(['REF-1', 'REF-3'], array_column($stored, 'manifest_code'));
    }
}
