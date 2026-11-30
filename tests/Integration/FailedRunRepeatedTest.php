<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\HttpHandlers\LegacyRequestHandler;
use App\Registries\ContainerRegistry;
use App\Services\CommonService;
use App\Utilities\DownloadTokenUtility;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use App\Services\InterfacingService;
use App\Services\LabPerformanceIndicatorsService;
use App\Services\TestAttemptService;
use PhpMyAdmin\SqlParser\Parser;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const COUNTRY\RWANDA;

/**
 * A failed run that the lab repeats counts as a re-test, however the repeat's result
 * arrives.
 *
 * Labs keep enough specimen to repeat an invalid run without pressing Retest: the
 * invalid result comes from the analyzer or a result file, and the repeat run's result
 * later lands on top of it. Only the Retest button used to file the failure as a
 * re-test, so these samples read as valid first time and their failures dropped out of
 * the failure rate, the re-test count and the Instrument Activity outcomes. A failed
 * run replaced by a run tested at another time is a re-test. The same run re-sent or
 * corrected is not.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class FailedRunRepeatedTest extends TestCase
{
    private const DATABASE = 'intelis_failed_run_repeated_test';

    private static function booted(): bool
    {
        return getenv('INTELIS_TEST_DB_HOST') !== false
            && getenv('INTELIS_TEST_DB_HOST') !== ''
            && getenv('INTELIS_TEST_DB_USER') !== false
            && getenv('INTELIS_TEST_DB_USER') !== '';
    }

    protected function setUp(): void
    {
        if (!self::booted()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }

        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'system_config', 'global_config', 'facility_details', 'form_vl', 'form_eid',
            'roles', 'user_details', 'instruments', 'instrument_machines', 'test_result_attempts',
            'batch_details', 'form_covid19', 'form_hepatitis', 'form_tb', 'form_cd4', 'form_generic',
            'privileges', 'roles_privileges_map', 's_app_menu',
        ]);
        LegacyAppHarness::addMigrationColumns('5.7.82', ['form_vl', 'form_eid']);
        LegacyAppHarness::addMigrationColumns('5.7.85', ['form_vl', 'form_eid']);
        LegacyAppHarness::addMigrationColumns('5.8.6', ['instruments']);

        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Lab Technician', 'active')");
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name)
             VALUES (5, 'Failed'), (6, 'Received at lab'), (7, 'Accepted'),
                    (8, 'Awaiting approval'), (12, 'Cancelled')"
        );
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type) VALUES (1, 'Lab One', 2)"
        );
        $_SESSION = [];
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    private function seedVl(string $sampleCode, array $columns = []): int
    {
        LegacyAppHarness::db()->insert('form_vl', $columns + [
            'vlsm_instance_id' => 'test',
            'sample_code' => $sampleCode,
            'facility_id' => 1,
            'lab_id' => 1,
            'result_status' => 6,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    private function interfacing(): InterfacingService
    {
        $service = ContainerRegistry::get(InterfacingService::class);
        $reflection = new ReflectionClass(InterfacingService::class);
        $reflection->getProperty('activeModules')
            ->setValue($service, ['vl_sample_id' => 'form_vl', 'eid_id' => 'form_eid']);
        $reflection->getProperty('formId')->setValue($service, RWANDA);
        $reflection->getProperty('autoApprove')->setValue($service, false);
        return $service;
    }

    /** One run as the analyzer reports it. */
    private function analyzerRun(string $sampleCode, string $result, string $testedAt): array
    {
        return [
            'id' => 1,
            'order_id' => $sampleCode,
            'test_id' => $sampleCode,
            'test_type' => 'Xpert HIV-1 Viral Load',
            'test_unit' => 'cp/mL',
            'results' => $result,
            'notes' => '',
            'tested_by' => 'Example Operator',
            'machine_used' => 'GeneXpert',
            'analysed_date_time' => $testedAt,
            'result_accepted_date_time' => $testedAt,
            'authorised_date_time' => null,
        ];
    }

    /** @return list<string> */
    private function labels(int $recordId): array
    {
        return array_column(LegacyAppHarness::db()->rawQuery(
            "SELECT superseded_by FROM test_result_attempts
              WHERE form_table = 'form_vl' AND record_id = ? ORDER BY attempt_number",
            [$recordId]
        ), 'superseded_by');
    }

    /** September's failure figures for VL, as Lab Performance Indicators reports them. */
    private function september(): array
    {
        $service = ContainerRegistry::get(LabPerformanceIndicatorsService::class);
        $filters = $service->resolveFilters(['testType' => 'vl', 'dateRange' => '01-Sep-2026 to 30-Sep-2026']);
        $rows = $service->getFailure($filters);
        self::assertCount(1, $rows);
        $instrument = $service->getByInstrument($filters);
        self::assertCount(1, $instrument);
        return $rows[0] + ['instrument' => $instrument[0]];
    }

    #[RunInSeparateProcess]
    public function testAnInvalidRunRepeatedOnTheAnalyzerIsAReTest(): void
    {
        $id = $this->seedVl('VL-1');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-1', 'Invalid', '2026-09-10 10:00:00'), 1);
        self::assertSame('5', (string) LegacyAppHarness::db()->rawQueryOne(
            'SELECT result_status FROM form_vl WHERE vl_sample_id = ?',
            [$id]
        )['result_status'], 'precondition: the invalid run fails the sample');

        $outcome = $service->importResult($this->analyzerRun('VL-1', '1250', '2026-09-11 09:30:00'), 1);

        self::assertSame('updated', $outcome['reason']);
        self::assertSame([TestAttemptService::BY_RETEST], $this->labels($id));
        $september = $this->september();
        self::assertSame(2, $september['tested'], 'the invalid run and the repeat');
        self::assertSame(1, $september['failed']);
        self::assertSame(1, $september['retested']);
        self::assertSame(0, $september['instrument']['validFirstTime']);
        self::assertSame(1, $september['instrument']['validAfterRetest']);
    }

    #[RunInSeparateProcess]
    public function testASecondInvalidRunIsAlsoARepeat(): void
    {
        $id = $this->seedVl('VL-2');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-2', 'Invalid', '2026-09-10 10:00:00'), 1);
        $service->importResult($this->analyzerRun('VL-2', 'Error', '2026-09-11 09:30:00'), 1);

        self::assertSame([TestAttemptService::BY_RETEST], $this->labels($id));
        $september = $this->september();
        self::assertSame(2, $september['failed'], 'both runs failed');
        self::assertSame(1, $september['instrument']['stillFailed']);
    }

    #[RunInSeparateProcess]
    public function testTheSameRunCorrectedIsNotAReTest(): void
    {
        $id = $this->seedVl('VL-3');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-3', 'Invalid', '2026-09-10 10:00:00'), 1);
        $service->importResult($this->analyzerRun('VL-3', '1250', '2026-09-10 10:00:00'), 1);

        self::assertSame([TestAttemptService::BY_INTERFACE], $this->labels($id));
        $september = $this->september();
        self::assertSame(1, $september['tested'], 'one run, corrected');
        self::assertSame(0, $september['retested']);
    }

    #[RunInSeparateProcess]
    public function testAValidResultReplacedIsNotAReTestOfAFailure(): void
    {
        $id = $this->seedVl('VL-4');
        $service = $this->interfacing();
        $service->importResult($this->analyzerRun('VL-4', '1250', '2026-09-10 10:00:00'), 1);
        $service->importResult($this->analyzerRun('VL-4', '900', '2026-09-11 09:30:00'), 1);

        self::assertSame([TestAttemptService::BY_INTERFACE], $this->labels($id));
    }

    #[RunInSeparateProcess]
    public function testAResultFileOrFormKnowsTheRepeatByItsTestedTime(): void
    {
        $failed = ['result' => 'Invalid', 'result_status' => 5, 'sample_tested_datetime' => '2026-09-10 10:00:37'];
        $attempts = ContainerRegistry::get(TestAttemptService::class);

        $repeated = $this->seedVl('VL-5', $failed);
        $attempts->archive('vl', $repeated, TestAttemptService::BY_IMPORT, incomingTestedAt: '2026-09-11 09:30:00');
        self::assertSame([TestAttemptService::BY_RETEST], $this->labels($repeated));

        // The result form has no seconds: the same minute is the same run.
        $sameMinute = $this->seedVl('VL-6', $failed);
        $attempts->archive('vl', $sameMinute, TestAttemptService::BY_RESULT_EDIT, null, '10-Sep-2026 10:00');
        self::assertSame([TestAttemptService::BY_RESULT_EDIT], $this->labels($sameMinute));

        $untimed = $this->seedVl('VL-7', $failed);
        $attempts->archive('vl', $untimed, TestAttemptService::BY_IMPORT);
        self::assertSame([TestAttemptService::BY_IMPORT], $this->labels($untimed), 'no time, no way to tell');
    }

    /** Kept runs from before 5.9.4, filed under the path that replaced them. */
    #[RunInSeparateProcess]
    public function testTheMigrationRelabelsRepeatsAlreadyKept(): void
    {
        $db = LegacyAppHarness::db();
        $attempt = static function (int $id, int $number, string $by, int $failed, ?string $testedAt) use ($db): void {
            $db->insert('test_result_attempts', [
                'test_type' => 'vl', 'form_table' => 'form_vl', 'record_id' => $id, 'attempt_number' => $number,
                'superseded_by' => $by, 'result' => $failed ? 'Invalid' : '1250', 'result_status' => $failed ? 5 : 7,
                'result_failed' => $failed, 'sample_tested_datetime' => $testedAt, 'lab_id' => 1,
                'attempt_data' => '{}',
            ]);
        };
        $valid = ['result' => '1250', 'result_status' => 7, 'sample_tested_datetime' => '2026-09-11 09:30:00'];

        $fromAnalyzer = $this->seedVl('M-1', $valid);
        $attempt($fromAnalyzer, 1, 'interface', 1, '2026-09-10 10:00:00');
        $corrected = $this->seedVl('M-2', $valid);
        $attempt($corrected, 1, 'import', 1, '2026-09-11 09:30:12');
        $wasValid = $this->seedVl('M-3', $valid);
        $attempt($wasValid, 1, 'interface', 0, '2026-09-10 10:00:00');
        $bulk = $this->seedVl('M-4', $valid);
        $attempt($bulk, 1, 'bulk-status', 1, '2026-09-10 10:00:00');
        // Two invalid runs, then a valid one: each is compared with the run after it.
        $twice = $this->seedVl('M-5', $valid);
        $attempt($twice, 1, 'import', 1, '2026-09-09 10:00:00');
        $attempt($twice, 2, 'result-edit', 1, '2026-09-09 10:00:00');
        $attempt($twice, 3, 'interface', 1, '2026-09-10 10:00:00');
        $undated = $this->seedVl('M-6', $valid);
        $attempt($undated, 1, 'api', 1, null);

        $this->runMigration('5.9.4');
        $this->runMigration('5.9.4');

        self::assertSame(['retest'], $this->labels($fromAnalyzer));
        self::assertSame(['import'], $this->labels($corrected), 'same minute: the same run');
        self::assertSame(['interface'], $this->labels($wasValid), 'not a failure');
        self::assertSame(['bulk-status'], $this->labels($bulk), 'a rejection, not a run');
        self::assertSame(['import', 'retest', 'retest'], $this->labels($twice));
        self::assertSame(['api'], $this->labels($undated));
    }

    #[RunInSeparateProcess]
    public function testTheRepeatedTestsListShowsEachRepeatedSampleAndWhereItEnded(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type) VALUES (2, 'Lab Two', 2)"
        );
        $service = $this->interfacing();

        // Invalid, then valid on the repeat run.
        $this->seedVl('R-VALID');
        $service->importResult($this->analyzerRun('R-VALID', 'Invalid', '2026-09-10 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-VALID', '1250', '2026-09-11 09:30:00'), 1);
        // Invalid twice.
        $this->seedVl('R-FAILED');
        $service->importResult($this->analyzerRun('R-FAILED', 'Invalid', '2026-09-12 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-FAILED', 'Error', '2026-09-13 10:00:00'), 1);
        // Sent back with Retest, no new result yet.
        $waiting = $this->seedVl('R-WAITING');
        $service->importResult($this->analyzerRun('R-WAITING', 'Invalid', '2026-09-14 10:00:00'), 1);
        ContainerRegistry::get(TestAttemptService::class)->resetForRetest('vl', [$waiting], 6);
        // Not listed: failed and never repeated, corrected on the same run, valid first time,
        // failed before the range, cancelled, and another lab's when a lab is chosen.
        $this->seedVl('N-ONCE');
        $service->importResult($this->analyzerRun('N-ONCE', 'Invalid', '2026-09-15 10:00:00'), 1);
        $this->seedVl('N-SAME');
        $service->importResult($this->analyzerRun('N-SAME', 'Invalid', '2026-09-15 11:00:00'), 1);
        $service->importResult($this->analyzerRun('N-SAME', '1250', '2026-09-15 11:00:00'), 1);
        $this->seedVl('N-FIRST');
        $service->importResult($this->analyzerRun('N-FIRST', '1250', '2026-09-15 12:00:00'), 1);
        $this->seedVl('N-AUGUST');
        $service->importResult($this->analyzerRun('N-AUGUST', 'Invalid', '2026-08-30 10:00:00'), 1);
        $service->importResult($this->analyzerRun('N-AUGUST', '1250', '2026-09-02 10:00:00'), 1);
        $cancelled = $this->seedVl('N-CANCELLED');
        $service->importResult($this->analyzerRun('N-CANCELLED', 'Invalid', '2026-09-16 10:00:00'), 1);
        $service->importResult($this->analyzerRun('N-CANCELLED', '1250', '2026-09-17 10:00:00'), 1);
        $db->rawQuery('UPDATE form_vl SET result_status = 12 WHERE vl_sample_id = ?', [$cancelled]);
        // Invalid, valid, invalid, valid: four runs, though only the failed ones are re-tests.
        $this->seedVl('R-FOUR');
        $service->importResult($this->analyzerRun('R-FOUR', 'Invalid', '2026-09-03 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-FOUR', '1250', '2026-09-04 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-FOUR', 'Error', '2026-09-05 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-FOUR', '1500', '2026-09-06 10:00:00'), 1);
        $otherLab = $this->seedVl('R-LAB-TWO');
        $service->importResult($this->analyzerRun('R-LAB-TWO', 'Invalid', '2026-09-18 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-LAB-TWO', '1250', '2026-09-19 10:00:00'), 1);
        $db->rawQuery('UPDATE form_vl SET lab_id = 2 WHERE vl_sample_id = ?', [$otherLab]);

        $indicators = ContainerRegistry::get(LabPerformanceIndicatorsService::class);
        $september = ['testType' => 'vl', 'dateRange' => '01-Sep-2026 to 30-Sep-2026'];
        $listed = $indicators->getRepeatedTests($indicators->resolveFilters($september));
        $rows = array_column($listed, null, 'sampleCode');

        self::assertSame(
            ['R-LAB-TWO', 'R-WAITING', 'R-FAILED', 'R-VALID', 'R-FOUR'],
            array_keys($rows),
            'newest failure first'
        );
        self::assertSame(4, $rows['R-FOUR']['runs']);
        self::assertSame('valid_after_retest', $rows['R-VALID']['outcome']);
        self::assertSame('2026-09-10 10:00:00', $rows['R-VALID']['firstFailedOn']);
        self::assertSame('Invalid', $rows['R-VALID']['firstFailedResult']);
        self::assertSame('1250 cp/mL', $rows['R-VALID']['latestResult'], 'as the analyzer sent it');
        self::assertSame(2, $rows['R-VALID']['runs']);
        self::assertSame('Lab One', $rows['R-VALID']['lab']);
        self::assertSame('still_failed', $rows['R-FAILED']['outcome']);
        self::assertSame(2, $rows['R-FAILED']['runs']);
        self::assertSame('awaiting_result', $rows['R-WAITING']['outcome']);
        self::assertSame(1, $rows['R-WAITING']['runs'], 'the repeat has not run yet');
        self::assertSame('Lab Two', $rows['R-LAB-TWO']['lab']);

        $labOne = $indicators->resolveFilters($september + ['labId' => 1]);
        self::assertSame(
            ['R-WAITING', 'R-FAILED', 'R-VALID', 'R-FOUR'],
            array_column($indicators->getRepeatedTests($labOne), 'sampleCode')
        );
        $august = $indicators->resolveFilters(['testType' => 'vl', 'dateRange' => '01-Aug-2026 to 31-Aug-2026']);
        self::assertSame(['N-AUGUST'], array_column($indicators->getRepeatedTests($august), 'sampleCode'));
    }

    /** A valid repeat and a still-failed repeat, the two outcomes the page tests below tell apart. */
    private function twoRepeatedSamples(): void
    {
        $service = $this->interfacing();
        $this->seedVl('R-VALID');
        $service->importResult($this->analyzerRun('R-VALID', 'Invalid', '2026-09-10 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-VALID', '1250', '2026-09-11 09:30:00'), 1);
        $this->seedVl('R-FAILED');
        $service->importResult($this->analyzerRun('R-FAILED', 'Invalid', '2026-09-12 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-FAILED', 'Error', '2026-09-13 10:00:00'), 1);
    }

    /** One request to a report endpoint. A process runs one: the handler loads each script once. */
    private function request(string $path, array $post, array $privileges, array $session = []): string
    {
        LegacyAppHarness::withSession($session + [
            'privileges' => $privileges, 'roleId' => 4, 'instance' => ['type' => 'vluser'],
        ]);
        $request = LegacyAppHarness::withPost($post + [
            'testType' => 'vl', 'dateRange' => '01-Sep-2026 to 30-Sep-2026',
        ], $path);
        $handler = new LegacyRequestHandler(LegacyAppHarness::db(), ContainerRegistry::get(CommonService::class));
        return (string) $handler->handle($request)->getBody();
    }

    private const CAN_OPEN_REPORT = ['/reports/repeated-tests.php' => true];

    #[RunInSeparateProcess]
    public function testTheReportPageGetsItsSamples(): void
    {
        $this->twoRepeatedSamples();

        $reply = json_decode($this->request('/reports/get-repeated-tests.php', [], self::CAN_OPEN_REPORT), true);

        $listed = array_column($reply['samples'] ?? [], 'sampleCode');
        self::assertSame(['R-FAILED', 'R-VALID'], $listed, json_encode($reply));
        self::assertFalse($reply['limited']);
        self::assertNotSame('', $reply['samples'][0]['firstFailedOnDisplay']);
    }

    #[RunInSeparateProcess]
    public function testTheReportIsOnlyForThoseWhoCanOpenIt(): void
    {
        $this->twoRepeatedSamples();

        $reply = json_decode($this->request(
            '/reports/get-repeated-tests.php',
            [],
            ['/reports/lab-performance-indicators.php' => true]
        ), true);

        self::assertArrayNotHasKey('samples', $reply);
        self::assertArrayHasKey('error', $reply);
    }

    #[RunInSeparateProcess]
    public function testTheExportHoldsTheRowsTheFiltersLeave(): void
    {
        $this->twoRepeatedSamples();

        $token = trim($this->request(
            '/reports/export-repeated-tests.php',
            ['columnFilters' => ['lab' => 'Lab One', 'outcome' => 'still_failed']],
            self::CAN_OPEN_REPORT
        ));
        $file = DownloadTokenUtility::resolve($token, $reason);
        self::assertNotNull($file, "the token resolves to the workbook: $reason");
        $reader = new XlsxReader();
        $reader->open($file);
        $rows = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $rows[] = $row->toArray();
            }
        }
        $reader->close();
        unlink($file);

        self::assertCount(2, $rows, 'the heading and the one still-failed sample');
        $sample = array_combine($rows[0], $rows[1]);
        self::assertSame('R-FAILED', $sample['Sample ID']);
        self::assertSame('Invalid', $sample['First Failed Result']);
        self::assertSame(2, (int) $sample['Runs']);
        self::assertSame('Still Failed', $sample['Outcome']);
    }

    /**
     * A testing-lab user on the STS works as a cloud LIS: whatever the filters ask for,
     * the list and its export hold only that user's lab.
     */
    private function cloudLisWithTwoLabs(): array
    {
        $db = LegacyAppHarness::db();
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type) VALUES (2, 'Lab Two', 2)"
        );
        $this->twoRepeatedSamples();
        $service = $this->interfacing();
        $otherLab = $this->seedVl('R-LAB-TWO');
        $service->importResult($this->analyzerRun('R-LAB-TWO', 'Invalid', '2026-09-18 10:00:00'), 1);
        $service->importResult($this->analyzerRun('R-LAB-TWO', '1250', '2026-09-19 10:00:00'), 1);
        $db->rawQuery('UPDATE form_vl SET lab_id = 2 WHERE vl_sample_id = ?', [$otherLab]);

        return ['accessType' => 'testing-lab', 'labId' => 1, 'facilityMap' => '1'];
    }

    #[RunInSeparateProcess]
    public function testALabUserSeesOnlyTheirLabsRepeatedSamples(): void
    {
        $labOneUser = $this->cloudLisWithTwoLabs();

        $reply = json_decode($this->request(
            '/reports/get-repeated-tests.php',
            ['labId' => '2'],
            self::CAN_OPEN_REPORT,
            $labOneUser
        ), true);

        self::assertSame([], $reply['samples'] ?? null, json_encode($reply));
    }

    #[RunInSeparateProcess]
    public function testALabUsersExportHoldsOnlyTheirLab(): void
    {
        $labOneUser = $this->cloudLisWithTwoLabs();

        $token = trim($this->request('/reports/export-repeated-tests.php', [], self::CAN_OPEN_REPORT, $labOneUser));
        $file = DownloadTokenUtility::resolve($token, $reason);
        self::assertNotNull($file, "the token resolves to the workbook: $reason");
        $reader = new XlsxReader();
        $reader->open($file);
        $codes = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $codes[] = $row->toArray()[0];
            }
        }
        $reader->close();
        unlink($file);

        self::assertSame(['Sample ID', 'R-FAILED', 'R-VALID'], $codes);
    }

    /** @return list<string> each run as "result, tested at" with its marks, oldest first */
    private function history(string $sampleCode): array
    {
        $sample = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM form_vl WHERE sample_code = ?', [$sampleCode]);
        return array_map(
            static fn(array $run): string => trim(($run['result'] !== '' ? $run['result'] : 'awaiting')
                . ' @ ' . ($run['testedAt'] ?? '-')
                . ($run['failed'] ? ' failed' : '') . ($run['current'] ? ' current' : '')),
            ContainerRegistry::get(TestAttemptService::class)->getRunHistory('vl', $sample)
        );
    }

    #[RunInSeparateProcess]
    public function testTheRunHistoryShowsEachRunOnce(): void
    {
        $service = $this->interfacing();
        $this->seedVl('H-FOUR');
        $service->importResult($this->analyzerRun('H-FOUR', 'Invalid', '2026-09-03 10:00:00'), 1);
        $service->importResult($this->analyzerRun('H-FOUR', '1250', '2026-09-04 10:00:00'), 1);
        $service->importResult($this->analyzerRun('H-FOUR', 'Error', '2026-09-05 10:00:00'), 1);
        $service->importResult($this->analyzerRun('H-FOUR', '1500', '2026-09-06 10:00:00'), 1);
        // A run corrected on the same time is one run.
        $this->seedVl('H-SAME');
        $service->importResult($this->analyzerRun('H-SAME', 'Invalid', '2026-09-03 10:00:00'), 1);
        $service->importResult($this->analyzerRun('H-SAME', '1250', '2026-09-03 10:00:00'), 1);
        // Sent back with Retest: the repeat has not run yet.
        $waiting = $this->seedVl('H-WAITING');
        $service->importResult($this->analyzerRun('H-WAITING', 'Invalid', '2026-09-03 10:00:00'), 1);
        ContainerRegistry::get(TestAttemptService::class)->resetForRetest('vl', [$waiting], 6);

        self::assertSame([
            'Invalid @ 2026-09-03 10:00 failed',
            '1250 cp/mL @ 2026-09-04 10:00',
            'Error @ 2026-09-05 10:00 failed',
            '1500 cp/mL @ 2026-09-06 10:00 current',
        ], $this->history('H-FOUR'));
        self::assertSame(['1250 cp/mL @ 2026-09-03 10:00 current'], $this->history('H-SAME'));
        self::assertSame(
            ['Invalid @ 2026-09-03 10:00 failed', 'awaiting @ - current'],
            $this->history('H-WAITING')
        );
    }

    #[RunInSeparateProcess]
    public function testTheRunHistoryBoxAppearsOnlyForASampleRunMoreThanOnce(): void
    {
        $service = $this->interfacing();
        $this->seedVl('H-TWICE');
        $service->importResult($this->analyzerRun('H-TWICE', 'Invalid', '2026-09-03 10:00:00'), 1);
        $service->importResult($this->analyzerRun('H-TWICE', '1250', '2026-09-04 10:00:00'), 1);
        $this->seedVl('H-ONCE');
        $service->importResult($this->analyzerRun('H-ONCE', '1250', '2026-09-04 10:00:00'), 1);
        $render = static function (string $sampleCode): string {
            $runHistoryTestType = 'vl';
            $runHistorySample = LegacyAppHarness::db()->rawQueryOne(
                'SELECT * FROM form_vl WHERE sample_code = ?',
                [$sampleCode]
            );
            ob_start();
            require APPLICATION_PATH . '/includes/_run-history.php';
            return (string) ob_get_clean();
        };

        $twice = $render('H-TWICE');
        $once = $render('H-ONCE');

        self::assertStringContainsString('Run history', $twice);
        self::assertSame(2, substr_count($twice, '<tr>') - 1, 'two runs under the heading row');
        self::assertStringContainsString('Invalid', $twice);
        self::assertSame('', trim($once));
    }

    #[RunInSeparateProcess]
    public function testASampleIdFindsThatSampleAtAnyDate(): void
    {
        $this->twoRepeatedSamples();
        $indicators = ContainerRegistry::get(LabPerformanceIndicatorsService::class);
        $august = $indicators->resolveFilters(['testType' => 'vl', 'dateRange' => '01-Aug-2026 to 31-Aug-2026']);

        self::assertSame([], $indicators->getRepeatedTests($august));
        self::assertSame(
            ['R-FAILED'],
            array_column($indicators->getRepeatedTests($august, ' R-FAILED '), 'sampleCode')
        );
        self::assertSame([], $indicators->getRepeatedTests($august, 'R-NONE'));
    }

    #[RunInSeparateProcess]
    public function testTheExportFollowsTheSampleId(): void
    {
        $this->twoRepeatedSamples();

        $token = trim($this->request(
            '/reports/export-repeated-tests.php',
            ['sampleCode' => 'R-VALID'],
            self::CAN_OPEN_REPORT
        ));
        $file = DownloadTokenUtility::resolve($token, $reason);
        self::assertNotNull($file, "the token resolves to the workbook: $reason");
        $reader = new XlsxReader();
        $reader->open($file);
        $codes = [];
        foreach ($reader->getSheetIterator() as $sheet) {
            foreach ($sheet->getRowIterator() as $row) {
                $codes[] = $row->toArray()[0];
            }
        }
        $reader->close();
        unlink($file);

        self::assertSame(['Sample ID', 'R-VALID'], $codes);
    }

    #[RunInSeparateProcess]
    public function testTheMigrationAddsTheReportForTheRolesThatSeeTheIndicators(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery(
            "INSERT INTO privileges (privilege_id, resource_id, privilege_name, display_name)
             VALUES (900, 'reports', '/reports/lab-performance-indicators.php', 'Lab Performance Indicators'),
                    (901, 'reports', '/reports/sample-ageing.php', 'Sample Ageing Report')"
        );
        $db->rawQuery("INSERT INTO roles (role_id, role_name, status) VALUES (2, 'Lab Manager', 'active')");
        $db->rawQuery('INSERT INTO roles_privileges_map (role_id, privilege_id) VALUES (2, 900), (4, 901)');
        $db->rawQuery(
            "INSERT INTO s_app_menu (module, is_header, display_text, link, show_mode, has_children,
                                     parent_id, display_order, status)
             VALUES ('reports', 'yes', 'REPORTS', '#reports', 'always', 'yes', 0, 2, 'active')"
        );
        $header = (int) $db->getInsertId();
        $db->rawQuery(
            "INSERT INTO s_app_menu (module, is_header, display_text, link, show_mode, has_children,
                                     parent_id, display_order, status)
             VALUES ('admin', 'no', 'Lab Performance Indicators', '/reports/lab-performance-indicators.php',
                     'always', 'no', ?, 2, 'active')",
            [$header]
        );

        $this->runMigration('5.9.4', 'repeated-tests');
        $this->runMigration('5.9.4', 'repeated-tests');

        $privilege = $db->rawQuery(
            "SELECT privilege_id FROM privileges WHERE privilege_name = '/reports/repeated-tests.php'"
        );
        self::assertCount(1, $privilege);
        self::assertSame(
            ['2'],
            array_map('strval', array_column($db->rawQuery(
                'SELECT role_id FROM roles_privileges_map WHERE privilege_id = ?',
                [$privilege[0]['privilege_id']]
            ), 'role_id'))
        );
        $menu = $db->rawQuery(
            "SELECT parent_id, display_order FROM s_app_menu WHERE link = '/reports/repeated-tests.php'"
        );
        self::assertCount(1, $menu);
        self::assertSame($header, (int) $menu[0]['parent_id']);
        self::assertSame(3, (int) $menu[0]['display_order'], 'after the reports already there');
    }

    /** The statements as bin/migrate.php reads them: through the same SQL parser. */
    private function runMigration(string $version, string $touching = 'test_result_attempts'): void
    {
        $db = LegacyAppHarness::db();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . "/sys/migrations/$version.sql");
        $sql = (string) preg_replace('/^(\s*--)(?=\S)/m', '$1 ', $sql);

        foreach ((new Parser($sql))->statements as $statement) {
            $query = trim($statement->build() ?? '');
            if ($query === '' || !str_contains($query, $touching)) {
                continue;
            }
            $db->rawQuery($query);
            self::assertSame(0, $db->getLastErrno(), $db->getLastError() . "\n$query");
        }
    }
}
