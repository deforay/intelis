<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\InterfacingService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const COUNTRY\CAMEROON;

/**
 * An analyzer run sent again does not undo what the lab did to the result.
 *
 * The Interface Tool can offer old runs a second time: a days-back run of
 * bin/interface.php, a reset sync marker, a rebuilt tool database. Each replayed run
 * used to be written as new. A lab replayed about ten weeks of runs this way: results
 * it had corrected went back to the analyzer's reading, and every approval and print
 * date was wiped, so reports already sent to facilities no longer matched the record.
 *
 * Once a person has entered, approved, printed or dispatched a result, the same run
 * cannot replace it, and an older run never replaces a newer one. A newer run is a
 * real repeat and still applies, and so does the analyzer correcting a run no one
 * has acted on yet.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfacingReplayTest extends TestCase
{
    private const DATABASE = 'intelis_interfacing_replay_test';

    private const RUN = '2026-11-13 16:14:33';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'system_config', 'global_config', 'facility_details', 'form_vl', 'form_eid',
            'roles', 'user_details', 'instruments', 'instrument_machines', 'test_result_attempts',
        ]);
        LegacyAppHarness::addMigrationColumns('5.7.82', ['form_vl', 'form_eid']);
        LegacyAppHarness::addMigrationColumns('5.7.85', ['form_vl', 'form_eid']);
        LegacyAppHarness::addMigrationColumns('5.8.6', ['instruments']);

        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Lab Technician', 'active')");
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name)
             VALUES (5, 'Failed'), (6, 'Received at lab'), (7, 'Accepted'), (8, 'Awaiting approval')"
        );
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type) VALUES (1, 'Lab One', 2)"
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function interfacing(): InterfacingService
    {
        $service = ContainerRegistry::get(InterfacingService::class);
        $reflection = new ReflectionClass(InterfacingService::class);
        $reflection->getProperty('activeModules')
            ->setValue($service, ['vl_sample_id' => 'form_vl', 'eid_id' => 'form_eid']);
        $reflection->getProperty('formId')->setValue($service, CAMEROON);
        $reflection->getProperty('autoApprove')->setValue($service, true);
        return $service;
    }

    private function seed(string $table, string $code): int
    {
        LegacyAppHarness::db()->insert($table, [
            'vlsm_instance_id' => 'test',
            'unique_id' => uniqid('r', true),
            'sample_code' => $code,
            'facility_id' => 1,
            'lab_id' => 1,
            'result_status' => 6,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** One run as the analyzer reports it, authorised at the moment it was tested. */
    private function analyzerRun(
        string $code,
        string $result,
        string $testedAt = self::RUN,
        string $assay = 'HIV-1 Viral Load'
    ): array {
        return [
            'id' => 1,
            'order_id' => $code,
            'test_id' => '',
            'test_type' => $assay,
            'test_unit' => 'cp/mL',
            'results' => $result,
            'tested_by' => 'Example Operator',
            'machine_used' => 'Abbott Alinity M',
            'analysed_date_time' => $testedAt,
            'result_accepted_date_time' => $testedAt,
            'authorised_date_time' => $testedAt,
        ];
    }

    /** What the lab does after the analyzer: change the result, approve it, print it. */
    private function labActs(string $table, string $key, int $id, array $columns): void
    {
        LegacyAppHarness::db()->whereEq($key, $id);
        LegacyAppHarness::db()->update($table, $columns);
    }

    /** @return array<string, mixed> */
    private function vl(int $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT result, result_value_log, result_approved_datetime, result_printed_datetime, manual_result_entry
               FROM form_vl WHERE vl_sample_id = ?',
            [$id]
        );
    }

    private function attempts(int $id): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            'SELECT COUNT(*) n FROM test_result_attempts WHERE record_id = ?',
            [$id]
        )['n'];
    }

    #[RunInSeparateProcess]
    public function testAReplayedRunDoesNotUndoAResultTheLabCorrectedAndPrinted(): void
    {
        $id = $this->seed('form_vl', 'VL-FIXED');
        $service = $this->interfacing();
        self::assertSame(
            'updated',
            $service->importResult($this->analyzerRun('VL-FIXED', 'Target Not Detected'), 1)['reason']
        );

        $this->labActs('form_vl', 'vl_sample_id', $id, [
            'result' => '< 20',
            'result_value_log' => 1.3,
            'manual_result_entry' => 'yes',
            'result_approved_datetime' => '2026-11-24 16:48:00',
            'result_printed_datetime' => '2026-11-25 10:03:00',
        ]);

        $outcome = $service->importResult($this->analyzerRun('VL-FIXED', 'Target Not Detected'), 1);

        self::assertTrue($outcome['synced'], 'dealt with, so the tool does not offer it again');
        self::assertFalse($outcome['updated']);
        self::assertSame('kept_lab_result', $outcome['reason']);
        $row = $this->vl($id);
        self::assertSame('< 20', $row['result']);
        self::assertSame('2026-11-24 16:48:00', $row['result_approved_datetime']);
        self::assertSame('2026-11-25 10:03:00', $row['result_printed_datetime']);
        self::assertSame(0, $this->attempts($id), 'nothing was replaced, so nothing is archived');
    }

    #[RunInSeparateProcess]
    public function testAReplayedRunDoesNotUndoAnApprovalAlone(): void
    {
        $id = $this->seed('form_vl', 'VL-APPROVED');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-APPROVED', '450'), 1);

        // Approved later from the status grid: result untouched, no manual entry.
        $this->labActs('form_vl', 'vl_sample_id', $id, ['result_approved_datetime' => '2026-11-20 09:00:00']);

        self::assertSame(
            'kept_lab_result',
            $service->importResult($this->analyzerRun('VL-APPROVED', '450'), 1)['reason']
        );
        self::assertSame('2026-11-20 09:00:00', $this->vl($id)['result_approved_datetime']);
    }

    /**
     * bin/interface.php always carries when the Interface Tool stored the row. That
     * time alone is enough to tell a later approval from the analyzer's own.
     */
    #[RunInSeparateProcess]
    public function testAReplayWithoutAnAuthorisedTimeStillKeepsALaterApproval(): void
    {
        $id = $this->seed('form_vl', 'VL-NO-AUTH');
        $service = $this->interfacing();
        $stored = ['authorised_date_time' => null, 'added_on' => '2026-11-13 16:20:00'];
        $service->importResult($stored + $this->analyzerRun('VL-NO-AUTH', '450'), 1);

        $this->labActs('form_vl', 'vl_sample_id', $id, ['result_approved_datetime' => '2026-11-20 09:00:00']);

        self::assertSame(
            'kept_lab_result',
            $service->importResult($stored + $this->analyzerRun('VL-NO-AUTH', '450'), 1)['reason']
        );
        self::assertSame('2026-11-20 09:00:00', $this->vl($id)['result_approved_datetime']);
    }

    /**
     * A rebuilt Interface Tool database stores an old run again, so the row reaches
     * the tool after the lab approved it. The analyzer's authorised time still shows
     * the approval was not its own.
     */
    #[RunInSeparateProcess]
    public function testARunStoredAgainByARebuiltToolKeepsALaterApproval(): void
    {
        $id = $this->seed('form_vl', 'VL-REBUILT');
        $service = $this->interfacing();
        $service->importResult(['added_on' => '2026-11-13 16:20:00'] + $this->analyzerRun('VL-REBUILT', '450'), 1);

        $this->labActs('form_vl', 'vl_sample_id', $id, ['result_approved_datetime' => '2026-11-20 09:00:00']);

        $storedAgain = ['added_on' => '2026-11-21 08:00:00'] + $this->analyzerRun('VL-REBUILT', '450');
        self::assertSame('kept_lab_result', $service->importResult($storedAgain, 1)['reason']);
        self::assertSame('2026-11-20 09:00:00', $this->vl($id)['result_approved_datetime']);
    }

    /**
     * The analyzer authorised the first reading itself, after the run. Its correction
     * of the same run comes without an authorised time, as the Interface API allows.
     * The earlier approval is the analyzer's, not a person's, so the correction applies.
     */
    #[RunInSeparateProcess]
    public function testAnApiCorrectionWithoutAnAuthorisedTimeIsNotMistakenForALabApproval(): void
    {
        $id = $this->seed('form_vl', 'VL-API-FIX');
        $service = $this->interfacing();
        $service->importResult(
            ['authorised_date_time' => '2026-11-13 16:20:00'] + $this->analyzerRun('VL-API-FIX', 'Invalid'),
            1
        );

        $correction = ['authorised_date_time' => null] + $this->analyzerRun('VL-API-FIX', '1250');

        self::assertSame('updated', $service->importResult($correction, 1)['reason']);
        self::assertSame('1250 cp/mL', $this->vl($id)['result']);
    }

    /** The same correction through bin/interface.php: it reached the tool after the first approval. */
    #[RunInSeparateProcess]
    public function testAToolCorrectionReceivedAfterTheAnalyzerApprovalApplies(): void
    {
        $id = $this->seed('form_vl', 'VL-TOOL-FIX');
        $service = $this->interfacing();
        $service->importResult(
            ['authorised_date_time' => '2026-11-13 16:20:00', 'added_on' => '2026-11-13 16:21:00']
                + $this->analyzerRun('VL-TOOL-FIX', 'Invalid'),
            1
        );

        $correction = ['authorised_date_time' => null, 'added_on' => '2026-11-13 16:40:00']
            + $this->analyzerRun('VL-TOOL-FIX', '1250');

        self::assertSame('updated', $service->importResult($correction, 1)['reason']);
        self::assertSame('1250 cp/mL', $this->vl($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testAReplayedRunDoesNotOverwriteAPrintedResult(): void
    {
        $id = $this->seed('form_vl', 'VL-PRINTED');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-PRINTED', '450'), 1);

        $this->labActs('form_vl', 'vl_sample_id', $id, ['result_printed_datetime' => '2026-11-14 08:00:00']);

        // The same run re-sent with another value, after the report went out.
        self::assertSame(
            'kept_lab_result',
            $service->importResult($this->analyzerRun('VL-PRINTED', '460'), 1)['reason']
        );
        $row = $this->vl($id);
        self::assertSame('450 cp/mL', $row['result']);
        self::assertSame('2026-11-14 08:00:00', $row['result_printed_datetime']);
    }

    #[RunInSeparateProcess]
    public function testAReplayedRunDoesNotUndoAResultEnteredByHandBeforeApproval(): void
    {
        $id = $this->seed('form_vl', 'VL-TYPED');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-TYPED', 'Target Not Detected'), 1);

        // Corrected on the result page, still waiting for approval.
        $this->labActs('form_vl', 'vl_sample_id', $id, ['result' => '< 20', 'manual_result_entry' => 'yes']);

        self::assertSame(
            'kept_lab_result',
            $service->importResult($this->analyzerRun('VL-TYPED', 'Target Not Detected'), 1)['reason']
        );
        self::assertSame('< 20', $this->vl($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testAReplayedRunDoesNotOverwriteADispatchedResult(): void
    {
        $id = $this->seed('form_vl', 'VL-SENT');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-SENT', '450'), 1);

        $this->labActs('form_vl', 'vl_sample_id', $id, ['result_dispatched_datetime' => '2026-11-14 08:00:00']);

        self::assertSame(
            'kept_lab_result',
            $service->importResult($this->analyzerRun('VL-SENT', '460'), 1)['reason']
        );
        self::assertSame('450 cp/mL', $this->vl($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testAnOlderRunNeverReplacesANewerOne(): void
    {
        $id = $this->seed('form_vl', 'VL-ORDER');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-ORDER', '900', '2026-11-20 10:00:00'), 1);

        $outcome = $service->importResult($this->analyzerRun('VL-ORDER', '1250', self::RUN), 1);

        self::assertSame('newer_result_on_record', $outcome['reason']);
        self::assertSame('900 cp/mL', $this->vl($id)['result']);
    }

    /** Control: a repeat on the analyzer is new data, even over a printed result. */
    #[RunInSeparateProcess]
    public function testANewerRunStillReplacesAnApprovedAndPrintedResult(): void
    {
        $id = $this->seed('form_vl', 'VL-REPEAT');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-REPEAT', '1250'), 1);
        $this->labActs('form_vl', 'vl_sample_id', $id, [
            'manual_result_entry' => 'yes',
            'result_approved_datetime' => '2026-11-14 09:00:00',
            'result_printed_datetime' => '2026-11-14 10:00:00',
        ]);

        $outcome = $service->importResult($this->analyzerRun('VL-REPEAT', '900', '2026-11-20 10:00:00'), 1);

        self::assertSame('updated', $outcome['reason']);
        self::assertSame('900 cp/mL', $this->vl($id)['result']);
        self::assertSame(1, $this->attempts($id), 'the replaced result is kept as an attempt');
    }

    /** Control: until someone acts on it, the analyzer may still correct its own run. */
    #[RunInSeparateProcess]
    public function testTheAnalyzerCanCorrectARunNoOneHasActedOn(): void
    {
        $id = $this->seed('form_vl', 'VL-CORRECTED');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-CORRECTED', 'Invalid'), 1);

        self::assertSame(
            'updated',
            $service->importResult($this->analyzerRun('VL-CORRECTED', '1250'), 1)['reason']
        );
        self::assertSame('1250 cp/mL', $this->vl($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testAReplayedEidRunDoesNotUndoAPrintedResult(): void
    {
        $id = $this->seed('form_eid', 'EID-PRINTED');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('EID-PRINTED', 'Not Detected', self::RUN, 'HIV-1 Qual'), 1);
        $this->labActs('form_eid', 'eid_id', $id, [
            'result' => 'positive',
            'manual_result_entry' => 'yes',
            'result_printed_datetime' => '2026-11-25 10:03:00',
        ]);

        $eidRun = $this->analyzerRun('EID-PRINTED', 'Not Detected', self::RUN, 'HIV-1 Qual');
        $outcome = $service->importResult($eidRun, 1);

        self::assertSame('kept_lab_result', $outcome['reason']);
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT result, result_printed_datetime FROM form_eid WHERE eid_id = ?',
            [$id]
        );
        self::assertSame('positive', $row['result']);
        self::assertSame('2026-11-25 10:03:00', $row['result_printed_datetime']);
    }
}
