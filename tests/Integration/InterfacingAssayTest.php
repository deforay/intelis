<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\InterfacingService;
use App\Services\TestAttemptService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const COUNTRY\RWANDA;

/**
 * The assay an analyzer reports reaches assay_name (5.7.82) on VL and EID samples.
 *
 * A result the analyzer re-sends unchanged must stay a no-op: GeneXpert "Automatic
 * Result Upload" re-sends its whole history, and if the newly saved assay made each
 * old row look changed, every one would be archived as an attempt, rewritten and
 * queued for the STS again. Those rows only get the assay filled in.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class InterfacingAssayTest extends TestCase
{
    private const DATABASE = 'intelis_interfacing_assay_test';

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

        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'global_config', 'form_vl', 'form_eid', 'roles', 'user_details',
            'instruments', 'instrument_machines', 'test_result_attempts', 'system_config', 'facility_details',
        ]);

        LegacyAppHarness::addMigrationColumns('5.7.82', ['form_vl', 'form_eid']);
        LegacyAppHarness::addMigrationColumns('5.7.85', ['form_vl', 'form_eid']);

        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO roles (role_id, role_name, status) VALUES (4, 'Lab Technician', 'active')"
        );
        LegacyAppHarness::db()->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name)
             VALUES (5, 'Failed'), (6, 'Received at lab'), (7, 'Accepted'), (8, 'Awaiting approval')"
        );
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** @param array<string, mixed> $columns */
    private function seed(string $table, array $columns): void
    {
        LegacyAppHarness::db()->insert($table, $columns + [
            'vlsm_instance_id' => 'test',
            'facility_id' => 1,
            'lab_id' => 1,
            'result_status' => 6,
        ]);
    }

    /** @param array<string, string> $modules primary key => table, in the order they are searched */
    private function service(array $modules = ['vl_sample_id' => 'form_vl', 'eid_id' => 'form_eid']): InterfacingService
    {
        $service = ContainerRegistry::get(InterfacingService::class);
        $reflection = new ReflectionClass(InterfacingService::class);
        $reflection->getProperty('activeModules')->setValue($service, $modules);
        $reflection->getProperty('formId')->setValue($service, RWANDA);
        $reflection->getProperty('autoApprove')->setValue($service, false);

        return $service;
    }

    /** @return array<string, mixed> */
    private function analyzerRow(string $sampleCode, string $result, string $assay): array
    {
        return [
            'id' => 1,
            'order_id' => $sampleCode,
            'test_id' => $sampleCode,
            'test_type' => $assay,
            'test_unit' => 'cp/mL',
            'results' => $result,
            'notes' => '',
            'tested_by' => 'Example Operator',
            'machine_used' => 'GeneXpert',
            'analysed_date_time' => '2026-10-01 10:00:00',
            'result_accepted_date_time' => '2026-10-01 10:00:00',
            'authorised_date_time' => null,
        ];
    }

    /** @return array<string, mixed> */
    private function row(string $table, string $sampleCode): array
    {
        return LegacyAppHarness::db()->rawQueryOne("SELECT * FROM `$table` WHERE sample_code = ?", [$sampleCode]);
    }

    private function attempts(): int
    {
        return (int) LegacyAppHarness::db()->rawQueryOne('SELECT COUNT(*) AS n FROM test_result_attempts')['n'];
    }

    #[RunInSeparateProcess]
    public function testAViralLoadResultKeepsTheAssayTheAnalyzerReported(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-1']);

        $outcome = $this->service()->importResult($this->analyzerRow('VL-1', '1250', ' Xpert HIV-1 Viral Load '), 1);

        self::assertSame('updated', $outcome['reason']);
        self::assertSame('Xpert HIV-1 Viral Load', $this->row('form_vl', 'VL-1')['assay_name']);
    }

    #[RunInSeparateProcess]
    public function testAnEidResultKeepsTheAssayTheAnalyzerReported(): void
    {
        $this->seed('form_eid', ['sample_code' => 'EID-1']);

        $outcome = $this->service()->importResult($this->analyzerRow('EID-1', 'Negative', 'Xpert HIV-1 Qual'), 1);

        self::assertSame('updated', $outcome['reason']);
        self::assertSame('Xpert HIV-1 Qual', $this->row('form_eid', 'EID-1')['assay_name']);
    }

    /** The EID branch saved the name itself, so the report found no user to name. */
    #[RunInSeparateProcess]
    public function testAnEidResultNamesTheSameTesterAsAViralLoadResult(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-T']);
        $this->seed('form_eid', ['sample_code' => 'EID-T']);
        $tester = ['tested_by' => 'Example Operator^Bench 2'];

        $this->service()->importResult($tester + $this->analyzerRow('VL-T', '1250', 'VL'), 1);
        $this->service()->importResult($tester + $this->analyzerRow('EID-T', 'Negative', 'EID'), 1);

        $testedBy = $this->row('form_eid', 'EID-T')['tested_by'];
        self::assertSame($this->row('form_vl', 'VL-T')['tested_by'], $testedBy);
        self::assertSame(
            [['user_name' => 'Example Operator']],
            LegacyAppHarness::db()->rawQuery('SELECT user_name FROM user_details WHERE user_id = ?', [$testedBy])
        );
    }

    /** On an STS, a person who signs in there is not the lab's tester of the same name. */
    #[RunInSeparateProcess]
    public function testAnStsLoginIsNotTakenForAnEidTester(): void
    {
        $db = LegacyAppHarness::db();
        $db->insert('system_config', ['display_name' => 'Type', 'name' => 'sc_user_type', 'value' => 'remoteuser']);
        $db->insert('user_details', ['user_id' => 'sts', 'user_name' => 'Example Operator', 'login_id' => 'sts']);
        $this->seed('form_eid', ['sample_code' => 'EID-S']);

        $this->service()->importResult($this->analyzerRow('EID-S', 'Negative', 'EID'), 1);

        self::assertSame(
            [['user_name' => 'Example Operator', 'testing_lab_id' => 1, 'login_id' => null]],
            $db->rawQuery(
                'SELECT user_name, testing_lab_id, login_id FROM user_details WHERE user_id = ?',
                [$this->row('form_eid', 'EID-S')['tested_by']]
            )
        );
    }

    /** No tester reported adds no user. */
    #[RunInSeparateProcess]
    public function testAnEidResultWithNoTesterNamesNobody(): void
    {
        $this->seed('form_eid', ['sample_code' => 'EID-N']);

        $this->service()->importResult(['tested_by' => ''] + $this->analyzerRow('EID-N', 'Negative', 'EID'), 1);

        self::assertNull($this->row('form_eid', 'EID-N')['tested_by']);
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT user_id FROM user_details'));
    }

    #[RunInSeparateProcess]
    public function testNoAssayIsStoredAsNullRatherThanBlank(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-2']);

        $this->service()->importResult($this->analyzerRow('VL-2', '1250', '  '), 1);

        self::assertNull($this->row('form_vl', 'VL-2')['assay_name']);
    }

    #[RunInSeparateProcess]
    public function testAnUnchangedResentResultOnlyGetsItsAssayFilledIn(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-3']);
        $service = $this->service();
        $service->importResult($this->analyzerRow('VL-3', '1250', ''), 1);

        // The row as an install held it before 5.7.82: same result, no assay.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET assay_name = NULL, last_modified_datetime = '2026-10-01 11:00:00'
              WHERE sample_code = 'VL-3'"
        );
        $before = $this->row('form_vl', 'VL-3');
        $attemptsBefore = $this->attempts();

        $outcome = $service->importResult($this->analyzerRow('VL-3', '1250', 'Xpert HIV-1 Viral Load'), 1);

        $after = $this->row('form_vl', 'VL-3');
        self::assertSame('already_up_to_date', $outcome['reason'], 're-sending the same result is not an update');
        self::assertFalse($outcome['updated']);
        self::assertSame('Xpert HIV-1 Viral Load', $after['assay_name']);
        self::assertSame($before['last_modified_datetime'], $after['last_modified_datetime'], 'not re-sent to the STS');
        self::assertSame($before['data_sync'], $after['data_sync']);
        self::assertSame($attemptsBefore, $this->attempts(), 'nothing is archived as a superseded attempt');
    }

    #[RunInSeparateProcess]
    public function testAnUnchangedResentResultLeavesARecordedAssayAlone(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-4']);
        $service = $this->service();
        $service->importResult($this->analyzerRow('VL-4', '1250', 'HIV1.0mlDBS'), 1);

        $outcome = $service->importResult($this->analyzerRow('VL-4', '1250', 'Something Else'), 1);

        self::assertSame('already_up_to_date', $outcome['reason']);
        self::assertSame('HIV1.0mlDBS', $this->row('form_vl', 'VL-4')['assay_name']);
    }

    #[RunInSeparateProcess]
    public function testAResetForRetestClearsTheAssayAndKeepsItWithTheArchivedRun(): void
    {
        foreach (['form_vl' => 'VL-6', 'form_eid' => 'EID-6'] as $table => $code) {
            $this->seed($table, ['sample_code' => $code]);
            $this->service()->importResult($this->analyzerRow($code, 'Invalid', 'Xpert HIV-1'), 1);
            $id = (int) LegacyAppHarness::db()->rawQueryOne(
                "SELECT " . ($table === 'form_vl' ? 'vl_sample_id' : 'eid_id') . " AS id
                   FROM `$table` WHERE sample_code = ?",
                [$code]
            )['id'];

            ContainerRegistry::get(TestAttemptService::class)
                ->resetForRetest($table === 'form_vl' ? 'vl' : 'eid', [$id], 6);

            self::assertNull($this->row($table, $code)['assay_name'], "$table: a hand-entered re-test has no assay");
            $archived = LegacyAppHarness::db()->rawQueryOne(
                "SELECT JSON_UNQUOTE(JSON_EXTRACT(attempt_data, '$.row.assay_name')) AS assay
                   FROM test_result_attempts WHERE form_table = ? AND record_id = ?",
                [$table, $id]
            );
            self::assertSame('Xpert HIV-1', $archived['assay'], "$table: the failed run keeps its assay");
        }
    }

    #[RunInSeparateProcess]
    public function testANewResultReplacesTheAssayWithTheNewRunsOne(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-5']);
        $service = $this->service();
        $service->importResult($this->analyzerRow('VL-5', 'Invalid', 'HIV1.0mlDBS'), 1);

        $outcome = $service->importResult($this->analyzerRow('VL-5', '1250', 'HIV1.0mlPlasma'), 1);

        self::assertSame('updated', $outcome['reason']);
        self::assertSame('HIV1.0mlPlasma', $this->row('form_vl', 'VL-5')['assay_name']);
    }

    /** A GeneXpert message as the Interface Tool keeps it in raw_text. */
    private function genexpertMessage(string $sampleCode, string $result, bool $qualitative = false): string
    {
        [$code, $assay] = $qualitative
            ? ['HIV-1_QUAL 2 2', 'Xpert_HIV-1 Qual']
            : ['HIV-1_VL 2 2', 'Xpert_HIV-1 Viral Load'];
        return implode('<CR>', [
            'H|@^\\|GXM-00000000001||EXAMPLE HOSPITAL^GeneXpert^6.2|||||Example Hospital||P|1394-97|20261001100000',
            "O|1|$sampleCode||^^^$code|R|20261001093000|||||||||ORH||||||||||F",
            "R|1|^^^$code^$assay^2^^|^$result|copies/mL|40.00 to 10000000.00|A||F"
                . '||Example Operator|20261001093000|20261001100000'
                . '|Cepheid-1F21001^806911^630912^1113243530^72203^20260825|',
            'L|1|N',
        ]);
    }

    #[RunInSeparateProcess]
    public function testAResultSentOverTheApiGetsItsAssayAndLotFromTheMessage(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-7']);
        // The results API carries raw_text but no test_type.
        $row = ['raw_text' => $this->genexpertMessage('VL-7', '1250')] + $this->analyzerRow('VL-7', '1250', '');
        unset($row['test_type']);

        $outcome = $this->service()->importResult($row, 1);

        $stored = $this->row('form_vl', 'VL-7');
        self::assertSame('updated', $outcome['reason']);
        self::assertSame('Xpert_HIV-1 Viral Load', $stored['assay_name']);
        self::assertSame('72203', $stored['lot_number']);
        self::assertSame('2026-08-25', $stored['lot_expiration_date']);
        self::assertSame('GeneXpert', $stored['instrument_model']);
        self::assertSame('Cepheid-1F21001', $stored['instrument_serial']);
        self::assertSame('1113243530', $stored['analyzer_run_id'], 'the cartridge');
    }

    #[RunInSeparateProcess]
    public function testTheMessagesAssayIsPreferredToTheLabsOwnTestCode(): void
    {
        $this->seed('form_eid', ['sample_code' => 'EID-7']);
        // The lab set up its own test code; the message names the assay that ran.
        $row = ['raw_text' => $this->genexpertMessage('EID-7', 'NOT DETECTED', true)]
            + $this->analyzerRow('EID-7', 'Negative', 'HIV-1_VL 2 2');

        $this->service()->importResult($row, 1);

        self::assertSame('Xpert_HIV-1 Qual', $this->row('form_eid', 'EID-7')['assay_name']);
        self::assertSame('72203', $this->row('form_eid', 'EID-7')['lot_number']);
    }

    /**
     * A viral load is quantitative, and an EID needs a qualitative test. A VL run
     * whose code an EID sample carries is a mix-up of codes, not the EID's result.
     */
    #[RunInSeparateProcess]
    public function testAViralLoadRunNeverFillsAnEidSample(): void
    {
        $this->seed('form_eid', ['sample_code' => 'EID-8']);
        $fromMessage = ['raw_text' => $this->genexpertMessage('EID-8', '1250')]
            + $this->analyzerRow('EID-8', '1250', '');
        $fromTestCode = $this->analyzerRow('EID-8', '1250', 'Xpert HIV-1 Viral Load');
        $byShortCode = $this->analyzerRow('EID-8', '1250', 'HIV-1_VL 2 2');

        $otherAnalyzers = array_map(
            fn(string $assay): array => $this->analyzerRow('EID-8', '1250', $assay),
            ['HIV0.6ml', 'HIV1.0mlDBS', 'HI2CAP', 'CAP/CTM HIV-1', 'Aptima HIV-1 Quant Dx']
        );

        foreach ([$fromMessage, $fromTestCode, $byShortCode, ...$otherAnalyzers] as $row) {
            $outcome = $this->service()->importResult($row, 1);
            self::assertSame('no_matching_sample', $outcome['reason']);
        }

        $stored = $this->row('form_eid', 'EID-8');
        self::assertNull($stored['result']);
        self::assertNull($stored['assay_name']);
        self::assertSame(0, $this->attempts());
    }

    #[RunInSeparateProcess]
    public function testAViralLoadRunGoesToTheVlSampleThatSharesAnEidsCode(): void
    {
        $this->seed('form_eid', ['sample_code' => 'EID-9', 'lab_assigned_code' => 'LAB-9']);
        $this->seed('form_vl', ['sample_code' => 'VL-9', 'lab_assigned_code' => 'LAB-9']);
        $row = ['order_id' => '', 'test_id' => 'LAB-9'] + $this->analyzerRow('LAB-9', '1250', 'Xpert HIV-1 Viral Load');

        // EID searched first: without the rule, the EID sample would take it
        $outcome = $this->service(['eid_id' => 'form_eid', 'vl_sample_id' => 'form_vl'])->importResult($row, 1);

        self::assertSame('updated', $outcome['reason']);
        self::assertSame('form_vl', $outcome['table']);
        self::assertNull($this->row('form_eid', 'EID-9')['result']);
    }

    #[RunInSeparateProcess]
    public function testAQualitativeRunStillFillsAnEidSample(): void
    {
        $codes = ['Xpert HIV-1 Qual', 'Xpert HIV-1 Qual XC', 'HI2QLD', 'HIV-1 Qual DBS', 'HIV-1'];
        foreach ($codes as $i => $assay) {
            $this->seed('form_eid', ['sample_code' => "EID-Q$i"]);

            $outcome = $this->service()->importResult($this->analyzerRow("EID-Q$i", 'Negative', $assay), 1);

            self::assertSame('updated', $outcome['reason'], $assay);
        }
    }

    #[RunInSeparateProcess]
    public function testAViralLoadRunIsNotReportedAsALockedEidSample(): void
    {
        $this->seed('form_eid', ['sample_code' => 'EID-10', 'locked' => 'yes']);

        $outcome = $this->service()->importResult($this->analyzerRow('EID-10', '1250', 'Xpert HIV-1 Viral Load'), 1);

        self::assertSame('no_matching_sample', $outcome['reason']);
    }

    #[RunInSeparateProcess]
    public function testAnUnchangedResentResultGetsItsLotFilledInQuietly(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-8']);
        $service = $this->service();
        $row = ['raw_text' => $this->genexpertMessage('VL-8', '1250')] + $this->analyzerRow('VL-8', '1250', '');
        $service->importResult($row, 1);

        // The row as an install held it before the lot was read: same result, no lot.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET lot_number = NULL, lot_expiration_date = NULL,
                    last_modified_datetime = '2026-10-01 11:00:00' WHERE sample_code = 'VL-8'"
        );
        $before = $this->row('form_vl', 'VL-8');
        $attemptsBefore = $this->attempts();

        $outcome = $service->importResult($row, 1);

        $after = $this->row('form_vl', 'VL-8');
        self::assertSame('already_up_to_date', $outcome['reason']);
        self::assertSame('72203', $after['lot_number']);
        self::assertSame('2026-08-25', $after['lot_expiration_date']);
        self::assertSame($before['last_modified_datetime'], $after['last_modified_datetime'], 'not re-sent to the STS');
        self::assertSame($attemptsBefore, $this->attempts(), 'nothing is archived as a superseded attempt');
    }

    #[RunInSeparateProcess]
    public function testAnUnchangedResentResultNeverReplacesALotAUserTyped(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-9']);
        $service = $this->service();
        $row = ['raw_text' => $this->genexpertMessage('VL-9', '1250')] + $this->analyzerRow('VL-9', '1250', '');
        $service->importResult($row, 1);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET lot_number = 'TYPED-1', lot_expiration_date = NULL WHERE sample_code = 'VL-9'"
        );

        $outcome = $service->importResult($row, 1);

        $after = $this->row('form_vl', 'VL-9');
        self::assertSame('already_up_to_date', $outcome['reason']);
        self::assertSame('TYPED-1', $after['lot_number']);
        self::assertNull($after['lot_expiration_date'], 'no expiry of another lot next to the typed one');
    }

    #[RunInSeparateProcess]
    public function testAnUnchangedResentResultNeverPutsALotNextToAnExpiryAUserTyped(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-10']);
        $service = $this->service();
        $row = ['raw_text' => $this->genexpertMessage('VL-10', '1250')] + $this->analyzerRow('VL-10', '1250', '');
        $service->importResult($row, 1);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET lot_number = NULL, lot_expiration_date = '2025-12-01' WHERE sample_code = 'VL-10'"
        );

        $service->importResult($row, 1);

        $after = $this->row('form_vl', 'VL-10');
        self::assertNull($after['lot_number']);
        self::assertSame('2025-12-01', $after['lot_expiration_date']);
    }

    #[RunInSeparateProcess]
    public function testALotWrittenElsewhereAfterTheRowWasReadIsNotGivenAnotherLotsExpiry(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-11']);
        $service = $this->service();
        $row = ['raw_text' => $this->genexpertMessage('VL-11', '1250')] + $this->analyzerRow('VL-11', '1250', '');
        $service->importResult($row, 1);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET lot_number = NULL, lot_expiration_date = NULL WHERE sample_code = 'VL-11'"
        );
        $readEarlier = $this->row('form_vl', 'VL-11');
        // A result file import records its own lot, without an expiry, in between.
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET lot_number = 'FILE-1' WHERE sample_code = 'VL-11'");

        (new ReflectionClass(InterfacingService::class))->getMethod('backfillRunDetails')->invoke(
            $service,
            'form_vl',
            'vl_sample_id',
            $readEarlier,
            InterfacingService::runDetails($row)
        );

        $after = $this->row('form_vl', 'VL-11');
        self::assertSame('FILE-1', $after['lot_number']);
        self::assertNull($after['lot_expiration_date']);
    }

    /** An Interface Tool orders row as the run-once backfill reads it. */
    private function storedResult(
        string $sampleCode,
        string $testedAt = '2026-10-01 10:00:00',
        bool $qualitative = false
    ): array {
        return [
            'id' => 1,
            'order_id' => $sampleCode,
            'test_id' => $sampleCode,
            'test_type' => $qualitative ? 'HIV-1_QUAL 2 2' : 'HIV-1_VL 2 2',
            'result_accepted_date_time' => $testedAt,
            'raw_text' => $this->genexpertMessage($sampleCode, $qualitative ? 'NOT DETECTED' : '1250', $qualitative),
        ];
    }

    #[RunInSeparateProcess]
    public function testTheBackfillFillsTheCurrentRunAndQueuesItWithoutTouchingTheTimestamp(): void
    {
        $this->seed('form_vl', [
            'sample_code' => 'VL-20', 'result' => '1250', 'sample_tested_datetime' => '2026-10-01 10:00:00',
            'last_modified_datetime' => '2026-10-01 11:00:00', 'data_sync' => 1,
        ]);

        $outcome = $this->service()->backfillFromStoredResults([$this->storedResult('VL-20')], 1)[0];

        $row = $this->row('form_vl', 'VL-20');
        self::assertSame('filled', $outcome);
        self::assertSame('Xpert_HIV-1 Viral Load', $row['assay_name']);
        self::assertSame('72203', $row['lot_number']);
        self::assertSame('2026-08-25', $row['lot_expiration_date']);
        self::assertSame('Cepheid-1F21001', $row['instrument_serial']);
        self::assertSame('1113243530', $row['analyzer_run_id']);
        self::assertSame('2026-10-01 11:00:00', $row['last_modified_datetime']);
        self::assertSame('0', (string) $row['data_sync'], 'sent to the STS by the next results sync');
        self::assertSame(
            'already_recorded',
            $this->service()->backfillFromStoredResults([$this->storedResult('VL-20')], 1)[0]
        );
    }

    #[RunInSeparateProcess]
    public function testTheBackfillFillsAReTestedSamplesArchivedRunAndNotItsCurrentResult(): void
    {
        $this->seed('form_vl', [
            'sample_code' => 'VL-21', 'result' => '400', 'sample_tested_datetime' => '2026-10-05 09:00:00',
            'data_sync' => 1,
        ]);
        $id = (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT vl_sample_id FROM form_vl WHERE sample_code = 'VL-21'"
        )['vl_sample_id'];
        LegacyAppHarness::db()->insert('test_result_attempts', [
            'test_type' => 'vl', 'form_table' => 'form_vl', 'record_id' => $id, 'attempt_number' => 1,
            'superseded_by' => 'retest', 'sample_code' => 'VL-21', 'result' => 'Invalid', 'result_failed' => 1,
            'sample_tested_datetime' => '2026-10-01 10:00:00',
            'attempt_data' => json_encode(['row' => ['sample_code' => 'VL-21', 'assay_name' => null]]),
            'created_datetime' => '2026-10-02 08:00:00',
        ]);

        $outcome = $this->service()->backfillFromStoredResults([$this->storedResult('VL-21')], 1)[0];

        self::assertSame('filled_attempt', $outcome);
        self::assertNull($this->row('form_vl', 'VL-21')['assay_name'], 'the current result is another run');
        self::assertSame('1', (string) $this->row('form_vl', 'VL-21')['data_sync']);
        $attempt = LegacyAppHarness::db()->rawQueryOne(
            "SELECT lot_number, lot_expiration_date,
                    JSON_UNQUOTE(JSON_EXTRACT(attempt_data, '$.row.assay_name')) AS assay,
                    JSON_UNQUOTE(JSON_EXTRACT(attempt_data, '$.row.instrument_serial')) AS serial
               FROM test_result_attempts WHERE record_id = ?",
            [$id]
        );
        self::assertSame('Xpert_HIV-1 Viral Load', $attempt['assay']);
        self::assertSame('Cepheid-1F21001', $attempt['serial']);
        self::assertSame('72203', $attempt['lot_number']);
        self::assertSame('2026-08-25', $attempt['lot_expiration_date']);
        self::assertSame(
            'other_run',
            $this->service()->backfillFromStoredResults([$this->storedResult('VL-21', '2026-09-01 10:00:00')], 1)[0]
        );
    }

    #[RunInSeparateProcess]
    public function testTheBackfillLeavesWhatItCannotPlace(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-22', 'sample_tested_datetime' => '2026-10-01 10:00:00']);
        $service = $this->service();

        self::assertSame('no_sample', $service->backfillFromStoredResults([$this->storedResult('VL-404')], 1)[0]);
        $tb = ['test_type' => 'MTB-RIF_ULTRA 2'] + $this->storedResult('VL-22');
        self::assertSame(
            'no_sample',
            $service->backfillFromStoredResults([$tb], 1)[0],
            'a TB result never fills a VL sample'
        );
        $this->seed('form_eid', ['sample_code' => 'EID-22', 'sample_tested_datetime' => '2026-10-01 10:00:00']);
        self::assertSame(
            'no_sample',
            $service->backfillFromStoredResults([$this->storedResult('EID-22')], 1)[0],
            'a viral load never fills an EID sample'
        );
        self::assertNull($this->row('form_eid', 'EID-22')['assay_name']);
        $untimed = ['result_accepted_date_time' => null] + $this->storedResult('VL-22');
        self::assertSame('no_test_time', $service->backfillFromStoredResults([$untimed], 1)[0]);
        $empty = ['raw_text' => '', 'test_type' => ''] + $this->storedResult('VL-22');
        self::assertSame('nothing_to_read', $service->backfillFromStoredResults([$empty], 1)[0]);
        self::assertNull($this->row('form_vl', 'VL-22')['assay_name']);
    }

    #[RunInSeparateProcess]
    public function testABatchIsMatchedRowByRowAcrossVlAndEid(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-30', 'sample_tested_datetime' => '2026-10-01 10:00:00']);
        $this->seed('form_eid', ['sample_code' => 'EID-30', 'sample_tested_datetime' => '2026-10-01 10:00:00']);
        // Two VL samples sharing a lab code and the run's test time: no answer.
        $this->seed('form_vl', [
            'sample_code' => 'VL-31', 'lab_assigned_code' => 'LAB-1',
            'sample_tested_datetime' => '2026-10-01 10:00:00',
        ]);
        $this->seed('form_vl', [
            'sample_code' => 'VL-32', 'lab_assigned_code' => 'LAB-1',
            'sample_tested_datetime' => '2026-10-01 10:00:00',
        ]);
        $this->seed('form_eid', [
            'sample_code' => 'EID-31', 'lab_assigned_code' => 'LAB-1',
            'sample_tested_datetime' => '2026-10-01 10:00:00',
        ]);
        $shared = ['order_id' => '', 'test_id' => 'LAB-1'] + $this->storedResult('LAB-1');

        $outcomes = $this->service()->backfillFromStoredResults([
            $this->storedResult('VL-30'),
            $this->storedResult('VL-404'),
            $this->storedResult('EID-30', qualitative: true),
            $shared,
        ], 1);

        self::assertSame(['filled', 'no_sample', 'filled', 'ambiguous'], $outcomes);
        self::assertSame('72203', $this->row('form_vl', 'VL-30')['lot_number']);
        self::assertSame('72203', $this->row('form_eid', 'EID-30')['lot_number']);
        self::assertNull($this->row('form_vl', 'VL-31')['lot_number']);
        self::assertNull($this->row('form_eid', 'EID-31')['lot_number'], 'not taken for the only EID sample');
    }

    #[RunInSeparateProcess]
    public function testASampleResetForReTestAfterItWasReadGetsNothingFromTheOldRun(): void
    {
        $this->seed('form_vl', ['sample_code' => 'VL-40', 'sample_tested_datetime' => '2026-10-01 10:00:00']);
        $readEarlier = $this->row('form_vl', 'VL-40');
        $id = (int) $readEarlier['vl_sample_id'];
        // Reset for re-test in between: the run is archived and the row cleared.
        LegacyAppHarness::db()->insert('test_result_attempts', [
            'test_type' => 'vl', 'form_table' => 'form_vl', 'record_id' => $id, 'attempt_number' => 1,
            'superseded_by' => 'retest', 'sample_code' => 'VL-40', 'sample_tested_datetime' => '2026-10-01 10:00:00',
            'attempt_data' => json_encode(['row' => ['sample_code' => 'VL-40']]),
            'created_datetime' => '2026-10-02 08:00:00',
        ]);
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET sample_tested_datetime = NULL WHERE sample_code = 'VL-40'"
        );

        $outcome = (new ReflectionClass(InterfacingService::class))->getMethod('backfillRun')->invoke(
            $this->service(),
            [['table' => 'form_vl', 'primaryKey' => 'vl_sample_id', 'row' => $readEarlier]],
            '2026-10-01 10:00:00',
            array_filter(InterfacingService::runDetails($this->storedResult('VL-40')))
        );

        self::assertSame('filled_attempt', $outcome);
        $row = $this->row('form_vl', 'VL-40');
        self::assertNull($row['assay_name']);
        self::assertNull($row['lot_number']);
    }

    #[RunInSeparateProcess]
    public function testAnEidRunIsFoundWhenANewerVlSampleSharesItsCode(): void
    {
        $this->seed('form_vl', [
            'sample_code' => 'VL-50', 'lab_assigned_code' => 'LAB-50',
            'sample_tested_datetime' => '2026-10-07 09:00:00',
        ]);
        $this->seed('form_eid', [
            'sample_code' => 'EID-50', 'lab_assigned_code' => 'LAB-50',
            'sample_tested_datetime' => '2026-10-01 10:00:00',
        ]);
        $stored = ['order_id' => '', 'test_id' => 'LAB-50'] + $this->storedResult('LAB-50', qualitative: true);

        self::assertSame(['filled'], $this->service()->backfillFromStoredResults([$stored], 1));
        self::assertSame('72203', $this->row('form_eid', 'EID-50')['lot_number']);
        self::assertNull($this->row('form_vl', 'VL-50')['lot_number']);
    }

    #[RunInSeparateProcess]
    public function testARunTimeTwoSamplesShareFillsNeither(): void
    {
        $this->seed('form_vl', [
            'sample_code' => 'VL-60', 'lab_assigned_code' => 'LAB-60',
            'sample_tested_datetime' => '2026-10-01 10:00:00',
        ]);
        $this->seed('form_eid', [
            'sample_code' => 'EID-60', 'lab_assigned_code' => 'LAB-60',
            'sample_tested_datetime' => '2026-10-05 09:00:00',
        ]);
        $eidId = (int) LegacyAppHarness::db()->rawQueryOne(
            "SELECT eid_id FROM form_eid WHERE sample_code = 'EID-60'"
        )['eid_id'];
        LegacyAppHarness::db()->insert('test_result_attempts', [
            'test_type' => 'eid', 'form_table' => 'form_eid', 'record_id' => $eidId, 'attempt_number' => 1,
            'superseded_by' => 'retest', 'sample_code' => 'EID-60', 'sample_tested_datetime' => '2026-10-01 10:00:00',
            'attempt_data' => json_encode(['row' => ['sample_code' => 'EID-60']]),
            'created_datetime' => '2026-10-02 08:00:00',
        ]);
        // A qualitative run may be either sample's: VL samples are not passed over.
        $stored = ['order_id' => '', 'test_id' => 'LAB-60'] + $this->storedResult('LAB-60', qualitative: true);

        self::assertSame(['ambiguous'], $this->service()->backfillFromStoredResults([$stored], 1));
        self::assertNull($this->row('form_vl', 'VL-60')['lot_number']);
        self::assertNull(LegacyAppHarness::db()->rawQueryOne(
            'SELECT lot_number FROM test_result_attempts WHERE record_id = ?',
            [$eidId]
        )['lot_number']);
    }

    #[RunInSeparateProcess]
    public function testCodesMatchAsTheTablesCompareThem(): void
    {
        $this->seed('form_vl', [
            'sample_code' => 'VL-70', 'lab_assigned_code' => 'Lab-É70',
            'sample_tested_datetime' => '2026-10-01 10:00:00',
        ]);
        $stored = ['order_id' => '', 'test_id' => 'LAB-E70'] + $this->storedResult('LAB-E70');

        self::assertSame(['filled'], $this->service()->backfillFromStoredResults([$stored], 1));
    }

    #[RunInSeparateProcess]
    public function testAnotherLabsSampleWithTheSameCodeIsLeftAlone(): void
    {
        $this->seed('form_vl', [
            'sample_code' => 'VL-80', 'lab_id' => 2, 'sample_tested_datetime' => '2026-10-01 10:00:00',
        ]);

        self::assertSame(['no_sample'], $this->service()->backfillFromStoredResults([$this->storedResult('VL-80')], 1));
        self::assertNull($this->row('form_vl', 'VL-80')['assay_name']);
    }

    #[RunInSeparateProcess]
    public function testTheBackfillFillsOnlyTheRunColumnsStillEmpty(): void
    {
        $this->seed('form_vl', [
            'sample_code' => 'VL-90', 'sample_tested_datetime' => '2026-10-01 10:00:00',
            'assay_name' => 'Typed assay', 'instrument_serial' => 'TYPED-SERIAL', 'data_sync' => 1,
        ]);

        self::assertSame(['filled'], $this->service()->backfillFromStoredResults([$this->storedResult('VL-90')], 1));

        $row = $this->row('form_vl', 'VL-90');
        self::assertSame('Typed assay', $row['assay_name']);
        self::assertSame('TYPED-SERIAL', $row['instrument_serial']);
        self::assertSame('GeneXpert', $row['instrument_model'], 'the empty ones are filled');
        self::assertSame('1113243530', $row['analyzer_run_id']);
    }
}
