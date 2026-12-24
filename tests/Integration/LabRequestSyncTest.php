<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\LabRequestSyncService;
use App\Services\SampleWithdrawalService;
use mysqli;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A lab saving the requests it pulled from the STS (requests-receiver.php).
 *
 * What is reported saved goes back to the STS in the lab's receipt and is not
 * sent again, and what the lab has entered itself (results, its own codes) must
 * survive every later pull. Rows are read back through a second connection, so
 * a transaction left open shows up as missing data.
 *
 * The STS side is a copy of each table (CREATE TABLE ... LIKE), and a payload is
 * SELECT * from it, which is what requests.php sends: every column the STS has,
 * with its defaults.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class LabRequestSyncTest extends TestCase
{
    private const LAB = 7;

    private const OTHER_LAB = 5;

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
        $this->database = TestRun::database('intelis_lab_request_sync_test');
        // getTableFieldsAsArray() reads columns from SYSTEM_CONFIG's database.
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', [
                'database' => ['db' => $this->database],
                'modules' => ['vl' => true, 'tb' => true, 'covid19' => true, 'generic-tests' => true],
            ]);
        }
        $db = LegacyAppHarness::boot($this->database, [
            'system_config', 'global_config', 's_vlsm_instance', 'r_sample_status', 'form_vl', 'form_tb',
            'tb_tests', 'form_generic', 'generic_test_results', 'form_covid19', 'covid19_tests',
            'covid19_patient_symptoms', 'covid19_patient_comorbidities',
        ]);
        $this->booted = true;
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (6, 'Registered'), (7, 'Accepted')");
        LegacyAppHarness::addMigrationColumns('5.7.82', ['form_vl']);
        LegacyAppHarness::addMigrationColumns('5.7.85', ['form_vl']);
        foreach (['form_vl', 'form_tb', 'form_generic', 'form_covid19'] as $table) {
            $db->rawQuery("CREATE TABLE `sts_$table` LIKE `$table`");
        }
        return $db;
    }

    private static function sync(): LabRequestSyncService
    {
        return ContainerRegistry::get(LabRequestSyncService::class);
    }

    /** The STS's copy of a request, as requests.php sends it. */
    private static function stsRow($db, string $table, array $values): array
    {
        $db->insert("sts_$table", $values + [
            'lab_id' => self::LAB, 'facility_id' => 1, 'vlsm_instance_id' => 'sts-instance',
            'sample_collection_date' => '2026-09-01 09:00:00', 'result_status' => 6,
            'last_modified_datetime' => '2026-09-01 10:00:00', 'data_sync' => 0,
        ]);
        return $db->rawQueryOne("SELECT * FROM `sts_$table` WHERE unique_id = ?", [$values['unique_id']]);
    }

    /** A VL request as the STS holds it, before the lab has done anything. */
    private static function vlRequest($db, string $uniqueId, array $values = []): array
    {
        return self::stsRow($db, 'form_vl', $values + [
            'unique_id' => $uniqueId, 'remote_sample_code' => "R-$uniqueId", 'remote_sample' => 'yes',
            'patient_art_no' => "ART-$uniqueId", 'patient_first_name' => 'Ada',
        ]);
    }

    /**
     * What another connection sees: only committed rows.
     *
     * @return array<string, array<string, mixed>> keyed by unique_id
     */
    private function committed(string $table, string $key = 'unique_id'): array
    {
        $mysqli = new mysqli(
            (string) getenv('INTELIS_TEST_DB_HOST'),
            (string) getenv('INTELIS_TEST_DB_USER'),
            (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
            $this->database,
            (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
        );
        $rows = $mysqli->query("SELECT * FROM `$table` ORDER BY `$key`")->fetch_all(MYSQLI_ASSOC);
        $mysqli->close();
        return array_column($rows, null, $key);
    }

    #[RunInSeparateProcess]
    public function testANewRequestIsAddedToTheLab(): void
    {
        $db = $this->boot();
        $request = self::vlRequest($db, 'u-1', ['vl_sample_id' => 555]);

        $result = self::sync()->saveModule('vl', [$request], 'tx-1');

        self::assertSame(['u-1'], $result['saved']);
        self::assertSame([], $result['failed']);
        self::assertSame(1, $result['inserts']);
        $row = $this->committed('form_vl')['u-1'] ?? null;
        self::assertNotNull($row, 'committed');
        self::assertNotSame('555', (string) $row['vl_sample_id'], 'the STS row id is not the lab one');
        self::assertSame('0', (string) $row['data_sync'], 'the lab still has to send its result');
        self::assertSame('vlsts', $row['source_of_request']);
        self::assertSame('R-u-1', $row['remote_sample_code']);
        self::assertFalse($db->isTransactionActive());
    }

    #[RunInSeparateProcess]
    public function testPullingAnUnchangedRequestAgainChangesNothingAndReportsItSaved(): void
    {
        $db = $this->boot();
        $request = self::vlRequest($db, 'u-1');
        self::sync()->saveModule('vl', [$request], 'tx-1');
        // Grids sort by this, so a re-pull must not bring the row back to the top.
        $db->rawQuery("UPDATE form_vl SET last_modified_datetime = '2026-09-02 08:00:00'");

        // The STS sends it again: its answer to the receipt was lost.
        $result = self::sync()->saveModule('vl', [$request], 'tx-2');

        self::assertSame(['u-1'], $result['saved'], 'else the STS keeps sending it');
        self::assertSame(0, $result['updates']);
        self::assertCount(1, $this->committed('form_vl'), 'not added twice');
        self::assertSame('2026-09-02 08:00:00', $this->committed('form_vl')['u-1']['last_modified_datetime']);
    }

    /** The STS copy may hold no Xpert or LAM result, or an older one. The lab's stays, with its date. */
    #[RunInSeparateProcess]
    public function testTheStsCannotOverwriteTheLabsXpertAndLamResults(): void
    {
        $db = $this->boot();
        $sts = [
            'unique_id' => 'u-1', 'remote_sample_code' => 'R-1', 'patient_name' => 'Ada',
            'xpert_mtb_result' => '6', 'xpert_result_date' => '2026-08-01',
            'tb_lam_result' => '3', 'tblam_result_date' => '2026-08-01',
        ];
        self::sync()->saveModule('tb', [self::stsRow($db, 'form_tb', $sts)], 'tx-1');
        $added = $this->committed('form_tb')['u-1'];
        foreach (['xpert_mtb_result', 'xpert_result_date', 'tb_lam_result', 'tblam_result_date'] as $column) {
            self::assertNull($added[$column], "$column is the lab's to enter");
        }
        $entered = [
            'xpert_mtb_result' => '7', 'xpert_result_date' => '2026-09-03',
            'tb_lam_result' => '4', 'tblam_result_date' => '2026-09-04',
        ];
        $db->whereEq('unique_id', 'u-1');
        $db->update('form_tb', $entered);

        $none = array_fill_keys(array_keys($entered), null);
        foreach ([['patient_name' => 'Grace'], ['patient_name' => 'Hope'] + $none] as $n => $change) {
            $db->whereEq('unique_id', 'u-1');
            $db->update('sts_form_tb', $change + ['last_modified_datetime' => '2026-09-0' . (5 + $n) . ' 10:00:00']);
            $request = $db->rawQueryOne("SELECT * FROM sts_form_tb WHERE unique_id = 'u-1'");
            self::sync()->saveModule('tb', [$request], "tx-again-$n");

            $row = $this->committed('form_tb')['u-1'];
            self::assertSame($change['patient_name'], $row['patient_name'], 'the correction arrives');
            self::assertEquals($entered, array_intersect_key($row, $entered), 'the results stay');
        }
    }

    #[RunInSeparateProcess]
    public function testTheStsCannotOverwriteWhatTheLabHasEntered(): void
    {
        $db = $this->boot();
        self::sync()->saveModule('vl', [self::vlRequest($db, 'u-1')], 'tx-1');
        // The lab receives, codes and tests the sample.
        $db->rawQuery(
            "UPDATE form_vl SET sample_code = 'LAB-1', lab_assigned_code = 'LAC-9', result = '40',
                result_status = 7, sample_tested_datetime = '2026-09-03 10:00:00', is_sample_rejected = 'no'
                WHERE unique_id = 'u-1'"
        );

        // Then the STS corrects the patient's name and sends its copy, which has
        // none of the lab's work in it.
        $db->rawQuery("UPDATE sts_form_vl SET patient_first_name = 'Adah' WHERE unique_id = 'u-1'");
        $stsCopy = $db->rawQueryOne("SELECT * FROM sts_form_vl WHERE unique_id = 'u-1'");
        $result = self::sync()->saveModule('vl', [$stsCopy], 'tx-2');

        self::assertSame(['u-1'], $result['saved']);
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('Adah', $row['patient_first_name'], 'the STS owns the request details');
        self::assertSame('LAB-1', $row['sample_code']);
        self::assertSame('LAC-9', $row['lab_assigned_code']);
        self::assertSame('40', $row['result']);
        self::assertSame('7', (string) $row['result_status']);
        self::assertSame('2026-09-03 10:00:00', $row['sample_tested_datetime']);
    }

    /** @return iterable<string, array{string, string, array<string, ?string>, array<string, ?string>}> */
    public static function answersOfTheSts(): iterable
    {
        $saved = ['patient_art_no' => 'ART-1', 'patient_first_name' => 'Ada', 'is_encrypted' => 'yes'];
        $blank = ['patient_art_no' => null, 'patient_first_name' => null, 'is_encrypted' => 'no'];
        $typed = ['patient_art_no' => 'X', 'patient_first_name' => 'Adah', 'is_encrypted' => 'no'];

        yield 'registered in the lab, blank' => ['4', 'no', $blank, $saved];
        yield 'registered in the lab, another name typed on the STS' => ['4', 'no', $typed, $saved];
        yield 'registered on the STS, blank' => ['4', 'yes', $blank, $saved];
        yield 'registered on the STS, corrected there' => ['4', 'yes', $typed, ['is_encrypted' => 'yes'] + $typed];
        yield 'another form' => ['1', 'no', $typed, $typed];
    }

    /**
     * The lab does not send the name and ID of these patients, so the STS has none to give.
     *
     * @param array<string, ?string> $fromSts
     * @param array<string, ?string> $expected
     */
    #[DataProvider('answersOfTheSts')]
    #[RunInSeparateProcess]
    public function testAPullKeepsTheNameOfADefencePatient(
        string $form,
        string $registeredOnSts,
        array $fromSts,
        array $expected
    ): void {
        $db = $this->boot();
        $db->insert('global_config', ['display_name' => 'Form', 'name' => 'vl_form', 'value' => $form]);
        $request = self::vlRequest($db, 'u-1', [
            'patient_art_no' => 'ART-1', 'is_encrypted' => 'yes', 'remote_sample' => $registeredOnSts,
        ]);
        self::sync()->saveModule('vl', [$request], 'tx-1');

        self::sync()->saveModule('vl', [$fromSts + ['patient_gender' => 'female'] + $request], 'tx-2');

        $row = $this->committed('form_vl')['u-1'];
        self::assertEquals($expected, array_intersect_key($row, $expected));
        self::assertSame('female', $row['patient_gender'], 'the rest of the request is updated');
    }

    #[RunInSeparateProcess]
    public function testTheStsCannotBlankTheInstrumentTheLabTestedOn(): void
    {
        $db = $this->boot();
        self::sync()->saveModule('vl', [self::vlRequest($db, 'u-1')], 'tx-1');
        // The lab imports the result from its instrument file.
        $db->rawQuery(
            "UPDATE form_vl SET instrument_id = 'inst-1', assay_name = 'HIV1.0mlDBS', lot_number = '417517',
                lot_expiration_date = '2026-12-31', instrument_model = 'Alinity m', instrument_serial = 'M01133',
                analyzer_run_id = 'RUN-1', analyzer_message = 'U06T Pipetting anomaly',
                analyzer_readings = '[{\"name\":\"IC\",\"value\":\"15.70\",\"unit\":\"CN\"}]',
                result = '40', result_status = 7
                WHERE unique_id = 'u-1'"
        );

        // Before the lab sends its result up, the STS edits the request and sends its
        // copy, which has no instrument, assay or lot yet.
        $db->rawQuery("UPDATE sts_form_vl SET patient_first_name = 'Adah' WHERE unique_id = 'u-1'");
        $stsCopy = $db->rawQueryOne("SELECT * FROM sts_form_vl WHERE unique_id = 'u-1'");
        self::sync()->saveModule('vl', [$stsCopy], 'tx-2');

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('Adah', $row['patient_first_name']);
        self::assertSame('inst-1', $row['instrument_id']);
        self::assertSame('HIV1.0mlDBS', $row['assay_name']);
        self::assertSame('417517', $row['lot_number']);
        self::assertSame('2026-12-31', $row['lot_expiration_date']);
        foreach (['instrument_model', 'instrument_serial', 'analyzer_run_id', 'analyzer_message'] as $column) {
            self::assertNotNull($row[$column], $column);
        }
        self::assertNotNull($row['analyzer_readings']);
    }

    #[RunInSeparateProcess]
    public function testCodesTheLabHasNotSetYetAreFilledFromTheSts(): void
    {
        $db = $this->boot();
        // Registered at the lab from a manifest, before the STS had given it a code.
        $db->insert('form_vl', [
            'unique_id' => 'u-1', 'lab_id' => self::LAB, 'facility_id' => 1, 'vlsm_instance_id' => 'lab',
            'sample_collection_date' => '2026-09-01 09:00:00', 'result_status' => 6,
        ]);

        self::sync()->saveModule('vl', [self::vlRequest($db, 'u-1', ['lab_assigned_code' => 'LAC-1'])], 'tx-1');

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('R-u-1', $row['remote_sample_code']);
        self::assertSame('LAC-1', $row['lab_assigned_code']);
    }

    #[RunInSeparateProcess]
    public function testARequestTheLabCannotSaveIsReportedFailedAndCostsOnlyItself(): void
    {
        $db = $this->boot();
        $requests = [self::vlRequest($db, 'u-1'), self::vlRequest($db, 'u-2'), self::vlRequest($db, 'u-3')];
        // MySQL refuses it: no such status (a foreign key, so strict mode or not).
        $requests[1]['result_status'] = 99;

        $result = self::sync()->saveModule('vl', $requests, 'tx-1');

        self::assertSame(['u-1', 'u-3'], $result['saved']);
        self::assertSame(['u-2'], array_column($result['failed'], 'unique_id'));
        self::assertNotEmpty($result['failed'][0]['reason'], 'the STS shows it to whoever has to fix it');
        self::assertSame(['u-1', 'u-3'], array_keys($this->committed('form_vl')));
        self::assertFalse($db->isTransactionActive());
    }

    #[RunInSeparateProcess]
    public function testARequestWithNothingToMatchOnIsNotAdded(): void
    {
        $db = $this->boot();
        $request = self::vlRequest($db, 'u-x');
        // Nothing left to find it by next time, so adding it would add it again on every pull.
        $request['unique_id'] = $request['remote_sample_code'] = $request['lab_id'] = $request['facility_id'] = null;
        $request['sample_code'] = 'S-1';

        $result = self::sync()->saveModule('vl', [$request], 'tx-1');

        self::assertSame(1, $result['failures']);
        self::assertSame([], $result['saved']);
        self::assertSame([], $this->committed('form_vl'));
    }

    #[RunInSeparateProcess]
    public function testJunkInThePullDoesNotStopTheRest(): void
    {
        $db = $this->boot();

        $result = self::sync()->saveModule('vl', [null, 'junk', [], 42, self::vlRequest($db, 'u-ok')], 'tx-1');

        self::assertSame(['u-ok'], $result['saved']);
        self::assertSame(['u-ok'], array_keys($this->committed('form_vl')));
        self::assertFalse($db->isTransactionActive());
    }

    #[RunInSeparateProcess]
    public function testADryRunSavesNothingAndConfirmsNothing(): void
    {
        $db = $this->boot();

        $result = self::sync()->saveModule('vl', [self::vlRequest($db, 'u-1')], 'tx-1', false, true);

        self::assertSame(1, $result['inserts'], 'it reports what it would do');
        self::assertSame([], $result['saved'], 'and tells the STS nothing');
        self::assertSame([], $this->committed('form_vl'));
        self::assertFalse($db->isTransactionActive());
    }

    /** The lab is ahead of the STS: it has a column the STS does not send. */
    #[RunInSeparateProcess]
    public function testColumnsTheStsDoesNotSendAreLeftAlone(): void
    {
        $db = $this->boot();
        self::sync()->saveModule('vl', [self::vlRequest($db, 'u-1')], 'tx-1');
        $db->rawQuery("UPDATE form_vl SET patient_mobile_number = '0999' WHERE unique_id = 'u-1'");

        $db->rawQuery("UPDATE sts_form_vl SET patient_first_name = 'Adah' WHERE unique_id = 'u-1'");
        $stsCopy = $db->rawQueryOne("SELECT * FROM sts_form_vl WHERE unique_id = 'u-1'");
        unset($stsCopy['patient_mobile_number']);
        self::sync()->saveModule('vl', [$stsCopy], 'tx-2');

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('Adah', $row['patient_first_name']);
        self::assertSame('0999', $row['patient_mobile_number']);
    }

    #[RunInSeparateProcess]
    public function testATbRequestArrivesWithItsTestsUnderTheLabsOwnRow(): void
    {
        $db = $this->boot();
        $request = self::stsRow($db, 'form_tb', [
            'tb_id' => 900, 'unique_id' => 't-1', 'remote_sample_code' => 'R-t-1',
        ]);
        $request['data_from_tests'] = [[
            'tb_test_id' => 31, 'tb_id' => 900, 'test_result' => 'MTB detected',
            'updated_datetime' => '2026-09-01 11:00:00',
        ]];

        $result = self::sync()->saveModule('tb', [$request], 'tx-1');

        self::assertSame(['t-1'], $result['saved']);
        $tbId = (int) $this->committed('form_tb')['t-1']['tb_id'];
        self::assertNotSame(900, $tbId);
        $tests = $db->rawQuery('SELECT tb_id, test_result FROM tb_tests');
        self::assertSame([['tb_id' => $tbId, 'test_result' => 'MTB detected']], array_map(
            static fn(array $row): array => ['tb_id' => (int) $row['tb_id'], 'test_result' => $row['test_result']],
            $tests
        ));
    }

    #[RunInSeparateProcess]
    public function testATbRequestWhoseTestsCannotBeSavedIsNotSavedHalfway(): void
    {
        $db = $this->boot();
        $request = self::stsRow($db, 'form_tb', ['unique_id' => 't-1', 'remote_sample_code' => 'R-t-1']);
        $request['data_from_tests'] = [['tb_test_id' => 1, 'test_result' => 'refused']];
        // Stands in for any failure saving a test row.
        $db->rawQuery("ALTER TABLE tb_tests ADD CONSTRAINT refuse_test CHECK (test_result <> 'refused')");

        $result = self::sync()->saveModule('tb', [$request], 'tx-1');

        self::assertSame(['t-1'], array_column($result['failed'], 'unique_id'));
        self::assertSame([], $this->committed('form_tb'), 'the request goes with its tests or not at all');
        self::assertSame([], $this->committed('tb_tests', 'tb_test_id'));
    }

    /** @return list<array{int, string}> [parent id, result] per test row, as another connection sees them */
    private function testRows(string $table, string $parentKey, string $resultKey, string $key): array
    {
        return array_values(array_map(
            static fn(array $row): array => [(int) $row[$parentKey], (string) $row[$resultKey]],
            $this->committed($table, $key)
        ));
    }

    #[RunInSeparateProcess]
    public function testTheLabsOwnTbTestsSurviveARePull(): void
    {
        $db = $this->boot();
        $request = self::stsRow($db, 'form_tb', ['unique_id' => 't-1', 'remote_sample_code' => 'R-t-1']);
        $request['data_from_tests'] = [['tb_test_id' => 31, 'test_result' => 'From the STS']];
        self::sync()->saveModule('tb', [$request], 'tx-1');
        $tbId = (int) $this->committed('form_tb')['t-1']['tb_id'];
        // The lab tests the sample: its own rows now.
        $db->rawQuery('DELETE FROM tb_tests');
        $db->insert('tb_tests', ['tb_id' => $tbId, 'lab_id' => self::LAB, 'test_result' => 'MTB detected']);
        $db->insert('tb_tests', ['tb_id' => $tbId, 'lab_id' => self::LAB, 'test_result' => 'Rif resistant']);
        $before = $this->committed('tb_tests', 'tb_test_id');

        // The STS sends the request again (edited there), with its older copy of the tests.
        $request['patient_name'] = 'Edited on the STS';
        $result = self::sync()->saveModule('tb', [$request], 'tx-2');

        self::assertSame(['t-1'], $result['saved']);
        self::assertSame('Edited on the STS', $this->committed('form_tb')['t-1']['patient_name']);
        self::assertSame($before, $this->committed('tb_tests', 'tb_test_id'), 'not replaced, not added to');
    }

    #[RunInSeparateProcess]
    public function testTbTestsFromTheStsArriveWhenTheLabHasNoneYet(): void
    {
        $db = $this->boot();
        $request = self::stsRow($db, 'form_tb', ['unique_id' => 't-1', 'remote_sample_code' => 'R-t-1']);
        self::sync()->saveModule('tb', [$request], 'tx-1');

        // Tested at the referring lab after the first pull.
        $request['data_from_tests'] = [['tb_test_id' => 31, 'test_result' => 'MTB detected']];
        self::sync()->saveModule('tb', [$request], 'tx-2');

        $tbId = (int) $this->committed('form_tb')['t-1']['tb_id'];
        self::assertSame(
            [[$tbId, 'MTB detected']],
            $this->testRows('tb_tests', 'tb_id', 'test_result', 'tb_test_id')
        );
    }

    #[RunInSeparateProcess]
    public function testTheLabsOwnCovid19TestsSurviveARePull(): void
    {
        $db = $this->boot();
        $stsTest = static fn(string $result): array => [
            'test_id' => 5, 'test_name' => 'PCR', 'sample_tested_datetime' => '2026-09-01 12:00:00',
            'result' => $result,
        ];
        $request = self::stsRow($db, 'form_covid19', ['unique_id' => 'c-1', 'remote_sample_code' => 'R-c-1']);
        $request['data_from_tests'] = [$stsTest('negative')];
        self::sync()->saveModule('covid19', [$request], 'tx-1');
        $covidId = (int) $this->committed('form_covid19')['c-1']['covid19_id'];
        self::assertSame([[$covidId, 'negative']], $this->testRows('covid19_tests', 'covid19_id', 'result', 'test_id'));
        $db->rawQuery("UPDATE covid19_tests SET result = 'positive'");

        $request['data_from_tests'] = [$stsTest('negative')];
        self::sync()->saveModule('covid19', [$request], 'tx-2');

        self::assertSame([[$covidId, 'positive']], $this->testRows('covid19_tests', 'covid19_id', 'result', 'test_id'));
    }

    #[RunInSeparateProcess]
    public function testTheLabsOwnCustomTestsResultsSurviveARePull(): void
    {
        $db = $this->boot();
        $request = self::stsRow($db, 'form_generic', ['unique_id' => 'g-1', 'remote_sample_code' => 'R-g-1']);
        self::sync()->saveCustomTests([$request], 'tx-1');
        $genericId = (int) $this->committed('form_generic')['g-1']['sample_id'];
        $db->insert('generic_test_results', [
            'generic_id' => $genericId, 'test_name' => 'HBsAg', 'result' => 'Reactive',
        ]);

        $request['data_from_tests'] = [['test_id' => 9, 'test_name' => 'HBsAg', 'result' => 'From the STS']];
        $result = self::sync()->saveCustomTests([$request], 'tx-2');

        self::assertSame(['g-1'], $result['saved']);
        self::assertSame(
            [[$genericId, 'Reactive']],
            $this->testRows('generic_test_results', 'generic_id', 'result', 'test_id')
        );
    }

    #[RunInSeparateProcess]
    public function testCustomTestsResultsFromTheStsArriveWithANewRequest(): void
    {
        $db = $this->boot();
        $request = self::stsRow($db, 'form_generic', ['unique_id' => 'g-1', 'remote_sample_code' => 'R-g-1']);
        $request['data_from_tests'] = [['test_id' => 9, 'test_name' => 'HBsAg', 'result' => 'Reactive']];

        self::sync()->saveCustomTests([$request], 'tx-1');

        $genericId = (int) $this->committed('form_generic')['g-1']['sample_id'];
        self::assertSame(
            [[$genericId, 'Reactive']],
            $this->testRows('generic_test_results', 'generic_id', 'result', 'test_id')
        );
    }

    /**
     * A TB request already on this lab with $localStatus, then sent again by the STS
     * as referred to this lab by lab 3. Returns the lab's result_status after.
     */
    private function tbReferredHere(
        mixed $db,
        ?int $localStatus,
        array $local = [],
        array $referral = [],
        string $uniqueId = 't-1'
    ): ?int {
        $request = self::stsRow($db, 'form_tb', [
            'unique_id' => $uniqueId, 'remote_sample_code' => "R-$uniqueId", 'result_status' => 9,
        ]);
        self::sync()->saveModule('tb', [$request], 'tx-1');
        $db->whereEq('unique_id', $uniqueId);
        $db->update('form_tb', ['result_status' => $localStatus] + $local);

        $request = $referral + ['referred_to_lab_id' => self::LAB, 'referred_by_lab_id' => 3] + $request;
        $result = self::sync()->saveModule('tb', [$request], 'tx-2');
        self::assertSame([$uniqueId], $result['saved']);

        $status = $this->committed('form_tb')[$uniqueId]['result_status'];
        return $status === null ? null : (int) $status;
    }

    #[RunInSeparateProcess]
    public function testATbSampleReferredToThisLabIsMarkedReceived(): void
    {
        $db = $this->boot();
        self::assertSame(6, $this->tbReferredHere($db, 9));
    }

    #[RunInSeparateProcess]
    public function testATbSampleWithNoStatusYetReferredToThisLabIsMarkedReceived(): void
    {
        $db = $this->boot();
        self::assertSame(6, $this->tbReferredHere($db, null));
    }

    #[RunInSeparateProcess]
    public function testAReferralNeverUndoesWhatTheLabHasDecided(): void
    {
        // Accepted, awaiting approval, rejected, cancelled, on hold, failed, lost, expired.
        $db = $this->boot();
        foreach ([7, 8, 4, 12, 1, 5, 2, 10] as $status) {
            $db->rawQuery("INSERT IGNORE INTO r_sample_status (status_id, status_name) VALUES ($status, 'S$status')");
            self::assertSame($status, $this->tbReferredHere($db, $status, [], [], "t-$status"), "status $status");
        }
    }

    #[RunInSeparateProcess]
    public function testATbSampleThisLabReferredAwayIsReceivedWhenReferredBack(): void
    {
        $db = $this->boot();
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (13, 'Referred')");
        // This lab referred it to lab 3; lab 3 sends it back.
        $local = ['referred_by_lab_id' => self::LAB, 'referred_to_lab_id' => 3];
        self::assertSame(6, $this->tbReferredHere($db, 13, $local));
    }

    #[RunInSeparateProcess]
    public function testATbSampleThisLabReferredAwayStaysReferredOtherwise(): void
    {
        $db = $this->boot();
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (13, 'Referred')");
        // Referred away by another lab, not this one: not coming back here.
        self::assertSame(13, $this->tbReferredHere($db, 13, ['referred_by_lab_id' => 4, 'referred_to_lab_id' => 3]));
    }

    #[RunInSeparateProcess]
    public function testATbSampleALabReferredToItselfIsNotMarkedReceived(): void
    {
        $db = $this->boot();
        self::assertSame(9, $this->tbReferredHere($db, 9, [], ['referred_by_lab_id' => self::LAB]));
    }

    #[RunInSeparateProcess]
    public function testCustomTestsRequestsAreAddedAndOnesWithoutACollectionDateReportedFailed(): void
    {
        $db = $this->boot();
        $good = self::stsRow($db, 'form_generic', ['unique_id' => 'g-1', 'remote_sample_code' => 'R-g-1']);
        $undated = self::stsRow($db, 'form_generic', ['unique_id' => 'g-2', 'remote_sample_code' => 'R-g-2']);
        $undated['sample_collection_date'] = null;

        $result = self::sync()->saveCustomTests([$good, $undated], 'tx-1');

        self::assertSame(['g-1'], $result['saved']);
        self::assertSame(['g-2'], array_column($result['failed'], 'unique_id'));
        self::assertSame(['g-1'], array_keys($this->committed('form_generic')));
        self::assertFalse($db->isTransactionActive());
    }

    #[RunInSeparateProcess]
    public function testTheStsCannotOverwriteACustomTestsResultTheLabHasEntered(): void
    {
        $db = $this->boot();
        $other = self::stsRow($db, 'form_generic', ['unique_id' => 'g-0', 'remote_sample_code' => 'R-g-0']);
        self::sync()->saveCustomTests([$other], 'tx-0');
        $otherBefore = $this->committed('form_generic')['g-0'];
        $request = self::stsRow($db, 'form_generic', ['unique_id' => 'g-1', 'remote_sample_code' => 'R-g-1']);
        self::sync()->saveCustomTests([$request], 'tx-1');
        $db->rawQuery(
            "UPDATE form_generic SET result = 'Positive', result_status = 7, lab_assigned_code = 'LAC-2'
                WHERE unique_id = 'g-1'"
        );

        $db->rawQuery("UPDATE sts_form_generic SET patient_first_name = 'Adah' WHERE unique_id = 'g-1'");
        $result = self::sync()->saveCustomTests(
            [$db->rawQueryOne("SELECT * FROM sts_form_generic WHERE unique_id = 'g-1'")],
            'tx-2'
        );

        self::assertSame(['g-1'], $result['saved']);
        $row = $this->committed('form_generic')['g-1'];
        self::assertSame('Adah', $row['patient_first_name']);
        self::assertSame('Positive', $row['result']);
        self::assertSame('7', (string) $row['result_status']);
        self::assertSame('LAC-2', $row['lab_assigned_code']);
        self::assertSame($otherBefore, $this->committed('form_generic')['g-0'], 'another request is not changed');
    }

    private static function ownLab($db): void
    {
        $db->insert('system_config', [
            'display_name' => 'Testing Lab', 'name' => 'sc_testing_lab_id', 'value' => self::LAB,
        ]);
    }

    #[RunInSeparateProcess]
    public function testASampleTheStsMovedToThisLabIsTakenOverOnThePull(): void
    {
        $db = $this->boot();
        self::ownLab($db);
        // Pulled earlier through a clinic mapped to this lab, while it belonged
        // to another lab, and coded here when the manifest arrived.
        self::sync()->saveModule('vl', [self::vlRequest($db, 'u-1', ['lab_id' => self::OTHER_LAB])], 'tx-1');
        $db->rawQuery("UPDATE form_vl SET sample_code = 'LAB-1', result_status = 6 WHERE unique_id = 'u-1'");

        // Move Manifest on the STS hands the sample to this lab.
        $db->rawQuery('UPDATE sts_form_vl SET lab_id = ? WHERE unique_id = ?', [self::LAB, 'u-1']);
        $moved = $db->rawQueryOne("SELECT * FROM sts_form_vl WHERE unique_id = 'u-1'");
        $result = self::sync()->saveModule('vl', [$moved], 'tx-2');

        self::assertSame(['u-1'], $result['saved']);
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame((string) self::LAB, (string) $row['lab_id'], 'else it stays hidden from this lab');
        self::assertSame('LAB-1', $row['sample_code'], 'the code this lab gave it stays');
    }

    #[RunInSeparateProcess]
    public function testAMovedSampleWhoseCodeThisLabAlreadyUsesIsTakenOverWithoutIt(): void
    {
        $db = $this->boot();
        self::ownLab($db);
        // As on the labs: a code is unique within its lab.
        $db->rawQuery('ALTER TABLE form_vl ADD UNIQUE KEY sample_code_lab (sample_code, lab_id)');
        // A copy of another lab's sample, pulled with that lab's code, and a
        // sample of this lab's that its own series gave the same code.
        self::sync()->saveModule('vl', [
            self::vlRequest($db, 'moved', ['sample_code' => 'VL-1', 'lab_id' => self::OTHER_LAB]),
            self::vlRequest($db, 'mine'),
        ], 'tx-1');
        $db->rawQuery("UPDATE form_vl SET sample_code = 'VL-1' WHERE unique_id = 'mine'");

        // Move Manifest gives the sample to this lab and clears its code.
        $db->rawQuery(
            'UPDATE sts_form_vl SET lab_id = ?, sample_code = NULL WHERE unique_id = ?',
            [self::LAB, 'moved']
        );
        $moved = $db->rawQueryOne("SELECT * FROM sts_form_vl WHERE unique_id = 'moved'");
        $result = self::sync()->saveModule('vl', [$moved], 'tx-2');

        self::assertSame(['moved'], $result['saved'], 'else every pull fails on the same code');
        $rows = $this->committed('form_vl');
        self::assertSame((string) self::LAB, (string) $rows['moved']['lab_id']);
        self::assertNull($rows['moved']['sample_code'], 'activation gives it one of this lab\'s codes');
        self::assertSame('VL-1', $rows['mine']['sample_code']);
    }

    #[RunInSeparateProcess]
    public function testACopyCancelledWhenTheSampleWasMovedAwayComesBackLive(): void
    {
        $db = $this->boot();
        self::ownLab($db);
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (9, 'Clinic'), (12, 'Cancelled')");
        self::sync()->saveModule('vl', [self::vlRequest($db, 'u-1', ['result_status' => 9])], 'tx-1');
        // Moved to another lab: this lab cancelled its copy.
        ContainerRegistry::get(SampleWithdrawalService::class)->withdraw('vl', ['u-1'], self::OTHER_LAB);

        // Then moved back here on the STS.
        $request = $db->rawQueryOne("SELECT * FROM sts_form_vl WHERE unique_id = 'u-1'");
        $result = self::sync()->saveModule('vl', [$request], 'tx-2');

        self::assertSame(['u-1'], $result['saved']);
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame((string) self::LAB, (string) $row['lab_id']);
        self::assertSame('9', (string) $row['result_status'], 'live again');
        self::assertNull(
            json_decode((string) $row['form_attributes'], true)['movedToLabId'] ?? null,
            'else a later cancellation for another reason would never be reported'
        );
    }

    /** A copy this lab rejected before testing, and the STS row that sends it on to be tested. */
    private function rejectedCopySentOn($db, ?string $stamp): array
    {
        self::ownLab($db);
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name)
                VALUES (4, 'Rejected'), (9, 'Clinic'), (12, 'Cancelled')"
        );
        self::sync()->saveModule('vl', [self::vlRequest($db, 'u-1', ['result_status' => 9])], 'tx-1');
        $db->rawQuery(
            "UPDATE form_vl SET result_status = 4, is_sample_rejected = 'yes', reason_for_sample_rejection = '3',
                rejection_on = '2026-10-28', result_approved_datetime = '2026-10-28 15:00:00'
              WHERE unique_id = 'u-1'"
        );
        if ($stamp !== null) {
            $db->rawQuery(
                "UPDATE sts_form_vl SET form_attributes = JSON_OBJECT('sentToBeTestedOn', ?) WHERE unique_id = 'u-1'",
                [$stamp]
            );
        }
        return $db->rawQueryOne("SELECT * FROM sts_form_vl WHERE unique_id = 'u-1'");
    }

    #[RunInSeparateProcess]
    public function testARejectedCopyTheStsSentOnToBeTestedIsReopened(): void
    {
        $db = $this->boot();
        $request = $this->rejectedCopySentOn($db, '2026-11-10 15:00:00');

        $result = self::sync()->saveModule('vl', [$request], 'tx-2');

        self::assertSame(['u-1'], $result['saved']);
        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('9', (string) $row['result_status'], 'ready to test');
        self::assertSame('no', $row['is_sample_rejected'], 'else the result form hides the result');
        self::assertNull($row['reason_for_sample_rejection']);
        self::assertNull($row['rejection_on']);
        self::assertNull($row['result_approved_datetime']);
    }

    #[RunInSeparateProcess]
    public function testTheSameStampReopensACopyOnlyOnce(): void
    {
        $db = $this->boot();
        $request = $this->rejectedCopySentOn($db, '2026-11-10 15:00:00');
        self::sync()->saveModule('vl', [$request], 'tx-2');
        // The lab rejects it again, for a reason of its own.
        $db->rawQuery("UPDATE form_vl SET result_status = 4, is_sample_rejected = 'yes' WHERE unique_id = 'u-1'");

        self::sync()->saveModule('vl', [$request], 'tx-3');

        self::assertSame('4', (string) $this->committed('form_vl')['u-1']['result_status']);
    }

    #[RunInSeparateProcess]
    public function testWithoutAStampAPullLeavesARejectedCopyRejected(): void
    {
        $db = $this->boot();
        $request = $this->rejectedCopySentOn($db, null);

        self::sync()->saveModule('vl', [$request], 'tx-2');

        $row = $this->committed('form_vl')['u-1'];
        self::assertSame('4', (string) $row['result_status'], 'the lab decided about it');
        self::assertSame('yes', $row['is_sample_rejected']);
    }

    #[RunInSeparateProcess]
    public function testACustomTestsCopyTheStsSentOnToBeTestedIsReopened(): void
    {
        $db = $this->boot();
        self::ownLab($db);
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (9, 'Clinic'), (12, 'Cancelled')");
        $request = self::stsRow($db, 'form_generic', [
            'unique_id' => 'g-1', 'remote_sample_code' => 'R-g-1', 'result_status' => 9,
        ]);
        self::sync()->saveCustomTests([$request], 'tx-1');
        $db->rawQuery("UPDATE form_generic SET result_status = 12 WHERE unique_id = 'g-1'");
        $request['form_attributes'] = json_encode(['sentToBeTestedOn' => '2026-11-10 15:00:00']);

        self::sync()->saveCustomTests([$request], 'tx-2');

        self::assertSame('9', (string) $this->committed('form_generic')['g-1']['result_status']);
    }

    #[RunInSeparateProcess]
    public function testACustomTestsCopyCancelledWhenMovedAwayComesBackWithoutTheMarker(): void
    {
        $db = $this->boot();
        self::ownLab($db);
        $db->rawQuery("INSERT INTO r_sample_status (status_id, status_name) VALUES (9, 'Clinic'), (12, 'Cancelled')");
        $request = self::stsRow($db, 'form_generic', [
            'unique_id' => 'g-1', 'remote_sample_code' => 'R-g-1', 'result_status' => 9,
        ]);
        self::sync()->saveCustomTests([$request], 'tx-1');
        ContainerRegistry::get(SampleWithdrawalService::class)->withdraw('generic-tests', ['g-1'], self::OTHER_LAB);

        $result = self::sync()->saveCustomTests([$request], 'tx-2');

        self::assertSame(['g-1'], $result['saved']);
        $row = $this->committed('form_generic')['g-1'];
        self::assertSame('9', (string) $row['result_status']);
        self::assertArrayNotHasKey('movedToLabId', json_decode((string) $row['form_attributes'], true) ?? []);
    }

    #[RunInSeparateProcess]
    public function testAPullNeverTakesASampleAwayFromItsLab(): void
    {
        $db = $this->boot();
        self::ownLab($db);
        self::sync()->saveModule('vl', [
            self::vlRequest($db, 'mine'),
            self::vlRequest($db, 'theirs', ['lab_id' => self::OTHER_LAB]),
        ], 'tx-1');

        // The STS sends this lab's sample under another lab, and another lab's
        // sample under a third: the lab keeps what it holds.
        $db->rawQuery("UPDATE sts_form_vl SET lab_id = 9, patient_first_name = 'Adah'");
        $result = self::sync()->saveModule('vl', $db->rawQuery('SELECT * FROM sts_form_vl ORDER BY unique_id'), 'tx-2');

        self::assertSame(['mine', 'theirs'], $result['saved']);
        $rows = $this->committed('form_vl');
        self::assertSame('Adah', $rows['mine']['patient_first_name'], 'the pull was applied');
        self::assertSame((string) self::LAB, (string) $rows['mine']['lab_id']);
        self::assertSame((string) self::OTHER_LAB, (string) $rows['theirs']['lab_id']);
    }

    #[RunInSeparateProcess]
    public function testACustomTestsSampleTheStsMovedToThisLabIsTakenOverOnThePull(): void
    {
        $db = $this->boot();
        self::ownLab($db);
        $request = self::stsRow($db, 'form_generic', [
            'unique_id' => 'g-1', 'remote_sample_code' => 'R-g-1', 'lab_id' => self::OTHER_LAB,
        ]);
        self::sync()->saveCustomTests([$request], 'tx-1');

        $db->rawQuery('UPDATE sts_form_generic SET lab_id = ? WHERE unique_id = ?', [self::LAB, 'g-1']);
        $result = self::sync()->saveCustomTests(
            [$db->rawQueryOne("SELECT * FROM sts_form_generic WHERE unique_id = 'g-1'")],
            'tx-2'
        );

        self::assertSame(['g-1'], $result['saved']);
        self::assertSame((string) self::LAB, (string) $this->committed('form_generic')['g-1']['lab_id']);
    }
}
