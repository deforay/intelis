<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\LabPerformanceIndicatorsService;
use App\Services\STS\ResultsService;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

/**
 * The STS keeps a failed run that a lab's synced repeat replaces.
 *
 * A lab's LIS keeps its own failed runs, but they never reach the STS, and the STS
 * overwrote its copy of the sample when the repeat's result arrived. Programs that
 * read the STS saw no re-test anywhere: Repeated Tests was empty, the Re-tested count
 * was zero. Every other sync must keep nothing, or each approval and print would add
 * a row.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class StsKeepsFailedRunsTest extends TestCase
{
    private const LAB = 7;

    private bool $booted = false;

    protected function tearDown(): void
    {
        if ($this->booted) {
            LegacyAppHarness::shutdown();
        }
    }

    private function boot(): void
    {
        if (!getenv('INTELIS_TEST_DB_HOST') || !getenv('INTELIS_TEST_DB_USER')) {
            self::markTestSkipped('Set INTELIS_TEST_DB_HOST and INTELIS_TEST_DB_USER to run integration tests.');
        }
        $database = TestRun::database('intelis_sts_keeps_failed_runs_test');
        if (!defined('SYSTEM_CONFIG')) {
            define('SYSTEM_CONFIG', ['database' => ['db' => $database], 'modules' => ['vl' => true]]);
        }
        $db = LegacyAppHarness::boot($database, [
            'system_config', 'global_config', 's_vlsm_instance', 'r_sample_status', 'form_vl', 'roles',
            'user_details', 'r_vl_sample_rejection_reasons', 'facility_details', 'specimen_manifests',
            'audit_log', 'test_result_attempts',
        ]);
        $this->booted = true;
        $db->rawQuery(
            "INSERT INTO r_sample_status (status_id, status_name)
             VALUES (4, 'Rejected'), (5, 'Failed'), (6, 'Registered'), (7, 'Accepted'), (8, 'Awaiting approval')"
        );
        $db->rawQuery(
            "INSERT INTO facility_details (facility_id, facility_name, facility_type) VALUES (7, 'Lab Seven', 2)"
        );
        $_SESSION = [];
    }

    /** The STS's copy of a sample, as the lab's last sync left it. */
    private static function stored(string $uniqueId, array $columns): void
    {
        LegacyAppHarness::db()->insert('form_vl', $columns + [
            'unique_id' => $uniqueId, 'remote_sample_code' => "R-$uniqueId", 'sample_code' => "L-$uniqueId",
            'lab_id' => self::LAB, 'facility_id' => 1, 'vlsm_instance_id' => 'lab-instance',
            'last_modified_datetime' => '2026-09-01 10:00:00', 'data_sync' => 1,
        ]);
    }

    /** The lab's copy of the same sample, sent in a results sync. */
    private static function send(string $uniqueId, array $columns): void
    {
        $record = $columns + [
            'unique_id' => $uniqueId, 'remote_sample_code' => "R-$uniqueId", 'sample_code' => "L-$uniqueId",
            'lab_id' => self::LAB, 'facility_id' => 1, 'vlsm_instance_id' => 'lab-instance',
        ];
        $ack = ContainerRegistry::get(ResultsService::class)
            ->receiveResults('vl', ['labId' => self::LAB, 'results' => [$record]]);
        self::assertSame(["L-$uniqueId"], $ack, 'the STS saved and acknowledged it');
        self::assertFalse(LegacyAppHarness::db()->isTransactionActive());
    }

    /** @return list<string> the kept runs of a sample, "label result tested-at", oldest first */
    private static function kept(string $uniqueId): array
    {
        return array_map(
            static fn(array $a): string => "{$a['superseded_by']} {$a['result']} {$a['sample_tested_datetime']}",
            LegacyAppHarness::db()->rawQuery(
                "SELECT a.superseded_by, a.result, a.sample_tested_datetime
                   FROM test_result_attempts a JOIN form_vl v ON v.vl_sample_id = a.record_id
                  WHERE a.form_table = 'form_vl' AND v.unique_id = ? ORDER BY a.attempt_number",
                [$uniqueId]
            )
        );
    }

    private const INVALID = [
        'result' => 'Invalid', 'result_status' => 5, 'sample_tested_datetime' => '2026-09-10 10:00:00',
    ];

    /** A result of the given value and status, tested at the given time. */
    private static function labRun(?string $result, int $status, ?string $testedAt): array
    {
        return ['result' => $result, 'result_status' => $status, 'sample_tested_datetime' => $testedAt];
    }

    #[RunInSeparateProcess]
    public function testARepeatRunOnTheLabKeepsTheFailedRunOnTheSts(): void
    {
        $this->boot();
        self::stored('u-1', self::INVALID);

        self::send('u-1', self::labRun('1250', 7, '2026-09-11 09:30:00'));

        self::assertSame(['retest Invalid 2026-09-10 10:00:00'], self::kept('u-1'));
        $row = LegacyAppHarness::db()->rawQueryOne("SELECT result FROM form_vl WHERE unique_id = 'u-1'");
        self::assertSame('1250', $row['result'], 'the repeat is the current result');
    }

    #[RunInSeparateProcess]
    public function testRetestOnTheLabKeepsTheFailedRunBeforeTheResultIsCleared(): void
    {
        $this->boot();
        self::stored('u-2', self::INVALID);

        // Retest on the lab clears the result and sends the sample back to received.
        self::send('u-2', self::labRun(null, 6, null));
        self::assertSame(['retest Invalid 2026-09-10 10:00:00'], self::kept('u-2'));
        // The repeat's result arrives later, on the cleared row: nothing more to keep.
        self::send('u-2', self::labRun('1250', 7, '2026-09-12 11:00:00'));
        self::assertSame(['retest Invalid 2026-09-10 10:00:00'], self::kept('u-2'));

        // The STS's own Repeated Tests now has the sample.
        $indicators = ContainerRegistry::get(LabPerformanceIndicatorsService::class);
        $rows = $indicators->getRepeatedTests(
            $indicators->resolveFilters(['testType' => 'vl', 'dateRange' => '01-Sep-2026 to 30-Sep-2026'])
        );
        self::assertSame(['L-u-2'], array_column($rows, 'sampleCode'));
        self::assertSame('valid_after_retest', $rows[0]['outcome']);
        self::assertSame(2, $rows[0]['runs']);
    }

    #[RunInSeparateProcess]
    public function testASecondInvalidRunIsKeptToo(): void
    {
        $this->boot();
        self::stored('u-3', self::INVALID);

        self::send('u-3', self::labRun('Error', 5, '2026-09-11 09:30:00'));
        self::send('u-3', self::labRun('1250', 7, '2026-09-12 09:30:00'));

        self::assertSame(
            ['retest Invalid 2026-09-10 10:00:00', 'retest Error 2026-09-11 09:30:00'],
            self::kept('u-3')
        );
    }

    /** Syncs that are not a repeat of a failed run keep nothing. */
    #[RunInSeparateProcess]
    public function testOtherSyncsKeepNothing(): void
    {
        $this->boot();
        // The same failed run, corrected on the lab: same tested minute.
        self::stored('n-1', self::INVALID);
        self::send('n-1', self::labRun('1250', 7, '2026-09-10 10:00:00'));
        // A valid result approved on the lab.
        self::stored('n-2', self::labRun('1250', 8, '2026-09-10 10:00:00'));
        self::send('n-2', self::labRun('1250', 7, '2026-09-10 10:00:00'));
        // A valid result replaced by another run: not a repeat of a failure.
        self::stored('n-3', self::labRun('1250', 7, '2026-09-10 10:00:00'));
        self::send('n-3', self::labRun('900', 7, '2026-09-11 10:00:00'));
        // A failed sample rejected on the lab: no repeat.
        self::stored('n-4', self::INVALID);
        self::send('n-4', ['result' => null, 'result_status' => 4, 'is_sample_rejected' => 'yes',
            'sample_tested_datetime' => null]);
        // A valid result cleared on the lab: not a repeat of a failure.
        self::stored('n-6', self::labRun('1250', 7, '2026-09-10 10:00:00'));
        self::send('n-6', self::labRun(null, 6, null));
        // The same failed result sent again.
        self::stored('n-5', self::INVALID);
        self::send('n-5', self::INVALID);

        $count = LegacyAppHarness::db()->rawQueryOne('SELECT COUNT(*) AS n FROM test_result_attempts');
        self::assertSame(0, (int) $count['n']);
    }

    #[RunInSeparateProcess]
    public function testAFailedResultNeverSeenBeforeIsSimplyAdded(): void
    {
        $this->boot();

        self::send('new-1', self::INVALID);

        self::assertSame([], self::kept('new-1'));
        $row = LegacyAppHarness::db()->rawQueryOne("SELECT result_status FROM form_vl WHERE unique_id = 'new-1'");
        self::assertSame('5', (string) $row['result_status']);
    }
}
