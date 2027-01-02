<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;

/**
 * bin/interface.php reads results from the Interface Tool's orders table and
 * marks each row it handled. bin/external/results.php sends finished VL
 * results to an external receiver and marks each one it sent. Each test keeps
 * rows on both sides of every condition, so a missing condition reads or marks
 * a row it must leave alone.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class BinInterfaceScriptsScopeTest extends TestCase
{
    private const DATABASE = 'intelis_bin_interface_scripts_scope_test';

    private const LONG_AGO = '2020-01-01 00:00:00';

    /** @var resource|null the stub receiver */
    private $receiver = null;

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if (is_resource($this->receiver)) {
            proc_terminate($this->receiver, 9);
            proc_close($this->receiver);
        }
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    private static function value(string $sql, array $params = []): mixed
    {
        $row = LegacyAppHarness::db()->rawQueryOne($sql, $params);
        return $row === null ? null : array_values($row)[0];
    }

    /** @param list<string> $args */
    private static function runScript(string $script, array $args = []): string
    {
        $run = LegacyAppHarness::runCliInProcess($script, $args);
        self::assertSame(0, $run['exit'], $run['output']);
        return $run['output'];
    }

    // ---- bin/interface.php --------------------------------------------------

    /**
     * The orders table goes in the test database, and the interface connection
     * points at that same database.
     */
    private static function bootInterface(): void
    {
        $database = TestRun::database(self::DATABASE);
        LegacyAppHarness::boot($database, [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'r_sample_status',
            'facility_details', 'form_vl', 'form_eid', 'roles', 'user_details', 'instruments',
            'instrument_machines', 'test_result_attempts', 'result_import_stats', 'instrument_control_results',
        ], [
            'modules' => ['vl' => true, 'eid' => true],
            'interfacing' => [
                'enabled' => true,
                'database' => [
                    'host' => (string) getenv('INTELIS_TEST_DB_HOST'),
                    'username' => (string) getenv('INTELIS_TEST_DB_USER'),
                    'password' => (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
                    'port' => (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306),
                    'db' => $database,
                ],
            ],
        ]);
        $db = LegacyAppHarness::db();
        $schema = (string) file_get_contents(dirname(__DIR__, 2) . '/sql/interface-init.sql');
        preg_match('/CREATE TABLE IF NOT EXISTS `orders` \(.*?\) ENGINE=[^;]*;/s', $schema, $orders);
        $db->rawQuery($orders[0]);
        $db->rawQuery('ALTER TABLE orders ADD COLUMN notes TEXT NULL, ADD COLUMN ingestion_id VARCHAR(36) NULL');
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test', 'last_interface_sync' => null]);
        $db->insert('system_config', ['display_name' => 'Lab', 'name' => 'sc_testing_lab_id', 'value' => '10']);
        $db->insert('system_config', ['display_name' => 'Type', 'name' => 'sc_user_type', 'value' => 'vluser']);
    }

    /** @param array<string, mixed> $row */
    private static function order(int $id, array $row): void
    {
        LegacyAppHarness::db()->insert('orders', $row + [
            'id' => $id,
            'order_id' => "NO-SUCH-SAMPLE-$id",
            'test_type' => 'vl',
            'results' => '450',
            'analysed_date_time' => '2026-11-13 16:20:00',
            'result_status' => 1,
            'lims_sync_status' => 0,
            'added_on' => self::LONG_AGO,
        ]);
    }

    /** @return array{0: int, 1: ?string} */
    private static function sync(int $id): array
    {
        $row = LegacyAppHarness::db()->rawQueryOne(
            'SELECT lims_sync_status, lims_sync_date_time FROM orders WHERE id = ?',
            [$id]
        );
        return [(int) $row['lims_sync_status'], $row['lims_sync_date_time']];
    }

    /**
     * No sample matches any order, so every row read is marked 2. A row not read
     * keeps its status and has no sync time.
     */
    public function testTheImportReadsOnlyPendingFinalOrFailedRuns(): void
    {
        self::bootInterface();
        self::order(1, []);
        self::order(2, ['lims_sync_status' => 1]);
        // Not final, and not a failed run
        self::order(3, ['result_status' => 0]);
        self::order(4, ['result_status' => 0, 'results' => 'Failed']);

        self::runScript('bin/interface.php', ['silent']);

        self::assertSame(2, self::sync(1)[0]);
        self::assertSame([1, null], self::sync(2));
        self::assertSame([0, null], self::sync(3));
        self::assertSame(2, self::sync(4)[0]);
    }

    /** A days-back run also reads synced rows that arrived in that window, and still every pending row. */
    public function testADaysBackImportAlsoReadsRecentSyncedRuns(): void
    {
        self::bootInterface();
        self::order(1, ['lims_sync_status' => 1, 'added_on' => date('Y-m-d H:i:s')]);
        self::order(2, ['lims_sync_status' => 1]);
        // Pending and older than the window: still read
        self::order(3, []);

        self::runScript('bin/interface.php', ['3', 'silent']);

        self::assertSame(2, self::sync(1)[0]);
        self::assertSame([1, null], self::sync(2));
        self::assertSame(2, self::sync(3)[0]);
    }

    /** A control is read with any status, and is saved as a control. */
    public function testTheImportSavesControlsAlsoWhenTheyAreNotFinal(): void
    {
        self::bootInterface();
        LegacyAppHarness::db()->rawQuery('ALTER TABLE orders ADD COLUMN control_type VARCHAR(20) NULL');
        self::order(1, ['result_status' => 0]);
        self::order(2, [
            'order_id' => 'QC 1', 'result_status' => 0, 'control_type' => 'other', 'ingestion_id' => 'uid-2',
        ]);

        self::order(3, ['result_status' => 0, 'control_type' => ' ']);

        self::runScript('bin/interface.php', ['silent']);

        self::assertSame([0, null], self::sync(1));
        self::assertSame([0, null], self::sync(3), 'an empty type is not a control');
        self::assertSame(1, self::sync(2)[0]);
        self::assertSame('QC 1', self::value("SELECT control_name FROM instrument_control_results WHERE lab_id = 10"));
    }

    // ---- bin/external/results.php -------------------------------------------

    /**
     * A receiver on a free local port that accepts every result. Returns the
     * folder holding the interop config that names it.
     */
    private function startReceiver(): string
    {
        $folder = VAR_PATH . '/external-results-' . getmypid();
        @mkdir($folder . '/configs', 0777, true);
        file_put_contents($folder . '/receiver.php', '<?php header("Content-Type: application/json"); echo "{}";');

        $probe = stream_socket_server('tcp://127.0.0.1:0');
        $address = (string) stream_socket_get_name($probe, false);
        $port = (int) substr($address, strrpos($address, ':') + 1);
        fclose($probe);
        $this->receiver = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:$port", $folder . '/receiver.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes
        );
        for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; $i++) {
            usleep(100_000);
        }
        file_put_contents(
            $folder . '/configs/config.interop.php',
            "<?php\ndefine('EXTERNAL_RESULTS_RECEIVER_URL', 'http://127.0.0.1:$port/');\n"
        );
        return $folder . '/configs';
    }

    /** @param array<string, mixed> $row */
    private static function vlSample(string $key, array $row): void
    {
        LegacyAppHarness::db()->insert('form_vl', $row + [
            'unique_id' => "U-$key",
            'vlsm_instance_id' => 'test',
            'sample_code' => "S-$key",
            'app_sample_code' => "APP-$key",
            'sample_collection_date' => '2026-09-25 09:00:00',
            'result_status' => ACCEPTED,
            'result' => '450',
        ]);
    }

    private static function sentStatus(string $key): ?string
    {
        $status = self::value('SELECT result_sent_to_source FROM form_vl WHERE unique_id = ?', ["U-$key"]);
        return $status === null ? null : (string) $status;
    }

    public function testExternalResultsSendsOnlyFinishedUnsentAppResults(): void
    {
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', 'r_sample_status',
            'facility_details', 'form_vl', 'track_api_requests',
        ]);
        LegacyAppHarness::db()->rawQuery(
            'INSERT INTO r_sample_status (status_id, status_name) VALUES (?, ?), (?, ?), (?, ?)',
            [ACCEPTED, 'Accepted', REJECTED, 'Rejected', RECEIVED_AT_TESTING_LAB, 'Received at lab']
        );
        self::vlSample('result', []);
        self::vlSample('rejected', ['result' => null, 'result_status' => REJECTED, 'is_sample_rejected' => 'yes']);
        self::vlSample('no-result', ['result' => null]);
        self::vlSample('not-from-app', ['app_sample_code' => null]);
        self::vlSample('failed-before', ['result_sent_to_source' => 'failed']);
        self::vlSample('not-finished', ['result_status' => RECEIVED_AT_TESTING_LAB]);
        $configs = $this->startReceiver();

        $run = LegacyAppHarness::runCliInProcess('bin/external/results.php', [], '', [
            'INTELIS_CLI_TEST_CONFIG_PATH' => $configs,
        ]);

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame('sent', self::sentStatus('result'), $run['output']);
        self::assertSame('sent', self::sentStatus('rejected'));
        self::assertSame('pending', self::sentStatus('no-result'));
        self::assertSame('pending', self::sentStatus('not-from-app'));
        self::assertSame('failed', self::sentStatus('failed-before'));
        self::assertSame('pending', self::sentStatus('not-finished'));
    }
}
