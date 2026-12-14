<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\AnalyzerReplayRepairService;
use App\Services\TestAttemptService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * Putting back results an analyzer replay overwrote.
 *
 * Each case builds the damage the way the import did before the replay guard: it
 * saved the sample's row as an 'interface' attempt, then wrote the analyzer's
 * reading over it, with approval at the analyzer's time and no print date.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class AnalyzerReplayRepairTest extends TestCase
{
    private const DATABASE = 'intelis_analyzer_replay_repair_test';

    private const RUN = '2026-11-13 16:14:33';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            'r_sample_status', 'global_config', 'system_config', 'form_vl', 'form_eid', 'form_hepatitis',
            'test_result_attempts', 'facility_details',
        ]);
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name) VALUES (6, 'Received at lab'), (7, 'Accepted')"
        );
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /** A sample as the lab left it: corrected, approved by a person, printed. */
    private function labResult(string $code, array $columns = []): int
    {
        LegacyAppHarness::db()->insert('form_vl', $columns + [
            'vlsm_instance_id' => 'test',
            'unique_id' => uniqid('r', true),
            'sample_code' => $code,
            'facility_id' => 1,
            'lab_id' => 1,
            'sample_tested_datetime' => self::RUN,
            'result' => '< 20',
            'result_value_log' => 1.3,
            'result_status' => 7,
            'manual_result_entry' => 'yes',
            'import_machine_file_name' => 'interface',
            'result_approved_datetime' => '2026-11-24 16:48:00',
            'result_printed_datetime' => '2026-11-25 10:03:00',
            'last_modified_datetime' => '2026-11-25 10:03:00',
            'data_sync' => 1,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** The old import: keep the row as an attempt, then write the analyzer's reading over it. */
    private function oldImportWrites(int $id, string $result, string $testedAt = self::RUN): void
    {
        ContainerRegistry::get(TestAttemptService::class)
            ->archive('vl', $id, TestAttemptService::BY_INTERFACE, incomingTestedAt: $testedAt);
        LegacyAppHarness::db()->whereEq('vl_sample_id', $id);
        LegacyAppHarness::db()->update('form_vl', [
            'result' => $result,
            'result_value_log' => null,
            'manual_result_entry' => 'no',
            'sample_tested_datetime' => $testedAt,
            'result_approved_datetime' => $testedAt,
            'result_printed_datetime' => null,
            'result_dispatched_datetime' => null,
            'last_modified_datetime' => date('Y-m-d H:i:s'),
            'data_sync' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private function sample(int $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT result, result_value_log, manual_result_entry, result_approved_datetime,
                    result_printed_datetime, data_sync, patient_first_name
               FROM form_vl WHERE vl_sample_id = ?',
            [$id]
        );
    }

    /** @return array{restored: array<string, int>, review: list<array<string, string>>} */
    private function repair(bool $apply = true): array
    {
        return ContainerRegistry::get(AnalyzerReplayRepairService::class)->repair($apply);
    }

    #[RunInSeparateProcess]
    public function testAReplayOverACorrectedPrintedResultIsPutBack(): void
    {
        $id = $this->labResult('VL-1');
        $this->oldImportWrites($id, 'Target Not Detected');

        $report = $this->repair();

        self::assertSame(1, $report['restored']['vl']);
        $row = $this->sample($id);
        self::assertSame('< 20', $row['result']);
        self::assertEquals(1.3, (float) $row['result_value_log']);
        self::assertSame('yes', $row['manual_result_entry']);
        self::assertSame('2026-11-24 16:48:00', $row['result_approved_datetime']);
        self::assertSame('2026-11-25 10:03:00', $row['result_printed_datetime']);
        self::assertSame(0, (int) $row['data_sync'], 'queued so the STS gets the result back');
    }

    #[RunInSeparateProcess]
    public function testColumnsTheAnalyzerDoesNotWriteAreLeftAsTheyAre(): void
    {
        $id = $this->labResult('VL-NAME', ['patient_first_name' => 'Before']);
        $this->oldImportWrites($id, 'Target Not Detected');
        // A request detail the STS sent after the overwrite, without moving last_modified.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET patient_first_name = 'After' WHERE vl_sample_id = ?",
            [$id]
        );

        $this->repair();

        $row = $this->sample($id);
        self::assertSame('< 20', $row['result']);
        self::assertSame('After', $row['patient_first_name']);
    }

    #[RunInSeparateProcess]
    public function testASamplePrintedAfterTheOverwriteIsListedNotChanged(): void
    {
        $id = $this->labResult('VL-REPRINTED');
        $this->oldImportWrites($id, 'Target Not Detected');
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET result_printed_datetime = '2026-12-06 09:00:00' WHERE vl_sample_id = ?",
            [$id]
        );

        $report = $this->repair();

        self::assertSame(0, $report['restored']['vl']);
        self::assertSame('Target Not Detected', $this->sample($id)['result']);
        self::assertCount(1, $report['review']);
        self::assertSame('VL-REPRINTED', $report['review'][0]['sampleCode']);
        self::assertSame('printed after the overwrite', $report['review'][0]['why']);
        self::assertSame('< 20', $report['review'][0]['before']);
        self::assertSame('Target Not Detected', $report['review'][0]['now']);
    }

    #[RunInSeparateProcess]
    public function testASampleChangedAfterTheOverwriteIsListedNotChanged(): void
    {
        $id = $this->labResult('VL-EDITED');
        $this->oldImportWrites($id, 'Target Not Detected');
        LegacyAppHarness::db()->rawQuery(
            'UPDATE form_vl SET last_modified_datetime = DATE_ADD(NOW(), INTERVAL 1 DAY) WHERE vl_sample_id = ?',
            [$id]
        );

        $report = $this->repair();

        self::assertSame(0, $report['restored']['vl']);
        self::assertSame('changed after the overwrite', $report['review'][0]['why'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testASampleEnteredByHandAfterTheOverwriteIsListedNotChanged(): void
    {
        $id = $this->labResult('VL-RETYPED');
        $this->oldImportWrites($id, 'Target Not Detected');
        // Saved again on the result page, without moving last_modified.
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET manual_result_entry = 'yes', result = '40' WHERE vl_sample_id = ?",
            [$id]
        );

        $report = $this->repair();

        self::assertSame(0, $report['restored']['vl']);
        self::assertSame('40', $this->sample($id)['result']);
        self::assertSame('result entered by hand after the overwrite', $report['review'][0]['why'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testASampleDispatchedAfterTheOverwriteIsListedNotChanged(): void
    {
        $id = $this->labResult('VL-SENT');
        $this->oldImportWrites($id, 'Target Not Detected');
        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET result_dispatched_datetime = '2026-12-06 09:00:00' WHERE vl_sample_id = ?",
            [$id]
        );

        $report = $this->repair();

        self::assertSame(0, $report['restored']['vl']);
        self::assertSame('Target Not Detected', $this->sample($id)['result']);
        self::assertSame('dispatched after the overwrite', $report['review'][0]['why'] ?? null);
    }

    #[RunInSeparateProcess]
    public function testAnStsIsNeverRepaired(): void
    {
        $id = $this->labResult('VL-ON-STS');
        $this->oldImportWrites($id, 'Target Not Detected');
        $_SESSION['instance']['type'] = 'remoteuser';

        $report = $this->repair();

        self::assertSame([], $report['restored']);
        self::assertSame([], $report['review']);
        self::assertSame('Target Not Detected', $this->sample($id)['result']);
    }

    /** A status change from the grid moves last_modified, however soon after the overwrite. */
    #[RunInSeparateProcess]
    public function testAStatusChangeAMinuteAfterTheOverwriteIsKept(): void
    {
        $id = $this->labResult('VL-CANCELLED');
        $this->oldImportWrites($id, 'Target Not Detected');
        LegacyAppHarness::db()->rawQuery(
            'UPDATE form_vl SET result_status = 6, last_modified_datetime = DATE_ADD(NOW(), INTERVAL 60 SECOND)
              WHERE vl_sample_id = ?',
            [$id]
        );

        $report = $this->repair();

        self::assertSame(0, $report['restored']['vl']);
        self::assertSame('changed after the overwrite', $report['review'][0]['why'] ?? null);
        self::assertSame(
            6,
            (int) LegacyAppHarness::db()->rawQueryOne(
                'SELECT result_status FROM form_vl WHERE vl_sample_id = ?',
                [$id]
            )['result_status']
        );
    }

    /** Someone saves the sample after the repair read it and before it writes. */
    #[RunInSeparateProcess]
    public function testASaveBetweenTheReadAndTheWriteIsNotOverwritten(): void
    {
        $id = $this->labResult('VL-RACE');
        $this->oldImportWrites($id, 'Target Not Detected');
        $read = LegacyAppHarness::db()->rawQueryOne('SELECT * FROM form_vl WHERE vl_sample_id = ?', [$id]);

        LegacyAppHarness::db()->rawQuery(
            "UPDATE form_vl SET result = '60', last_modified_datetime = DATE_ADD(NOW(), INTERVAL 5 SECOND)
              WHERE vl_sample_id = ?",
            [$id]
        );

        $restored = new \ReflectionMethod(AnalyzerReplayRepairService::class, 'restoreIfUnchanged')
            ->invoke(
                ContainerRegistry::get(AnalyzerReplayRepairService::class),
                'form_vl',
                'vl_sample_id',
                $read,
                ['result' => '< 20']
            );

        self::assertFalse($restored);
        self::assertSame('60', $this->sample($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testAnAnalyzerCorrectingAnUntouchedRunIsNotUndone(): void
    {
        $id = $this->labResult('VL-INVALID', [
            'result' => 'Invalid',
            'result_value_log' => null,
            'manual_result_entry' => 'no',
            'result_approved_datetime' => self::RUN,
            'result_printed_datetime' => null,
        ]);
        $this->oldImportWrites($id, '1250');

        $report = $this->repair();

        self::assertSame(0, $report['restored']['vl']);
        self::assertSame([], $report['review']);
        self::assertSame('1250', $this->sample($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testANewerRunOverAPrintedResultIsNotUndone(): void
    {
        $id = $this->labResult('VL-REPEAT');
        $this->oldImportWrites($id, '900', '2026-11-20 10:00:00');

        self::assertSame(0, $this->repair()['restored']['vl']);
        self::assertSame('900', $this->sample($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testAnOlderRunOverANewerOneIsPutBack(): void
    {
        $id = $this->labResult('VL-OLDER', [
            'sample_tested_datetime' => '2026-11-20 10:00:00',
            'result' => '900',
            'result_value_log' => null,
            'manual_result_entry' => 'no',
            'result_approved_datetime' => '2026-11-20 10:00:00',
            'result_printed_datetime' => null,
        ]);
        $this->oldImportWrites($id, '1250', self::RUN);

        self::assertSame(1, $this->repair()['restored']['vl']);
        self::assertSame('900', $this->sample($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testADryRunChangesNothingAndASecondRunFindsNothing(): void
    {
        $id = $this->labResult('VL-TWICE');
        $this->oldImportWrites($id, 'Target Not Detected');

        self::assertSame(1, $this->repair(false)['restored']['vl'], 'the preview counts it');
        self::assertSame('Target Not Detected', $this->sample($id)['result'], 'and writes nothing');

        $this->repair();
        $second = $this->repair();

        self::assertSame(0, $second['restored']['vl']);
        self::assertSame([], $second['review']);
        self::assertSame('< 20', $this->sample($id)['result']);
    }

    #[RunInSeparateProcess]
    public function testASampleReplacedAgainSinceIsLeftAlone(): void
    {
        $id = $this->labResult('VL-RETESTED');
        $this->oldImportWrites($id, 'Target Not Detected');
        // A later retest saved the replayed result in turn: the interface attempt is no longer the last one.
        ContainerRegistry::get(TestAttemptService::class)->archive('vl', $id, TestAttemptService::BY_RETEST);
        LegacyAppHarness::db()->rawQuery("UPDATE form_vl SET result = '300' WHERE vl_sample_id = ?", [$id]);

        self::assertSame(0, $this->repair()['restored']['vl']);
        self::assertSame('300', $this->sample($id)['result']);
    }
}
