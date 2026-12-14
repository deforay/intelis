<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;

/**
 * run-once/update-instruments-ids.php gives each instrument with a numeric id
 * a new id. A sample then points at an instrument when it names that
 * instrument's machine as its platform, or when it carries the instrument's
 * old numeric id. Every other sample keeps its instrument.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class RunOnceUpdateInstrumentIdsTest extends TestCase
{
    private const DATABASE = 'intelis_run_once_update_instrument_ids_test';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 's_run_once_scripts_log',
            'r_sample_status', 'facility_details', 'instruments', 'instrument_controls', 'instrument_machines',
            'form_vl', 'form_eid', 'form_covid19', 'covid19_tests', 'form_hepatitis', 'form_tb',
        ]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'vluser',
        ]);
        $db->insert('r_sample_status', ['status_id' => ACCEPTED, 'status_name' => 'Accepted']);
        $db->insert('instruments', [
            'instrument_id' => '5', 'machine_name' => 'Abbott', 'max_no_of_samples_in_a_batch' => 94,
        ]);
        $db->insert('instruments', [
            'instrument_id' => 'kept-id', 'machine_name' => 'Roche', 'max_no_of_samples_in_a_batch' => 94,
        ]);
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function vlSample(string $key, ?string $platform, ?string $instrumentId): void
    {
        LegacyAppHarness::db()->insert('form_vl', [
            'unique_id' => "U-$key",
            'vlsm_instance_id' => 'test',
            'sample_code' => "S-$key",
            'sample_collection_date' => '2026-09-25 09:00:00',
            'result_status' => ACCEPTED,
            'vl_test_platform' => $platform,
            'instrument_id' => $instrumentId,
        ]);
    }

    private static function instrumentOf(string $key): ?string
    {
        $row = LegacyAppHarness::db()->rawQueryOne('SELECT instrument_id FROM form_vl WHERE unique_id = ?', ["U-$key"]);
        return $row['instrument_id'] ?? null;
    }

    public function testSamplesFollowTheirInstrumentToItsNewId(): void
    {
        self::vlSample('by-platform', 'Abbott', null);
        self::vlSample('by-old-id', 'Something else', '5');
        self::vlSample('kept-instrument', 'Roche', null);
        self::vlSample('other', 'Hologic', 'elsewhere');

        $run = LegacyAppHarness::runCliInProcess('run-once/update-instruments-ids.php');
        self::assertSame(0, $run['exit'], $run['output']);

        $newId = LegacyAppHarness::db()->rawQueryOne(
            "SELECT instrument_id FROM instruments WHERE machine_name = 'Abbott'"
        )['instrument_id'];
        self::assertNotSame('5', $newId);
        self::assertSame($newId, self::instrumentOf('by-platform'));
        self::assertSame($newId, self::instrumentOf('by-old-id'));
        self::assertSame('kept-id', self::instrumentOf('kept-instrument'));
        self::assertSame('elsewhere', self::instrumentOf('other'));
    }
}
