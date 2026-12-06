<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Registries\ContainerRegistry;
use App\Services\SampleStatusSweepService;
use PHPUnit\Framework\TestCase;
use Tests\Support\LegacyAppHarness;
use Tests\Support\TestRun;

use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\EXPIRED;
use const SAMPLE_STATUS\ON_HOLD;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\TEST_FAILED;

/**
 * The nightly status sweeps of bin/update-sample-status.php.
 *
 * Each sweep runs with a batch of two, so every matching row past the first
 * batch is reached only if the paging is right. The sweeps used to page with
 * an offset while their update moved rows out of the matching set, and so
 * stepped over about half of them each night.
 *
 * Set INTELIS_TEST_DB_HOST/_PORT/_USER/_PASS to run; skipped without them.
 */
final class SampleStatusSweepTest extends TestCase
{
    private const DATABASE = 'intelis_status_sweep_test';

    // form_vl's foreign keys need the tables they point at.
    private const TABLES = [
        's_vlsm_instance', 'system_config', 'global_config',
        'roles', 'user_details', 'facility_details', 'geographical_divisions',
        'batch_details', 'r_sample_status', 'r_funding_sources', 'r_implementation_partners',
        'form_vl', 'r_vl_sample_rejection_reasons', 'r_vl_sample_type', 'r_vl_test_reasons',
    ];

    private SampleStatusSweepService $sweeps;
    private int $seeded = 0;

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
        $db = LegacyAppHarness::boot(TestRun::database(self::DATABASE), self::TABLES);
        $db->insert('facility_details', [
            'facility_id' => 11, 'facility_name' => 'Riverside Clinic', 'facility_type' => 1, 'status' => 'active',
        ]);
        $statuses = [ACCEPTED, EXPIRED, ON_HOLD, RECEIVED_AT_CLINIC, RECEIVED_AT_TESTING_LAB, REJECTED, TEST_FAILED];
        foreach ($statuses as $id) {
            $db->insert('r_sample_status', ['status_id' => $id, 'status_name' => "Status $id", 'status' => 'active']);
        }
        $this->sweeps = ContainerRegistry::get(SampleStatusSweepService::class);
    }

    protected function tearDown(): void
    {
        if (self::booted()) {
            LegacyAppHarness::shutdown();
        }
    }

    public function testLockingReachesEverySettledSampleAndNoOther(): void
    {
        $settled = [];
        for ($i = 0; $i < 3; $i++) {
            $settled[] = $this->sample(['result_status' => ACCEPTED]);
            $settled[] = $this->sample(['result_status' => REJECTED]);
        }
        $recent = $this->sample(['result_status' => ACCEPTED, 'last_modified_datetime' => $this->daysAgo(2)]);
        $waiting = $this->sample(['result_status' => ON_HOLD, 'last_modified_datetime' => $this->daysAgo(30)]);
        // Already locked: not counted again.
        $this->sample(['result_status' => ACCEPTED, 'locked' => 'yes']);

        $locked = $this->sweeps->lockSettled('form_vl', 'vl_sample_id', 14, batchSize: 2);

        self::assertSame(6, $locked);
        foreach ($settled as $id) {
            self::assertSame('yes', $this->row($id)['locked'], "sample $id");
        }
        self::assertNotSame('yes', $this->row($recent)['locked']);
        self::assertNotSame('yes', $this->row($waiting)['locked']);
    }

    public function testTheLockWaitsAtLeastTheMinimumDaysAndFourteenWhenUnset(): void
    {
        $nineDays = $this->sample(['result_status' => ACCEPTED, 'last_modified_datetime' => $this->daysAgo(9)]);
        $fiveDays = $this->sample(['result_status' => ACCEPTED, 'last_modified_datetime' => $this->daysAgo(5)]);

        // 3 is below the minimum of 7, so the lock waits 7 days.
        $this->sweeps->lockSettled('form_vl', 'vl_sample_id', 3);
        self::assertSame('yes', $this->row($nineDays)['locked']);
        self::assertNotSame('yes', $this->row($fiveDays)['locked']);

        // Unset waits 14 days.
        $tenDays = $this->sample(['result_status' => ACCEPTED, 'last_modified_datetime' => $this->daysAgo(10)]);
        self::assertSame(0, $this->sweeps->lockSettled('form_vl', 'vl_sample_id', 0));
        self::assertNotSame('yes', $this->row($tenDays)['locked']);
    }

    public function testFailedResultsAreMarkedFailedAndResent(): void
    {
        $failed = [];
        foreach (['Failed', 'failed', 'fail', 'Error', 'error 42'] as $result) {
            $failed[] = $this->sample(['result_status' => ACCEPTED, 'result' => $result]);
        }
        $rejected = $this->sample(['result_status' => REJECTED, 'result' => 'Failed']);
        $resulted = $this->sample(['result_status' => ACCEPTED, 'result' => '1500']);

        self::assertSame(5, $this->sweeps->markFailedResults('form_vl', 'vl_sample_id', batchSize: 2));

        foreach ($failed as $id) {
            $row = $this->row($id);
            self::assertSame(TEST_FAILED, (int) $row['result_status'], "sample $id");
            self::assertSame(0, (int) $row['data_sync'], "sample $id is re-sent");
        }
        self::assertSame(REJECTED, (int) $this->row($rejected)['result_status']);
        $row = $this->row($resulted);
        self::assertSame(ACCEPTED, (int) $row['result_status']);
        self::assertSame(1, (int) $row['data_sync']);
    }

    public function testSamplesWaitingPastTheExpiryExpireAndLock(): void
    {
        $old = [
            $this->sample(['result_status' => ON_HOLD, 'sample_collection_date' => $this->daysAgo(400)]),
            $this->sample(['result_status' => RECEIVED_AT_CLINIC, 'sample_collection_date' => $this->daysAgo(400)]),
            $this->sample([
                'result_status' => RECEIVED_AT_TESTING_LAB,
                'sample_collection_date' => $this->daysAgo(400),
            ]),
            // No collection date: counted from when the request was created.
            $this->sample([
                'result_status' => RECEIVED_AT_CLINIC,
                'sample_collection_date' => null,
                'request_created_datetime' => $this->daysAgo(400),
            ]),
        ];
        $recent = $this->sample(['result_status' => ON_HOLD, 'sample_collection_date' => $this->daysAgo(30)]);
        $resulted = $this->sample(['result_status' => ACCEPTED, 'sample_collection_date' => $this->daysAgo(400)]);

        self::assertSame(4, $this->sweeps->expireWaiting('form_vl', 'vl_sample_id', 0, batchSize: 2));

        foreach ($old as $id) {
            $row = $this->row($id);
            self::assertSame(EXPIRED, (int) $row['result_status'], "sample $id");
            self::assertSame('yes', $row['locked'], "sample $id");
        }
        self::assertSame(ON_HOLD, (int) $this->row($recent)['result_status']);
        self::assertSame(ACCEPTED, (int) $this->row($resulted)['result_status']);
    }

    public function testABatchThatFailsIsPassedOverAndTheSweepGoesOn(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; $i++) {
            $ids[] = $this->sample(['result_status' => ACCEPTED, 'last_modified_datetime' => $this->daysAgo(30)]);
        }
        // Batches of two: [0, 1], [2, 3], [4]. The trigger fails the second.
        LegacyAppHarness::db()->mysqli()->query(
            'CREATE TRIGGER sweep_test_refuse BEFORE UPDATE ON form_vl FOR EACH ROW
             BEGIN
                 IF NEW.vl_sample_id = ' . $ids[2] . " THEN
                     SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused by the test';
                 END IF;
             END"
        );

        $locked = $this->sweeps->lockSettled('form_vl', 'vl_sample_id', 14, batchSize: 2);

        self::assertSame(3, $locked);
        self::assertSame(
            ['yes', 'yes', 'no', 'no', 'yes'],
            array_map(fn(int $id): string => (string) ($this->row($id)['locked'] ?? 'no'), $ids)
        );
    }

    private function daysAgo(int $days): string
    {
        return date('Y-m-d H:i:s', strtotime("-$days days"));
    }

    /** @param array<string, mixed> $columns */
    private function sample(array $columns): int
    {
        $this->seeded++;
        LegacyAppHarness::db()->insert('form_vl', $columns + [
            'unique_id' => 'uid-' . $this->seeded,
            'sample_code' => 'S-' . $this->seeded,
            'facility_id' => 11,
            'result_status' => ACCEPTED,
            'sample_collection_date' => $this->daysAgo(30),
            'request_created_datetime' => $this->daysAgo(30),
            'last_modified_datetime' => $this->daysAgo(30),
            'locked' => 'no',
            'data_sync' => 1,
        ]);
        return (int) LegacyAppHarness::db()->getInsertId();
    }

    /** @return array<string, mixed> */
    private function row(int $id): array
    {
        return LegacyAppHarness::db()->rawQueryOne('SELECT * FROM form_vl WHERE vl_sample_id = ?', [$id]);
    }
}
