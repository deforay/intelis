<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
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

    /** The statements as bin/migrate.php reads them: through the same SQL parser. */
    private function runMigration(string $version): void
    {
        $db = LegacyAppHarness::db();
        $sql = (string) file_get_contents(dirname(__DIR__, 2) . "/sys/migrations/$version.sql");
        $sql = (string) preg_replace('/^(\s*--)(?=\S)/m', '$1 ', $sql);

        foreach ((new Parser($sql))->statements as $statement) {
            $query = trim($statement->build() ?? '');
            if ($query === '' || !str_contains($query, 'test_result_attempts')) {
                continue;
            }
            $db->rawQuery($query);
            self::assertSame(0, $db->getLastErrno(), $db->getLastError() . "\n$query");
        }
    }
}
