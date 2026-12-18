<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * run-once/restore-target-not-detected-from-vl-message.php puts Target Not Detected
 * back on interfaced VL results that were stored as the Low or High Viral Load
 * Message, and marks them to be synced again. Other results are left alone, and an
 * instrument's Low VL Result Text that holds a message is cleared.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RunOnceRestoreTargetNotDetectedTest extends TestCase
{
    private const DATABASE = 'intelis_run_once_restore_tnd_test';

    private const LOW_MESSAGE = 'Charge virale suffisamment contrôlée: poursuivre le traitement en cours';
    private const HIGH_MESSAGE = 'Charge virale élevée: renforcer l\'observance';
    private const INSTRUMENT_ONLY_TEXT = 'Bonne suppression virale, continuer le traitement actuel';
    // A lab's own text, with extra spaces in it.
    private const PADDED_TEXT = 'Charge virale       indétectable, continuer';
    private const OLD_MODIFIED = '2026-12-01 10:00:00';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 's_run_once_scripts_log',
            'r_sample_status', 'facility_details', 'instruments', 'form_vl',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $db->insert('global_config', ['display_name' => 'Low VL', 'name' => 'l_vl_msg', 'value' => self::LOW_MESSAGE]);
        $db->insert('global_config', [
            'display_name' => 'High VL', 'name' => 'h_vl_msg', 'value' => self::HIGH_MESSAGE,
        ]);
        $db->insert('r_sample_status', ['status_id' => ACCEPTED, 'status_name' => 'Accepted']);
        $db->insert('instruments', [
            'instrument_id' => 'roche', 'machine_name' => 'Roche Cobas 5800',
            'max_no_of_samples_in_a_batch' => 94, 'low_vl_result_text' => self::LOW_MESSAGE,
        ]);
        $db->insert('instruments', [
            'instrument_id' => 'abbott', 'machine_name' => 'Abbott',
            'max_no_of_samples_in_a_batch' => 94, 'low_vl_result_text' => '< 40',
        ]);
        $db->insert('instruments', [
            'instrument_id' => 'siemens', 'machine_name' => 'Siemens',
            'max_no_of_samples_in_a_batch' => 94, 'low_vl_result_text' => self::HIGH_MESSAGE,
        ]);
        $db->insert('instruments', [
            'instrument_id' => 'padded', 'machine_name' => 'Padded',
            'max_no_of_samples_in_a_batch' => 94, 'low_vl_result_text' => self::PADDED_TEXT,
        ]);
        $db->insert('instruments', [
            'instrument_id' => 'hologic', 'machine_name' => 'Hologic',
            'max_no_of_samples_in_a_batch' => 94, 'low_vl_result_text' => self::INSTRUMENT_ONLY_TEXT,
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function vlSample(
        string $key,
        string $result,
        ?string $importFile,
        ?string $text = null,
        ?string $category = null,
        ?string $instrumentId = 'roche'
    ): void {
        LegacyAppHarness::db()->insert('form_vl', [
            'unique_id' => "U-$key",
            'vlsm_instance_id' => 'test',
            'sample_code' => "S-$key",
            'sample_collection_date' => '2026-12-10 09:00:00',
            'result_status' => ACCEPTED,
            'result' => $result,
            'result_value_text' => $text ?? $result,
            'vl_result_category' => $category,
            'instrument_id' => $instrumentId,
            'import_machine_file_name' => $importFile,
            'result_printed_datetime' => self::OLD_MODIFIED,
            'result_dispatched_datetime' => self::OLD_MODIFIED,
            'last_modified_datetime' => self::OLD_MODIFIED,
            'data_sync' => 1,
        ]);
    }

    /** @return array<string, mixed> */
    private static function sample(string $key): array
    {
        return LegacyAppHarness::db()->rawQueryOne(
            'SELECT result, result_value_text, vl_result_category, data_sync, last_modified_datetime,
                    result_printed_datetime, result_dispatched_datetime
               FROM form_vl WHERE unique_id = ?',
            ["U-$key"]
        );
    }

    public function testInterfacedResultsHoldingAMessageAreRestoredAndResynced(): void
    {
        self::vlSample('low', self::LOW_MESSAGE, 'interface');
        self::vlSample('low-spaced', '  ' . mb_strtoupper(self::LOW_MESSAGE) . ' ', 'interface');
        self::vlSample('high', self::HIGH_MESSAGE, 'interface', null, 'not suppressed');
        self::vlSample('line-break', str_replace(': ', ":\r\n", self::LOW_MESSAGE), 'interface');
        self::vlSample('instrument-only', self::INSTRUMENT_ONLY_TEXT, 'interface', null, null, 'hologic');
        // The same text from another instrument did not come from Hologic's setting.
        self::vlSample('other-instrument', self::INSTRUMENT_ONLY_TEXT, 'interface', null, null, 'abbott');
        self::vlSample('padded', 'charge virale indétectable, continuer', 'interface', null, null, 'padded');
        self::vlSample('long-unrelated', 'HIV-1 Detected, repeat on a new sample please', 'interface');
        // A real count beside a stale text is not a substituted Target Not Detected.
        self::vlSample('count-and-text', '1500', 'interface', self::LOW_MESSAGE);
        self::vlSample('manual', self::LOW_MESSAGE, null);
        self::vlSample('file-import', self::LOW_MESSAGE, 'roche-results.xlsx');
        // Conversion off: the analyzer's value stayed in result, the message went beside it.
        self::vlSample('text-only', 'TND', 'interface', self::LOW_MESSAGE);
        self::vlSample('number', '1200', 'interface');

        $run = LegacyAppHarness::runCliInProcess('run-once/restore-target-not-detected-from-vl-message.php');
        self::assertSame(0, $run['exit'], $run['output']);

        foreach (['low', 'low-spaced', 'high', 'line-break'] as $key) {
            $row = self::sample($key);
            self::assertSame('Target Not Detected', $row['result'], $key);
            self::assertSame('Target Not Detected', $row['result_value_text'], $key);
            self::assertSame(0, (int) $row['data_sync'], $key);
            self::assertGreaterThan(self::OLD_MODIFIED, $row['last_modified_datetime'], $key);
            self::assertNull($row['result_printed_datetime'], $key);
            self::assertNull($row['result_dispatched_datetime'], $key);
        }

        self::assertSame('suppressed', self::sample('high')['vl_result_category']);

        $textOnly = self::sample('text-only');
        self::assertSame('TND', $textOnly['result']);
        self::assertSame('Target Not Detected', $textOnly['result_value_text']);
        self::assertSame(0, (int) $textOnly['data_sync']);
        self::assertNull($textOnly['result_printed_datetime']);
        self::assertNull($textOnly['result_dispatched_datetime']);

        $untouched = [
            'manual' => self::LOW_MESSAGE,
            'file-import' => self::LOW_MESSAGE,
            'number' => '1200',
            // A lab's own long result text is its chosen result, not a mistake.
            'instrument-only' => self::INSTRUMENT_ONLY_TEXT,
            'other-instrument' => self::INSTRUMENT_ONLY_TEXT,
            'padded' => 'charge virale indétectable, continuer',
            'long-unrelated' => 'HIV-1 Detected, repeat on a new sample please',
            'count-and-text' => '1500',
        ];
        foreach ($untouched as $key => $result) {
            $row = self::sample($key);
            self::assertSame($result, $row['result'], $key);
            self::assertSame(1, (int) $row['data_sync'], $key);
            self::assertSame(self::OLD_MODIFIED, $row['last_modified_datetime'], $key);
            self::assertSame(self::OLD_MODIFIED, $row['result_printed_datetime'], $key);
            self::assertSame(self::OLD_MODIFIED, $row['result_dispatched_datetime'], $key);
        }

        $texts = array_column(
            LegacyAppHarness::db()->rawQuery('SELECT instrument_id, low_vl_result_text FROM instruments'),
            'low_vl_result_text',
            'instrument_id'
        );
        self::assertNull($texts['roche']);
        self::assertSame(self::INSTRUMENT_ONLY_TEXT, $texts['hologic']);
        self::assertNull($texts['siemens']);
        self::assertSame(self::PADDED_TEXT, $texts['padded']);
        self::assertSame('< 40', $texts['abbott']);
    }

    public function testAnStsLeavesResultsAndInstrumentsAlone(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'remoteuser' WHERE name = 'sc_user_type'");
        self::vlSample('sts-low', self::LOW_MESSAGE, 'interface');

        $run = LegacyAppHarness::runCliInProcess('run-once/restore-target-not-detected-from-vl-message.php');
        self::assertSame(0, $run['exit'], $run['output']);

        $row = self::sample('sts-low');
        self::assertSame(self::LOW_MESSAGE, $row['result']);
        self::assertSame(1, (int) $row['data_sync']);
        self::assertSame(self::OLD_MODIFIED, $row['last_modified_datetime']);
        $roche = $db->rawQueryOne("SELECT low_vl_result_text FROM instruments WHERE instrument_id = 'roche'");
        self::assertSame(self::LOW_MESSAGE, $roche['low_vl_result_text']);
    }

    /**
     * A standalone instance receives analyzer results too. Its own script repairs
     * them, as the LIS script does on a lab.
     */
    public function testAStandaloneInstanceRepairsItsResults(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'standalone' WHERE name = 'sc_user_type'");
        self::vlSample('standalone-low', self::LOW_MESSAGE, 'interface');

        $run = LegacyAppHarness::runCliInProcess(
            'run-once/restore-target-not-detected-from-vl-message-standalone.php'
        );
        self::assertSame(0, $run['exit'], $run['output']);

        $row = self::sample('standalone-low');
        self::assertSame('Target Not Detected', $row['result']);
        self::assertSame('Target Not Detected', $row['result_value_text']);
        self::assertSame('suppressed', $row['vl_result_category']);
        $roche = $db->rawQueryOne("SELECT low_vl_result_text FROM instruments WHERE instrument_id = 'roche'");
        self::assertNull($roche['low_vl_result_text'], 'the setting that held the message is cleared');
    }

    /** The standalone script leaves an STS's results alone, as the LIS script does. */
    public function testTheStandaloneRepairLeavesAnStsAlone(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE system_config SET value = 'remoteuser' WHERE name = 'sc_user_type'");
        self::vlSample('sts-low', self::LOW_MESSAGE, 'interface');

        $run = LegacyAppHarness::runCliInProcess(
            'run-once/restore-target-not-detected-from-vl-message-standalone.php'
        );
        self::assertSame(0, $run['exit'], $run['output']);

        $row = self::sample('sts-low');
        self::assertSame(self::LOW_MESSAGE, $row['result']);
        self::assertSame(1, (int) $row['data_sync']);
        self::assertSame(self::OLD_MODIFIED, $row['last_modified_datetime']);
    }

    public function testAMessageThatReadsAsAResultChangesNothing(): void
    {
        $db = LegacyAppHarness::db();
        $db->rawQuery("UPDATE global_config SET value = '1500' WHERE name = 'h_vl_msg'");
        $db->rawQuery("UPDATE global_config SET value = 'Suppressed' WHERE name = 'l_vl_msg'");
        $db->rawQuery('UPDATE instruments SET low_vl_result_text = NULL');
        self::vlSample('real-1500', '1500', 'interface');
        self::vlSample('real-suppressed', 'Suppressed', 'interface');
        // An analyzer limit in an instrument setting is a result, not a message.
        $titerMax = 'HIV-1 >                          Titer Max';
        $db->rawQuery("UPDATE instruments SET low_vl_result_text = ? WHERE instrument_id = 'roche'", [$titerMax]);
        self::vlSample('real-titer-max', 'HIV-1 > Titer Max', 'interface');

        $run = LegacyAppHarness::runCliInProcess('run-once/restore-target-not-detected-from-vl-message.php');
        self::assertSame(0, $run['exit'], $run['output']);

        self::assertSame('1500', self::sample('real-1500')['result']);
        self::assertSame(1, (int) self::sample('real-1500')['data_sync']);
        self::assertSame('Suppressed', self::sample('real-suppressed')['result']);
        self::assertSame(1, (int) self::sample('real-suppressed')['data_sync']);
        self::assertSame('HIV-1 > Titer Max', self::sample('real-titer-max')['result']);
    }
}
