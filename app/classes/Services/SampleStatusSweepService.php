<?php

declare(strict_types=1);

namespace App\Services;

use Throwable;
use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;

use const SAMPLE_STATUS\EXPIRED;
use const SAMPLE_STATUS\ON_HOLD;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\TEST_FAILED;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\REORDERED_FOR_TESTING;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;

/**
 * The nightly status sweeps of bin/update-sample-status.php: lock settled
 * samples, mark failed VL results, and expire samples that waited too long.
 *
 * Each sweep reads its rows in primary-key order, one batch after the last id
 * of the batch before. The update moves a row out of the matching set, so an
 * offset would step over the rows that move up to take its place. A batch that
 * fails is logged and passed over, and the sweep goes on with the next one.
 */
final class SampleStatusSweepService
{
    public const BATCH_SIZE = 100;

    /** Days after the last change before a sample locks, when not configured. */
    public const LOCK_AFTER_DAYS = 14;

    /** The fewest days the settings form accepts for the lock. */
    public const LOCK_AFTER_DAYS_MIN = 7;

    /** Days before a sample with no result expires, when not configured. */
    public const EXPIRY_DAYS = 365;

    public function __construct(private readonly DatabaseService $db)
    {
    }

    /**
     * Locks Accepted and Rejected samples unchanged for $afterDays days.
     *
     * @param int $afterDays 0 or less means LOCK_AFTER_DAYS. A value below
     *                       LOCK_AFTER_DAYS_MIN is raised to it.
     * @return int the number of samples locked
     */
    public function lockSettled(
        string $table,
        string $primaryKey,
        int $afterDays,
        int $batchSize = self::BATCH_SIZE
    ): int {
        $afterDays = $afterDays <= 0 ? self::LOCK_AFTER_DAYS : max($afterDays, self::LOCK_AFTER_DAYS_MIN);

        return $this->sweep(
            $table,
            $primaryKey,
            static function (DatabaseService $db) use ($afterDays): void {
                $db->whereIn('result_status', [REJECTED, ACCEPTED]);
                $db->whereRaw("IFNULL(locked, 'no') = 'no'");
                $db->whereRaw('DATEDIFF(CURRENT_DATE, `last_modified_datetime`) > ?', [$afterDays]);
            },
            ['locked' => 'yes'],
            $batchSize
        );
    }

    /**
     * Marks a sample Failed when its result says it failed or errored, unless
     * it is Rejected or already Failed. The nightly job runs it for VL only.
     *
     * @return int the number of samples marked
     */
    public function markFailedResults(
        string $table,
        string $primaryKey,
        int $batchSize = self::BATCH_SIZE
    ): int {
        return $this->sweep(
            $table,
            $primaryKey,
            static function (DatabaseService $db): void {
                $db->whereNotIn('result_status', [REJECTED, TEST_FAILED]);
                $db->whereRaw(
                    "(result LIKE 'fail%' OR result = 'failed' OR result LIKE 'err%' OR result LIKE 'error')"
                );
            },
            static fn(): array => [
                'result_status' => TEST_FAILED,
                'data_sync' => 0,
                'last_modified_datetime' => DateUtility::getCurrentDateTime(),
            ],
            $batchSize
        );
    }

    /**
     * Expires and locks samples still waiting for a test $afterDays days after
     * collection. A sample with no collection date counts from the day its
     * request was created, the same date the indicators use.
     *
     * @param int $afterDays 0 or less means EXPIRY_DAYS
     * @return int the number of samples expired
     */
    public function expireWaiting(
        string $table,
        string $primaryKey,
        int $afterDays,
        int $batchSize = self::BATCH_SIZE
    ): int {
        $afterDays = $afterDays > 0 ? $afterDays : self::EXPIRY_DAYS;

        return $this->sweep(
            $table,
            $primaryKey,
            static function (DatabaseService $db) use ($afterDays): void {
                $db->whereIn(
                    'result_status',
                    [ON_HOLD, REORDERED_FOR_TESTING, RECEIVED_AT_CLINIC, RECEIVED_AT_TESTING_LAB]
                );
                $db->whereRaw(
                    'DATEDIFF(CURRENT_DATE, COALESCE(`sample_collection_date`, `request_created_datetime`)) > ?',
                    [$afterDays]
                );
            },
            ['result_status' => EXPIRED, 'locked' => 'yes'],
            $batchSize
        );
    }

    /**
     * Applies $changes to every row $conditions match, one batch at a time.
     *
     * @param callable(DatabaseService): void $conditions adds the WHERE conditions
     * @param array<string, mixed>|\Closure(): array<string, mixed> $changes the
     *        columns to set, or a function that returns them for each batch
     * @return int the number of rows in the batches that saved
     */
    private function sweep(
        string $table,
        string $primaryKey,
        callable $conditions,
        array|\Closure $changes,
        int $batchSize
    ): int {
        $done = 0;
        $lastId = 0;
        while (true) {
            $this->db->reset();
            $conditions($this->db);
            $this->db->whereRaw("`$primaryKey` > ?", [$lastId]);
            $this->db->orderBy($primaryKey, 'ASC');
            $rows = $this->db->get($table, $batchSize, $primaryKey) ?: [];
            $ids = array_map('intval', array_column($rows, $primaryKey));
            if ($ids === []) {
                return $done;
            }
            $lastId = max($ids);

            try {
                $this->db->beginTransaction();
                $this->db->reset();
                $this->db->whereIn($primaryKey, $ids);
                $this->db->update($table, $changes instanceof \Closure ? $changes() : $changes);
                $this->db->commitTransaction();
                $done += count($ids);
            } catch (Throwable $e) {
                $this->db->rollbackTransaction();
                LoggerUtility::logError("Status sweep of $table passed over a batch: " . $e->getMessage(), [
                    'ids' => [min($ids), $lastId],
                    'last_db_error' => $this->db->getLastError(),
                    'last_db_query' => $this->db->getLastQuery(),
                ]);
            }
        }
    }
}
