<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Services\ImportedSampleMatcher;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * A result file imported again does not undo what the lab did to the result.
 *
 * Importing a file a second time, or an older export by mistake, used to replace
 * the sample's result like any other import: a correction went back to the file's
 * reading, and the approval and print dates were reset. A run that is the same as
 * or older than the one on record now leaves a result a person has entered,
 * approved, printed or dispatched alone. The review screen says so. A newer run is
 * still imported, and so is a result still waiting for approval.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ResultImportReplayTest extends TestCase
{
    private const DATABASE = 'intelis_result_import_replay_test';

    private const RUN = '2026-10-01 10:00:00';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        if (!defined('UPLOAD_PATH')) {
            define('UPLOAD_PATH', sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'intelis-uploads-' . getmypid());
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'system_config', 'global_config', 'facility_details', 'roles', 'user_details',
            'form_vl', 'form_eid', 'test_result_attempts', 'temp_sample_import', 'log_result_updates',
            'result_import_stats', 'hold_sample_import', 'vl_imported_controls', 's_vlsm_instance',
            'instruments', 'instrument_controls', 'r_vl_sample_rejection_reasons', 'batch_details', 'r_sample_controls',
            'testing_labs', 'form_covid19', 'covid19_tests', 'form_hepatitis',
        ]);
        LegacyAppHarness::addMigrationColumns('5.7.82', ['form_vl', 'form_eid']);
        LegacyAppHarness::addMigrationColumns('5.7.85', ['form_vl', 'form_eid']);
        LegacyAppHarness::addMigrationColumns('5.7.86', ['temp_sample_import']);

        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name)
             VALUES (5, 'Failed'), (6, 'Received at lab'), (7, 'Accepted'), (8, 'Awaiting approval')"
        );
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type)
             VALUES (1, 'Lab One', 2), (10, 'Clinic', 1)"
        );
        $db->insert('global_config', ['display_name' => 'Form', 'name' => 'vl_form', 'value' => '1']);
        $db->rawQuery("INSERT INTO s_vlsm_instance (vlsm_instance_id) VALUES ('test')");
        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Lab Technician', 'active')");
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
            @rmdir(UPLOAD_PATH . DIRECTORY_SEPARATOR . 'imported-results');
            @rmdir(UPLOAD_PATH);
        }
    }

    /** A sample of lab 1 holding a result of the run tested at RUN. */
    private function sample(string $table, string $code, array $columns = []): int
    {
        LegacyAppHarness::db()->insert($table, $columns + [
            'vlsm_instance_id' => 'test',
            'unique_id' => uniqid('u', true),
            'sample_code' => $code,
            'facility_id' => 10,
            'lab_id' => 1,
            'sample_tested_datetime' => self::RUN,
            'result' => '40',
            'result_status' => 7,
            'result_approved_datetime' => '2026-10-02 09:00:00',
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** A row of an imported file, staged as the parsers stage it. */
    private function staged(string $code, ?string $testedAt = self::RUN, string $module = 'vl'): int
    {
        $data = ContainerRegistry::get(ImportedSampleMatcher::class)->stage($module, [
            'module' => $module,
            'lab_id' => 1,
            'sample_code' => $code,
            'sample_type' => 'S',
            'sample_tested_datetime' => $testedAt,
            'result' => '500',
            'result_value_absolute' => '500',
            'result_value_absolute_decimal' => '500',
            'result_status' => 7,
            'import_machine_file_name' => 'run.csv',
            'imported_by' => 'importer',
        ]);
        LegacyAppHarness::db()->insert('temp_sample_import', $data);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** @param array<string, mixed> $post */
    private function process(array $post = []): void
    {
        LegacyAppHarness::withSession([
            'userId' => 'importer', 'userName' => 'Importer', 'instance' => ['type' => 'vluser'],
        ]);
        $request = LegacyAppHarness::withPost($post + [
            'module' => 'vl', 'value' => '', 'status' => '', 'rejectReasonId' => '', 'comments' => '',
            'testBy' => 'tester', 'reviewedBy' => 'reviewer', 'appBy' => 'approver',
        ], '/import-result/process-imported-results.php');
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        self::assertSame('imported-statistics.php', trim((string) $handler->handle($request)->getBody()));
    }

    /** @param array<string, mixed> $post */
    private function post(string $path, array $post): string
    {
        LegacyAppHarness::withSession([
            'userId' => 'importer', 'userName' => 'Importer', 'instance' => ['type' => 'vluser'],
        ]);
        $request = LegacyAppHarness::withPost($post, $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return (string) $handler->handle($request)->getBody();
    }

    /** @return array<string, mixed> */
    private function vl(int $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM form_vl WHERE vl_sample_id = ?', [$id]);
    }

    private function details(int $tempId): string
    {
        return (string) LegacyAppHarness::db()->rawQueryOne(
            'SELECT sample_details FROM temp_sample_import WHERE temp_sample_id = ?',
            [$tempId]
        )['sample_details'];
    }

    #[RunInSeparateProcess]
    public function testTheSameFileImportedAgainLeavesACorrectedPrintedResult(): void
    {
        $id = $this->sample('form_vl', 'VL-FIXED', [
            'result' => '< 20',
            'manual_result_entry' => 'yes',
            'result_printed_datetime' => '2026-10-03 08:00:00',
        ]);
        $tempId = $this->staged('VL-FIXED');

        self::assertSame(ImportedSampleMatcher::DETAILS_KEPT, $this->details($tempId), 'the review screen says why');

        $this->process(['value' => (string) $tempId, 'status' => '7']);

        $row = $this->vl($id);
        self::assertSame('< 20', $row['result']);
        self::assertSame('2026-10-02 09:00:00', $row['result_approved_datetime']);
        self::assertSame('2026-10-03 08:00:00', $row['result_printed_datetime']);
        self::assertSame(
            0,
            (int) LegacyAppHarness::db()->rawQueryValue('SELECT COUNT(*) FROM test_result_attempts LIMIT 1'),
            'nothing was replaced, so nothing is archived'
        );
    }

    /** The accept step's second pass: accepted rows not ticked on the screen. */
    #[RunInSeparateProcess]
    public function testAnApprovedResultIsKeptWhenTheRowIsNotTicked(): void
    {
        $id = $this->sample('form_vl', 'VL-APPROVED');
        $this->staged('VL-APPROVED');

        $this->process();

        self::assertSame('40', $this->vl($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testAnOlderRunInTheFileNeverReplacesANewerOne(): void
    {
        $id = $this->sample('form_vl', 'VL-OLDER', ['result_status' => 8, 'result_approved_datetime' => null]);
        $tempId = $this->staged('VL-OLDER', '2026-09-20 10:00:00');

        $this->process(['value' => (string) $tempId, 'status' => '7']);

        self::assertSame('40', $this->vl($id)['result']);
    }

    /** Typed in on the result page, not approved yet. */
    #[RunInSeparateProcess]
    public function testTheSameRunLeavesAResultEnteredByHand(): void
    {
        $id = $this->sample('form_vl', 'VL-TYPED', [
            'result' => '< 20',
            'result_status' => 8,
            'result_approved_datetime' => null,
            'manual_result_entry' => 'yes',
        ]);
        $tempId = $this->staged('VL-TYPED');

        $this->process(['value' => (string) $tempId, 'status' => '7']);

        self::assertSame('< 20', $this->vl($id)['result']);
    }

    /** A file row without a test time cannot show it is a newer run. */
    #[RunInSeparateProcess]
    public function testARowWithNoTestTimeLeavesAPrintedResult(): void
    {
        $id = $this->sample('form_vl', 'VL-NO-TIME', [
            'result_status' => 8,
            'result_approved_datetime' => null,
            'result_printed_datetime' => '2026-10-03 08:00:00',
        ]);
        $tempId = $this->staged('VL-NO-TIME', null);

        $this->process(['value' => (string) $tempId, 'status' => '7']);

        self::assertSame('40', $this->vl($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testTheSameEidFileImportedAgainLeavesADispatchedResult(): void
    {
        $id = $this->sample('form_eid', 'EID-SENT', [
            'result' => 'negative',
            'result_status' => 8,
            'result_approved_datetime' => null,
            'result_dispatched_datetime' => '2026-10-03 08:00:00',
        ]);
        $tempId = $this->staged('EID-SENT', self::RUN, 'eid');

        $this->process(['module' => 'eid', 'value' => (string) $tempId, 'status' => '7']);

        self::assertSame('negative', LegacyAppHarness::db()->rawQueryOne(
            'SELECT result FROM form_eid WHERE eid_id = ?',
            [$id]
        )['result']);
    }

    #[RunInSeparateProcess]
    public function testTheSameCovid19FileImportedAgainLeavesAPrintedResult(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_covid19', [
            'vlsm_instance_id' => 'test', 'unique_id' => uniqid('u', true), 'sample_code' => 'C19-PRINTED',
            'facility_id' => 10, 'lab_id' => 1, 'result_status' => 8, 'result' => 'positive',
            'sample_tested_datetime' => self::RUN, 'result_printed_datetime' => '2026-10-03 08:00:00',
        ]);
        $covidId = (int) $db->getInsertId();
        $tempId = $this->staged('C19-PRINTED', self::RUN, 'covid19');

        $this->process(['module' => 'covid19', 'value' => (string) $tempId, 'status' => '7']);

        self::assertSame(
            'positive',
            $db->rawQueryOne('SELECT result FROM form_covid19 WHERE covid19_id = ?', [$covidId])['result']
        );
    }

    /**
     * The hepatitis import fills in "now" for a row with no test time. That stand-in
     * must not count as a newer run.
     */
    #[RunInSeparateProcess]
    public function testAHepatitisRowWithNoTestTimeLeavesAPrintedResult(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_hepatitis', [
            'vlsm_instance_id' => 'test', 'unique_id' => uniqid('u', true), 'sample_code' => 'HEP-PRINTED',
            'facility_id' => 10, 'lab_id' => 1, 'result_status' => 8, 'hepatitis_test_type' => 'HCV',
            'hcv_vl_count' => '1200', 'sample_tested_datetime' => self::RUN,
            'result_printed_datetime' => '2026-10-03 08:00:00',
        ]);
        $hepatitisId = (int) $db->getInsertId();
        $tempId = $this->staged('HEP-PRINTED', null, 'hepatitis');

        $this->process(['module' => 'hepatitis', 'value' => (string) $tempId, 'status' => '7']);

        $count = $db->rawQueryOne('SELECT hcv_vl_count FROM form_hepatitis WHERE hepatitis_id = ?', [$hepatitisId]);
        self::assertSame('1200', $count['hcv_vl_count']);
    }

    /** Control: a repeat run is new data, even over a printed result. */
    #[RunInSeparateProcess]
    public function testANewerRunReplacesAPrintedResult(): void
    {
        $id = $this->sample('form_vl', 'VL-REPEAT', ['result_printed_datetime' => '2026-10-03 08:00:00']);
        $tempId = $this->staged('VL-REPEAT', '2026-10-05 10:00:00');

        self::assertSame(ImportedSampleMatcher::DETAILS_HAS_RESULT, $this->details($tempId));
        $this->process(['value' => (string) $tempId, 'status' => '7']);

        $row = $this->vl($id);
        self::assertSame('500', $row['result']);
        self::assertNull($row['result_printed_datetime'], 'a new result to print');
    }

    /** Control: a result still waiting for approval has not been released. */
    #[RunInSeparateProcess]
    public function testTheSameRunReplacesAResultAwaitingApproval(): void
    {
        $id = $this->sample('form_vl', 'VL-WAITING', ['result_status' => 8]);
        $tempId = $this->staged('VL-WAITING');

        $this->process(['value' => (string) $tempId, 'status' => '7']);

        self::assertSame('500', $this->vl($id)['result']);
    }

    /** A code corrected on the review screen keeps the row's test time. */
    #[RunInSeparateProcess]
    public function testACodeCorrectedOnScreenToANewerRunIsReplaced(): void
    {
        $id = $this->sample('form_vl', 'VL-TYPED', ['result_printed_datetime' => '2026-10-03 08:00:00']);
        $tempId = $this->staged('VL-TYPO', '2026-10-05 10:00:00');

        $this->post('/import-result/update-imported-sample.php', [
            'tempsampleId' => (string) $tempId, 'sampleCode' => 'VL-TYPED',
        ]);

        self::assertSame(ImportedSampleMatcher::DETAILS_HAS_RESULT, $this->details($tempId), 'not shown as kept');
        $this->process(['value' => (string) $tempId, 'status' => '7']);
        self::assertSame('500', $this->vl($id)['result'], 'and processing agrees with the screen');
    }

    /** A test date changed on the review screen is matched again with the new date. */
    #[RunInSeparateProcess]
    public function testATestDateChangedOnScreenToTheRecordedRunIsKept(): void
    {
        $id = $this->sample('form_vl', 'VL-REDATED', ['result_printed_datetime' => '2026-10-03 08:00:00']);
        $tempId = $this->staged('VL-REDATED', '2026-10-05 10:00:00');
        self::assertSame(ImportedSampleMatcher::DETAILS_HAS_RESULT, $this->details($tempId));

        self::assertSame('1', trim($this->post('/import-result/update-imported-sample.php', [
            'tempsampleId' => (string) $tempId, 'sampleTestDate' => self::RUN,
        ])));

        self::assertSame(ImportedSampleMatcher::DETAILS_KEPT, $this->details($tempId));
        $this->process(['value' => (string) $tempId, 'status' => '7']);
        self::assertSame('40', $this->vl($id)['result']);
    }

    /** The same, for dates changed on several rows at once. */
    #[RunInSeparateProcess]
    public function testATestDateChangedOnSeveralRowsIsMatchedAgain(): void
    {
        $this->sample('form_vl', 'VL-BULK', ['result_printed_datetime' => '2026-10-03 08:00:00']);
        $tempId = $this->staged('VL-BULK', '2026-10-05 10:00:00');

        $this->post('/import-result/update-imported-sample.php', [
            'tempSampleIds' => (string) $tempId, 'bulkSampleTestDate' => self::RUN,
        ]);

        self::assertSame(ImportedSampleMatcher::DETAILS_KEPT, $this->details($tempId));
    }

    /** A code registered after the file was read is matched with the row's test time. */
    #[RunInSeparateProcess]
    public function testASampleRegisteredLaterIsMatchedWithTheRowsTestTime(): void
    {
        $tempId = $this->staged('VL-LATER', '2026-10-05 10:00:00');
        self::assertSame(ImportedSampleMatcher::DETAILS_NEW, $this->details($tempId));
        $this->sample('form_vl', 'VL-LATER', ['result_printed_datetime' => '2026-10-03 08:00:00']);

        $this->post('/import-result/get-imported-results.php', [
            'module' => 'vl', 'sEcho' => '1', 'iDisplayStart' => '0', 'iDisplayLength' => '-1', 'sSearch' => '',
        ]);

        self::assertSame(ImportedSampleMatcher::DETAILS_HAS_RESULT, $this->details($tempId));
    }

    // ---- Each write reaches only its own sample and staged row -------------

    /** @return array<string, array{string, string, string}> module, sample table, primary key */
    public static function modules(): array
    {
        return [
            'vl' => ['vl', 'form_vl', 'vl_sample_id'],
            'eid' => ['eid', 'form_eid', 'eid_id'],
            'covid19' => ['covid19', 'form_covid19', 'covid19_id'],
            'hepatitis' => ['hepatitis', 'form_hepatitis', 'hepatitis_id'],
        ];
    }

    /** A sample of lab 1 waiting for its result. */
    private function waiting(string $table, string $code): int
    {
        LegacyAppHarness::db()->insert($table, [
            'vlsm_instance_id' => 'test', 'unique_id' => uniqid('u', true), 'sample_code' => $code,
            'facility_id' => 10, 'lab_id' => 1, 'result_status' => 6,
        ] + ($table === 'form_hepatitis' ? ['hepatitis_test_type' => 'HCV'] : []));
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    private function statusOf(string $table, string $primaryKey, int $id): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT result_status FROM $table WHERE $primaryKey = ?",
            [$id]
        )['result_status'];
    }

    private function stagedStatus(int $tempId): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne(
            'SELECT temp_sample_status FROM temp_sample_import WHERE temp_sample_id = ?',
            [$tempId]
        )['temp_sample_status'];
    }

    /**
     * Sample T is staged by the importer. Sample B, sorted first, is staged by
     * another user, so an update that lost its id would reach B or B's row.
     *
     * @return array{int, int, int, int} T, B, T's staged row, the other user's staged row
     */
    private function twoSamples(string $module, string $table): array
    {
        $bystander = $this->waiting($table, 'BYSTANDER');
        $target = $this->waiting($table, 'TARGET');
        $theirs = $this->staged('BYSTANDER', self::RUN, $module);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE temp_sample_import SET imported_by = 'someone-else' WHERE temp_sample_id = ?",
            [$theirs]
        );
        $ours = $this->staged('TARGET', self::RUN, $module);

        return [$target, $bystander, $ours, $theirs];
    }

    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testATickedRowWritesOnlyItsOwnSampleAndStagedRow(string $module, string $table, string $key): void
    {
        [$target, $bystander, $ours, $theirs] = $this->twoSamples($module, $table);

        $this->process(['module' => $module, 'value' => (string) $ours, 'status' => '7']);

        self::assertSame(7, $this->statusOf($table, $key, $target), 'the ticked sample took the result');
        self::assertSame(6, $this->statusOf($table, $key, $bystander), 'another sample is not changed');
        self::assertSame(1, $this->stagedStatus($ours));
        self::assertSame(0, $this->stagedStatus($theirs), "another user's staged row is not processed");
    }

    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testAnAcceptedRowNotTickedWritesOnlyItsOwnSampleAndStagedRow(
        string $module,
        string $table,
        string $key
    ): void {
        [$target, $bystander, $ours, $theirs] = $this->twoSamples($module, $table);

        $this->process(['module' => $module]);

        self::assertSame(7, $this->statusOf($table, $key, $target), 'the accepted sample took the result');
        self::assertSame(6, $this->statusOf($table, $key, $bystander), 'another sample is not changed');
        self::assertSame(1, $this->stagedStatus($ours));
        self::assertSame(0, $this->stagedStatus($theirs), "another user's staged row is not processed");
    }

    #[DataProvider('modules')]
    #[RunInSeparateProcess]
    public function testAnotherUsersStagedRowCannotBeProcessed(string $module, string $table, string $key): void
    {
        [, $bystander, , $theirs] = $this->twoSamples($module, $table);
        LegacyAppHarness::db()->rawQuery('DELETE FROM temp_sample_import WHERE temp_sample_id <> ?', [$theirs]);

        $this->process(['module' => $module, 'value' => (string) $theirs, 'status' => '7']);

        self::assertSame(6, $this->statusOf($table, $key, $bystander));
        self::assertSame(0, $this->stagedStatus($theirs));
    }

    // ---- Edits on the review screen reach only the user's own row ----------

    /** @return array<string, mixed> */
    private function stagedRow(int $tempId): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT sample_code, sample_type, sample_tested_datetime FROM temp_sample_import WHERE temp_sample_id = ?',
            [$tempId]
        );
    }

    /** @return array<string, array{array<string, string>}> what the review screen posts, with {id} for the row */
    public static function screenEdits(): array
    {
        return [
            'test date' => [['tempsampleId' => '{id}', 'sampleTestDate' => '2026-11-11 11:11:11']],
            'test date on several rows' => [['tempSampleIds' => '{id}', 'bulkSampleTestDate' => '2026-11-11 11:11:11']],
            'test date cleared' => [['tempsampleId' => '{id}', 'clearSampleTestDate' => '1']],
            'sample type' => [['tempsampleId' => '{id}', 'sampleType' => 'C']],
        ];
    }

    /** @param array<string, string> $edit */
    #[DataProvider('screenEdits')]
    #[RunInSeparateProcess]
    public function testAnotherUsersStagedRowCannotBeEditedOnTheReviewScreen(array $edit): void
    {
        $theirs = $this->staged('THEIRS');
        LegacyAppHarness::db()->rawQuery(
            "UPDATE temp_sample_import SET imported_by = 'someone-else' WHERE temp_sample_id = ?",
            [$theirs]
        );
        $before = $this->stagedRow($theirs);

        $this->post('/import-result/update-imported-sample.php', str_replace('{id}', (string) $theirs, $edit));

        self::assertSame($before, $this->stagedRow($theirs));
    }

    /** @param array<string, string> $edit */
    #[DataProvider('screenEdits')]
    #[RunInSeparateProcess]
    public function testAnEditOnTheReviewScreenChangesOnlyThatRow(array $edit): void
    {
        $other = $this->staged('OTHER');
        $ours = $this->staged('OURS');
        $before = $this->stagedRow($ours);
        $otherBefore = $this->stagedRow($other);

        $this->post('/import-result/update-imported-sample.php', str_replace('{id}', (string) $ours, $edit));

        self::assertNotSame($before, $this->stagedRow($ours), 'the row was edited');
        self::assertSame($otherBefore, $this->stagedRow($other), 'another row is not changed');
    }

    #[RunInSeparateProcess]
    public function testACodeCorrectedOnScreenChangesOnlyThatRow(): void
    {
        $other = $this->staged('OTHER');
        $ours = $this->staged('TYPO');

        $this->post('/import-result/update-imported-sample.php', [
            'tempsampleId' => (string) $ours, 'sampleCode' => 'CORRECTED',
        ]);

        self::assertSame('CORRECTED', $this->stagedRow($ours)['sample_code']);
        self::assertSame('OTHER', $this->stagedRow($other)['sample_code']);
    }
}
