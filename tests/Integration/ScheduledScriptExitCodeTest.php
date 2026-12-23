<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Utilities\MiscUtility;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\TEST_FAILED;

/**
 * A scheduled script whose work failed exits non-zero, so the scheduler's run
 * record (bin/scheduled-task.php) shows the failure and bin/health.php can
 * alert. These scripts caught the error, logged it and exited 0, so a run that
 * failed every time was recorded as a success. Each case breaks the work by
 * leaving out a table the script needs.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class ScheduledScriptExitCodeTest extends TestCase
{
    private const DATABASE = 'intelis_scheduled_script_exit_code_test';

    private const LONG_AGO = '2020-01-01 00:00:00';

    protected function setUp(): void
    {
        if (!LegacyAppHarness::configured()) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
    }

    protected function tearDown(): void
    {
        if (LegacyAppHarness::configured()) {
            LegacyAppHarness::shutdown();
        }
    }

    /**
     * @param list<string> $tables
     * @param array<string, mixed> $config
     */
    private static function boot(array $tables, string $instanceType = 'vluser', array $config = []): void
    {
        $db = LegacyAppHarness::boot(self::database(), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', ...$tables,
        ], $config + ['modules' => ['vl' => true, 'eid' => true]]);
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => $instanceType,
        ]);
    }

    private static function database(): string
    {
        return TestRun::database(self::DATABASE);
    }

    /** form_vl and the tables its foreign keys point at. */
    private const FORM_VL = [
        'roles', 'user_details', 'facility_details', 'geographical_divisions',
        'batch_details', 'r_sample_status', 'r_funding_sources', 'r_implementation_partners',
        'form_vl', 'r_vl_sample_rejection_reasons', 'r_vl_sample_type', 'r_vl_test_reasons',
    ];

    public function testFlagDataIssuesFailsWhenAModulesScanFails(): void
    {
        // No form_eid and no s_data_issues: the EID scan cannot run
        self::boot([]);

        $run = LegacyAppHarness::runCliInProcess('bin/flag-data-issues.php', ['eid']);

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('failed', $run['output']);
    }

    public function testFlagDataIssuesSucceedsWhenEveryScanRuns(): void
    {
        self::boot([...self::FORM_VL, 's_data_issues', 's_data_issues_scan']);

        $run = LegacyAppHarness::runCliInProcess('bin/flag-data-issues.php', ['vl']);

        self::assertSame(0, $run['exit'], $run['output']);
    }

    public function testReferralsFailsWhenItCannotReadTheSamples(): void
    {
        // An STS with TB on, and no form_tb to read
        self::boot([], 'remoteuser', ['modules' => ['tb' => true]]);

        $run = LegacyAppHarness::runCliInProcess('bin/referrals.php');

        self::assertSame(1, $run['exit'], $run['output']);
    }

    /**
     * The lock sweep cannot read the samples; the sweeps after it still run,
     * and the run exits non-zero.
     */
    public function testUpdateSampleStatusFailsWhenOneSweepFails(): void
    {
        self::boot(self::FORM_VL, 'vluser', ['modules' => ['vl' => true]]);
        $db = LegacyAppHarness::db();
        $db->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Riverside Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
        foreach ([REJECTED, RECEIVED_AT_TESTING_LAB, TEST_FAILED] as $status) {
            $db->insert('r_sample_status', [
                'status_id' => $status, 'status_name' => "Status $status", 'status' => 'active',
            ]);
        }
        // For the failed-results sweep, which runs after the lock sweep
        $db->insert('form_vl', [
            'unique_id' => 'uid-1',
            'sample_code' => 'S-1',
            'facility_id' => 11,
            'result_status' => RECEIVED_AT_TESTING_LAB,
            'result' => 'Failed',
            'sample_collection_date' => date('Y-m-d H:i:s'),
            'request_created_datetime' => date('Y-m-d H:i:s'),
            'last_modified_datetime' => date('Y-m-d H:i:s'),
        ]);
        // The lock sweep reads this column; no other sweep does
        $db->rawQuery('ALTER TABLE form_vl DROP COLUMN locked');

        $run = LegacyAppHarness::runCliInProcess('bin/update-sample-status.php');

        self::assertSame(1, $run['exit'], $run['output']);
        // A sweep after the one that failed still ran
        self::assertSame(TEST_FAILED, (int) $db->rawQueryOne('SELECT result_status FROM form_vl')['result_status']);
    }

    public function testInterfaceFailsWhenTheImportFails(): void
    {
        // Interfacing on, pointed at the test database, which has no orders table
        self::boot(['instruments', 'instrument_machines'], 'vluser', ['interfacing' => [
            'enabled' => true,
            'database' => [
                'host' => (string) getenv('INTELIS_TEST_DB_HOST'),
                'username' => (string) getenv('INTELIS_TEST_DB_USER'),
                'password' => (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
                'port' => (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306),
                'db' => self::database(),
            ],
        ]]);
        $db = LegacyAppHarness::db();
        $db->insert('s_vlsm_instance', ['vlsm_instance_id' => 'test', 'last_interface_sync' => null]);
        $db->insert('system_config', ['display_name' => 'Lab', 'name' => 'sc_testing_lab_id', 'value' => '10']);

        $run = LegacyAppHarness::runCliInProcess('bin/interface.php');

        self::assertSame(1, $run['exit'], $run['output']);
    }

    /** The Interface Tool's own database, with one result that is not in MySQL yet. */
    private static function toolDatabase(): string
    {
        $folder = sys_get_temp_dir() . '/tool-' . bin2hex(random_bytes(6));
        mkdir($folder);
        $sqlite = new \PDO("sqlite:$folder/interface.db");
        $sqlite->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, order_id TEXT, test_type TEXT,'
            . ' ingestion_id TEXT, mysql_inserted INTEGER DEFAULT 0)');
        $sqlite->exec("INSERT INTO orders (order_id, test_type, ingestion_id) VALUES ('S-1', 'HIVVL', 'one')");
        self::boot([], 'vluser', ['interfacing' => [
            'enabled' => true,
            'sqlite3Path' => "$folder/interface.db",
            'database' => [
                'host' => (string) getenv('INTELIS_TEST_DB_HOST'),
                'username' => (string) getenv('INTELIS_TEST_DB_USER'),
                'password' => (string) (getenv('INTELIS_TEST_DB_PASS') ?: ''),
                'port' => (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306),
                'db' => self::database(),
            ],
        ]]);
        LegacyAppHarness::db()->rawQuery('CREATE TABLE orders (id INT AUTO_INCREMENT PRIMARY KEY,'
            . ' order_id VARCHAR(50), test_type VARCHAR(50), ingestion_id VARCHAR(36) UNIQUE)');
        return "$folder/interface.db";
    }

    private static function removeToolDatabase(string $path): void
    {
        chmod(dirname($path), 0755);
        chmod($path, 0644);
        array_map(unlink(...), glob("$path*") ?: []);
        rmdir(dirname($path));
    }

    /** The row is in MySQL, and the run that copied it stopped before marking it. */
    public function testAResultThatIsAlreadyInMysqlIsMarkedAsCopied(): void
    {
        $path = self::toolDatabase();
        $db = LegacyAppHarness::db();
        $db->insert('orders', ['order_id' => 'S-1', 'test_type' => 'HIVVL', 'ingestion_id' => 'one']);
        new \PDO("sqlite:$path")->exec("INSERT INTO orders (order_id, ingestion_id) VALUES ('S-2', 'two')");

        $run = LegacyAppHarness::runCliInProcess('bin/sync-interface-sqlite-mysql.php');

        $left = new \PDO("sqlite:$path")->query('SELECT COUNT(*) FROM orders WHERE mysql_inserted = 0')->fetchColumn();
        self::removeToolDatabase($path);
        self::assertSame(0, $run['exit'], $run['output']);
        self::assertSame(0, (int) $left);
        self::assertSame(['S-1', 'S-2'], array_column($db->rawQuery('SELECT order_id FROM orders'), 'order_id'));
    }

    #[TestWith([0444, 0755])]
    #[TestWith([0644, 0555])]
    public function testNothingIsCopiedWhenItCouldNotBeMarkedAsCopied(int $file, int $folder): void
    {
        $path = self::toolDatabase();
        chmod($path, $file);
        chmod(dirname($path), $folder);
        if (is_writable($path) && is_writable(dirname($path))) {
            self::removeToolDatabase($path);
            self::markTestSkipped('Root can write to every file.');
        }

        $run = LegacyAppHarness::runCliInProcess('bin/sync-interface-sqlite-mysql.php');

        self::removeToolDatabase($path);
        self::assertSame(1, $run['exit'], $run['output']);
        self::assertSame([], LegacyAppHarness::db()->rawQuery('SELECT order_id FROM orders'));
    }

    /** Every table housekeeping prunes, except user_page_usage. */
    private const HOUSEKEEPING_TABLES = [
        'user_login_history', 'track_api_requests', 'queue_sample_code_generation', 'temp_sample_import',
    ];

    /**
     * Housekeeping's arguments in the schedule. Forked, which is how it runs
     * without --foreground, the run the scheduler sees always exits 0.
     *
     * @return list<string>
     */
    private static function scheduledHousekeepingArgs(): array
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/sys/cron/ScheduledTasks.php');
        self::assertSame(1, preg_match(
            "#\\\$task\\('housekeeping', PHP_BINARY \\. ' ' \\. BIN_PATH \\. '/housekeeping\\.php ([^']*)'\\)#",
            $source,
            $m
        ), 'the housekeeping task in sys/cron/ScheduledTasks.php');
        return preg_split('/\s+/', trim($m[1])) ?: [];
    }

    /**
     * Runs housekeeping as the scheduler does, with a db-tools stand-in.
     *
     * @return array{exit: int, output: string}
     */
    private static function housekeeping(int|string $dbTools = 0): array
    {
        return LegacyAppHarness::runCliInProcess('bin/housekeeping.php', self::scheduledHousekeepingArgs(), '', [
            'INTELIS_CLI_TEST_VENDOR_BIN' => LegacyAppHarness::vendorBinStubs(['db-tools' => $dbTools]),
        ]);
    }

    private static function housekeepingLock(): string
    {
        return MiscUtility::getLockFile(dirname(__DIR__, 2) . '/bin/housekeeping.php');
    }

    public function testHousekeepingFailsWhenATableCannotBeCleaned(): void
    {
        self::boot(self::HOUSEKEEPING_TABLES);
        $db = LegacyAppHarness::db();
        $db->insert('activity_log', ['event_type' => 'old', 'action' => 'old', 'date_time' => self::LONG_AGO]);

        $run = self::housekeeping();

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('user_page_usage', $run['output']);
        // The other tables were still cleaned
        self::assertSame(0, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM activity_log')['n']);
        // and the run let go of its lock
        self::assertFileDoesNotExist(self::housekeepingLock());
    }

    public function testHousekeepingSucceedsWhenEveryStepRuns(): void
    {
        self::boot([...self::HOUSEKEEPING_TABLES, 'user_page_usage']);

        // db-tools runs first: it fails unless the run holds the lock by then
        $lock = var_export(self::housekeepingLock(), true);
        $run = self::housekeeping("exit(is_file($lock) && file_get_contents($lock) !== '' ? 0 : 7);");

        self::assertSame(0, $run['exit'], $run['output']);
        self::assertFileDoesNotExist(self::housekeepingLock());
    }

    public function testHousekeepingFailsWhenTheBackupCleanupFails(): void
    {
        self::boot([...self::HOUSEKEEPING_TABLES, 'user_page_usage']);

        $run = self::housekeeping(3);

        self::assertSame(1, $run['exit'], $run['output']);
        self::assertStringContainsString('db-tools clean exited with code 3', $run['output']);
    }

    public function testHousekeepingLeavesALockAnotherRunTookOver(): void
    {
        self::boot([...self::HOUSEKEEPING_TABLES, 'user_page_usage']);
        $lock = self::housekeepingLock();

        try {
            // Another run takes the lock over while this one is running
            $run = self::housekeeping('file_put_contents(' . var_export($lock, true) . ", 'other'); exit(0);");

            self::assertSame(0, $run['exit'], $run['output']);
            self::assertSame('other', file_get_contents($lock));
        } finally {
            @unlink($lock);
        }
    }

    public function testHousekeepingInTheForegroundSkipsWhileAnotherRunHoldsTheLock(): void
    {
        self::boot([...self::HOUSEKEEPING_TABLES, 'user_page_usage']);
        $db = LegacyAppHarness::db();
        $db->insert('activity_log', ['event_type' => 'old', 'action' => 'old', 'date_time' => self::LONG_AGO]);
        $lock = self::housekeepingLock();
        touch($lock);

        try {
            $run = self::housekeeping();

            self::assertSame(0, $run['exit'], $run['output']);
            self::assertStringContainsString('already running', $run['output']);
            self::assertSame(1, (int) $db->rawQueryOne('SELECT COUNT(*) AS n FROM activity_log')['n']);
            // The lock is the other run's: left in place
            self::assertFileExists($lock);
        } finally {
            @unlink($lock);
        }
    }
}
