<?php

declare(strict_types=1);

namespace Tests\Integration;

use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REFERRED;

/**
 * The cron scripts under bin/ pick rows by status, age or lab. Each test runs
 * the script in its own process and keeps a row on each side of every
 * condition, so a missing condition reaches a row it must leave alone.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class BinCronScriptsScopeTest extends TestCase
{
    private const DATABASE = 'intelis_bin_cron_scripts_scope_test';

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
    private static function boot(array $tables, array $config = []): void
    {
        LegacyAppHarness::boot(TestRun::database(self::DATABASE), [
            's_vlsm_instance', 'system_config', 'global_config', 'activity_log', ...$tables,
        ], $config);
    }

    /** @param list<string> $args */
    private static function runScript(string $script, array $args = []): string
    {
        $run = LegacyAppHarness::runCliInProcess($script, $args);
        self::assertSame(0, $run['exit'], $run['output']);
        return $run['output'];
    }

    private static function value(string $sql, array $params = []): mixed
    {
        $row = LegacyAppHarness::db()->rawQueryOne($sql, $params);
        return $row === null ? null : array_values($row)[0];
    }

    /** @param array<string, mixed> $row */
    private static function job(array $row): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('scheduled_jobs', $row + ['job' => 'probe.php', 'status' => 'pending', 'run_once' => 'no']);
        return (int) $db->getInsertId();
    }

    private static function jobStatus(int $id): string
    {
        return (string) self::value('SELECT status FROM scheduled_jobs WHERE job_id = ?', [$id]);
    }

    /**
     * A bin folder of the test's own. Its probe.php job writes down its own status
     * while it runs, so the test sees whether run-jobs marked it first.
     */
    private static function jobFolder(): string
    {
        $parent = VAR_PATH . '/run-jobs-' . getmypid();
        $folder = $parent . '/bin';
        @mkdir($folder, 0777, true);
        file_put_contents($folder . '/probe.php', <<<'PHP'
            <?php
            $db = new mysqli(
                (string) getenv('INTELIS_TEST_DB_HOST'),
                (string) getenv('INTELIS_TEST_DB_USER'),
                (string) getenv('INTELIS_TEST_DB_PASS'),
                (string) getenv('INTELIS_CLI_TEST_DB'),
                (int) (getenv('INTELIS_TEST_DB_PORT') ?: 3306)
            );
            $status = $db->query("SELECT status FROM scheduled_jobs WHERE job = 'probe.php' AND run_once = 'no'");
            file_put_contents(__DIR__ . '/seen', (string) $status->fetch_row()[0]);
            PHP);
        // Outside the bin folder, so a job naming it is refused
        file_put_contents($parent . '/outside.php', '<?php');
        return $folder;
    }

    public function testRunningJobsStartsOnlyDuePendingJobsAndMarksThemFirst(): void
    {
        self::boot(['scheduled_jobs']);
        $folder = self::jobFolder();
        $due = self::job(['scheduled_on' => self::LONG_AGO]);
        $later = self::job(['scheduled_on' => '2099-01-01 00:00:00']);
        // Before, the OR matched a run-once job of any status, so this one was started again
        $running = self::job(['status' => 'processing', 'run_once' => 'yes']);
        $badScript = self::job(['job' => '../outside.php', 'scheduled_on' => self::LONG_AGO]);

        $run = LegacyAppHarness::runCliInProcess('bin/run-jobs.php', [], '', ['INTELIS_CLI_TEST_BIN_PATH' => $folder]);

        self::assertSame(0, $run['exit'], $run['output']);
        // Before, the mark ran with LIMIT 0, so a running job still read pending
        self::assertSame('processing', (string) @file_get_contents($folder . '/seen'), $run['output']);
        self::assertSame('completed', self::jobStatus($due));
        self::assertNotNull(self::value('SELECT completed_on FROM scheduled_jobs WHERE job_id = ?', [$due]));
        self::assertSame('pending', self::jobStatus($later));
        self::assertSame('processing', self::jobStatus($running));
        self::assertSame('failed', self::jobStatus($badScript));
    }

    /** @param array<string, mixed> $row */
    private static function command(string $status, string $requestedAt): string
    {
        $id = bin2hex(random_bytes(8));
        LegacyAppHarness::db()->insert('s_lis_remote_commands', [
            'command_id' => $id, 'lab_id' => 5, 'command' => 'backup', 'status' => $status,
            'requested_at' => $requestedAt, 'nonce' => bin2hex(random_bytes(8)),
        ]);
        return $id;
    }

    public function testPruningRemoteCommandsDeletesOnlyOldFinishedCommands(): void
    {
        self::boot(['s_lis_remote_commands']);
        $oldFinished = self::command('completed', self::LONG_AGO);
        $oldInFlight = self::command('running', self::LONG_AGO);
        $recentFinished = self::command('failed', date('Y-m-d H:i:s'));

        self::runScript('bin/prune-remote-commands.php');

        $exists = 'SELECT COUNT(*) FROM s_lis_remote_commands WHERE command_id = ?';
        self::assertSame(0, (int) self::value($exists, [$oldFinished]));
        self::assertSame(1, (int) self::value($exists, [$oldInFlight]));
        self::assertSame(1, (int) self::value($exists, [$recentFinished]));
    }

    public function testHousekeepingDeletesOnlyExpiredRows(): void
    {
        self::boot([
            'user_login_history', 'track_api_requests', 'user_page_usage', 'queue_sample_code_generation',
            'temp_sample_import',
        ]);
        $db = LegacyAppHarness::db();
        foreach (['old' => self::LONG_AGO, 'new' => date('Y-m-d H:i:s')] as $key => $when) {
            $db->insert('activity_log', ['event_type' => $key, 'action' => $key, 'date_time' => $when]);
        }
        foreach ([[1, 'done'], [0, 'waiting']] as [$processed, $key]) {
            $db->insert('queue_sample_code_generation', [
                'unique_id' => "U-$key", 'test_type' => 'vl', 'processed' => $processed,
                'updated_datetime' => self::LONG_AGO,
            ]);
        }

        // --child: housekeeping otherwise forks and runs its real file, outside the test.
        // A db-tools that cleans nothing and succeeds.
        $run = LegacyAppHarness::runCliInProcess('bin/housekeeping.php', ['--child'], '', [
            'INTELIS_CLI_TEST_VENDOR_BIN' => LegacyAppHarness::vendorBinStubs(['db-tools' => 0]),
        ]);
        self::assertSame(0, $run['exit'], $run['output']);

        self::assertSame(['new'], array_column(
            $db->rawQuery('SELECT event_type FROM activity_log ORDER BY event_type'),
            'event_type'
        ));
        // A code still to be made is kept, however old
        self::assertSame(['U-waiting'], array_column(
            $db->rawQuery('SELECT unique_id FROM queue_sample_code_generation'),
            'unique_id'
        ));
    }

    /** @param array<string, mixed> $row */
    private static function tbSample(array $row): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_tb', $row + [
            'unique_id' => 'U-' . bin2hex(random_bytes(4)),
            'vlsm_instance_id' => 'test',
            'sample_code' => 'S-' . bin2hex(random_bytes(3)),
            'sample_collection_date' => '2026-09-25 09:00:00',
            'lab_id' => 5,
            'result_status' => RECEIVED_AT_TESTING_LAB,
        ]);
        return (int) $db->getInsertId();
    }

    public function testReferralsMoveOnlySamplesReferredToAnotherLab(): void
    {
        self::boot(['r_sample_status', 'facility_details', 'form_tb', 'tb_tests', 'tb_referral_history'], [
            'modules' => ['tb' => true],
        ]);
        $db = LegacyAppHarness::db();
        $db->insert('system_config', [
            'display_name' => 'Instance type', 'name' => 'sc_user_type', 'value' => 'remoteuser',
        ]);
        $db->rawQuery(
            'INSERT INTO r_sample_status (status_id, status_name) VALUES (?, ?), (?, ?)',
            [RECEIVED_AT_TESTING_LAB, 'Received at lab', REFERRED, 'Referred']
        );
        $referred = self::tbSample(['referred_to_lab_id' => 6, 'referred_by' => 'u1']);
        $sameLab = self::tbSample(['referred_to_lab_id' => 5]);
        $notReferred = self::tbSample([]);

        self::runScript('bin/referrals.php');

        $sample = 'SELECT lab_id, result_status FROM form_tb WHERE tb_id = ?';
        self::assertSame(['lab_id' => 6, 'result_status' => REFERRED], array_map(
            'intval',
            $db->rawQueryOne($sample, [$referred])
        ));
        foreach ([$sameLab, $notReferred] as $id) {
            self::assertSame(['lab_id' => 5, 'result_status' => RECEIVED_AT_TESTING_LAB], array_map(
                'intval',
                $db->rawQueryOne($sample, [$id])
            ));
        }
        self::assertSame(
            [['tb_id' => $referred, 'from_lab_id' => 5, 'to_lab_id' => 6]],
            array_map(
                static fn(array $row): array => array_map('intval', $row),
                $db->rawQuery('SELECT tb_id, from_lab_id, to_lab_id FROM tb_referral_history')
            )
        );
    }

    /** @param array<string, mixed> $row */
    private static function vlSample(array $row): int
    {
        $db = LegacyAppHarness::db();
        $db->insert('form_vl', $row + [
            'unique_id' => bin2hex(random_bytes(8)), 'vlsm_instance_id' => 'probe', 'vlsm_country_id' => 1,
            'result_status' => ACCEPTED, 'last_modified_datetime' => date('Y-m-d H:i:s'),
        ]);
        return (int) $db->getInsertId();
    }

    /**
     * An accepted sample with no result goes back to received. Every run finds one
     * changed in the last day. An older one is found by the run a day that reads them all.
     */
    public function testAcceptedSamplesWithNoResultGoBackToReceived(): void
    {
        self::boot(['r_sample_status', 'form_vl', 'instruments']);
        LegacyAppHarness::seedDefaults('r_sample_status');
        $marker = CACHE_PATH . '/vl-accepted-without-result.checked';
        $status = static fn(int $id): int
            => (int) self::value('SELECT result_status FROM form_vl WHERE vl_sample_id = ?', [$id]);
        $atLab = self::vlSample(['sample_code' => 'VL1', 'result' => null]);
        $atClinic = self::vlSample(['result' => '']);
        $withResult = self::vlSample(['sample_code' => 'VL2', 'result' => '50']);
        $old = self::vlSample(['sample_code' => 'VL3', 'result' => '', 'last_modified_datetime' => self::LONG_AGO]);
        @mkdir(CACHE_PATH, 0777, true);

        try {
            touch($marker, time() - 3600);
            self::runScript('bin/update-vl-suppression.php');
            self::assertSame(RECEIVED_AT_TESTING_LAB, $status($atLab));
            self::assertSame(RECEIVED_AT_CLINIC, $status($atClinic));
            self::assertSame(ACCEPTED, $status($withResult));
            self::assertSame(ACCEPTED, $status($old), 'an old sample waits for the check of all samples');

            touch($marker, time() - 90000);
            self::runScript('bin/update-vl-suppression.php');
            self::assertSame(RECEIVED_AT_TESTING_LAB, $status($old));
            self::assertSame(ACCEPTED, $status($withResult));
            clearstatcache();
            self::assertLessThan(60, time() - (int) filemtime($marker), 'the next check of all samples is a day away');

            unlink($marker);
            $older = self::vlSample(['sample_code' => 'VL4', 'last_modified_datetime' => self::LONG_AGO]);
            self::runScript('bin/update-vl-suppression.php');
            self::assertSame(RECEIVED_AT_TESTING_LAB, $status($older), 'the first run checks all samples');
        } finally {
            @unlink($marker);
        }
    }
}
