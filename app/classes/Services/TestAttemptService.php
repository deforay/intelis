<?php

namespace App\Services;

use Throwable;
use App\Utilities\DateUtility;
use App\Registries\ContainerRegistry;

/**
 * Retains superseded test results so a failure survives the re-test that replaces it.
 *
 * Every form_* table holds exactly one result, so re-testing a failed sample -- routine
 * practice, since labs draw more specimen than a single run needs -- overwrites the
 * failure and loses it. This is the single point where the outgoing result is preserved,
 * and every path that can replace a result calls it BEFORE writing.
 *
 * One row per completed testing attempt. attempt_number is the re-test signal; there is
 * deliberately no is_retest flag, because sample_reordered already means something
 * different -- that a fresh specimen was requested as corrective action, which produces a
 * NEW request row rather than a second attempt on this one. Keeping the two apart is what
 * lets reporting distinguish a sample re-tested in-house from one abandoned for a new draw.
 *
 * Per-module details (result column, platform column, child result table, columns cleared
 * on retest) come from TestsService, so adding a module means editing one map.
 *
 * @see sys/migrations/5.6.2.sql for the table and the rationale behind it.
 */
final class TestAttemptService
{
    /** Why the archived attempt stopped being the live result. */
    public const BY_RETEST       = 'retest';
    public const BY_RESULT_EDIT  = 'result-edit';
    public const BY_IMPORT       = 'import';
    public const BY_INTERFACE    = 'interface';
    public const BY_API          = 'api';
    public const BY_BULK_STATUS  = 'bulk-status';

    public function __construct(private ?DatabaseService $db = null)
    {
        $this->db ??= ContainerRegistry::get(DatabaseService::class);
    }

    /**
     * Read sample ids out of a retest request.
     *
     * The Failed Results grid posts either a single base64-encoded id, or a raw array under
     * bulkIds. Every module previously interpolated those straight into
     * "... IN (" . implode(",", $_POST[...]) . ")", so the bulk path took unvalidated input
     * into SQL. Casting to int here means the value can only ever be a number, and the
     * check lives in one place rather than seven.
     *
     * @return int[]
     */
    public static function sampleIdsFromRequest(array $post, string $field): array
    {
        $sampleAccess = ContainerRegistry::get(SampleAccessService::class);
        $raw = (!empty($post['bulkIds']) && isset($post[$field]) && is_array($post[$field]))
            ? $post[$field]
            : [$sampleAccess->decode($post[$field] ?? '')];

        return self::positiveIds($raw);
    }

    /**
     * Preserve the current result of one or more samples before it is replaced.
     *
     * Call this BEFORE the update that overwrites the result, inside the same transaction,
     * so an archive and its overwrite either both land or neither does.
     *
     * Archiving is skipped for a sample with nothing worth keeping -- no result and no
     * failed/rejected status -- so ordinary first-time result entry adds no rows.
     *
     * A failed run is also filed as a re-test when the result replacing it comes from a
     * run tested at another time. See isRetestOfFailedRun().
     *
     * @param string    $testType     Key from TestsService::getTestTypes().
     * @param int|int[] $recordIds    form_* primary key(s).
     * @param string    $supersededBy One of the BY_* constants.
     * @param string|null $reason     Operator-supplied reason, where the path collects one.
     * @param string|null $incomingTestedAt Tested date and time of the result about to be
     *                                written, where the path knows it.
     * @return int Number of attempts archived.
     */
    public function archive(
        string $testType,
        int|array $recordIds,
        string $supersededBy = self::BY_RETEST,
        ?string $reason = null,
        ?string $incomingTestedAt = null
    ): int {
        $testType = trim($testType);
        $ids = self::positiveIds((array) $recordIds);

        if ($ids === []) {
            return 0;
        }

        $module = TestsService::getTestTypes()[$testType] ?? null;
        if (empty($module['tableName']) || empty($module['primaryKey'])) {
            return 0;
        }

        $table = $module['tableName'];
        $primaryKey = $module['primaryKey'];
        $resultColumn = $module['resultColumn'] ?? 'result';
        $platformColumn = $module['testPlatformColumn'] ?? null;
        $child = TestsService::getChildResultTable($testType);

        $archived = 0;

        try {
            $placeholders = implode(',', array_fill(0, \count($ids), '?'));
            $rows = $this->db->rawQuery(
                "SELECT * FROM `$table` WHERE `$primaryKey` IN ($placeholders)",
                $ids
            ) ?: [];

            foreach ($rows as $row) {
                $recordId = (int) ($row[$primaryKey] ?? 0);
                if ($recordId <= 0 || !$this->isWorthArchiving($row, $resultColumn)) {
                    continue;
                }

                $childRows = $this->fetchChildRows($child, $recordId);
                $label = self::isRetestOfFailedRun($row, $incomingTestedAt) ? self::BY_RETEST : $supersededBy;

                if ($this->insertAttempt($testType, $table, $recordId, $row, $childRows, $resultColumn, $platformColumn, $label, $reason)) {
                    $archived++;
                }
            }
        } catch (Throwable $e) {
            // Never let archiving block the clinical workflow: a lab must still be able to
            // re-test. Losing an archive is logged rather than thrown, because refusing the
            // re-test would be the worse failure.
            error_log('TestAttemptService::archive failed for ' . $testType . ': ' . $e->getMessage());
            return $archived;
        }

        return $archived;
    }

    /**
     * Send failed samples back for re-testing: retain the failing attempt, then clear the
     * result so the sample re-enters the testing queue.
     *
     * This lived as seven near-identical copies of failed-results-retest.php, which is how
     * TB and Hepatitis came to file their history under test_type 'vl' and how each module
     * drifted on which columns it cleared.
     *
     * Ordering is the point of this method: the archive happens BEFORE the wipe and before
     * any child rows are deleted, all in one transaction. The previous code wiped first and
     * archived afterwards with no transaction, so a failure in between destroyed the result
     * and recorded nothing in its place.
     *
     * @param int[]  $sampleIds form_* primary keys.
     * @param int    $status    Status to return the samples to.
     * @param string $labScope  Unaliased lab predicate from CommonService::labScopeWhere('');
     *                          ids outside it are dropped, so one lab cannot reset another's.
     * @return int Rows reset.
     */
    public function resetForRetest(string $testType, array $sampleIds, int $status, string $labScope = ''): int
    {
        $ids = self::positiveIds($sampleIds);
        $module = TestsService::getTestTypes()[$testType] ?? null;

        if ($ids === [] || empty($module['tableName']) || empty($module['clearOnRetest'])) {
            return 0;
        }

        if (trim($labScope) !== '') {
            $rows = $this->db->rawQuery(
                "SELECT {$module['primaryKey']} AS id FROM {$module['tableName']}
                    WHERE {$module['primaryKey']} IN (" . implode(',', $ids) . ") AND $labScope"
            );
            $ids = array_map(static fn(array $row): int => (int) $row['id'], $rows);
            if ($ids === []) {
                return 0;
            }
        }

        $this->db->beginTransaction();

        try {
            $this->archive($testType, $ids, self::BY_RETEST);

            $child = TestsService::getChildResultTable($testType);
            if ($child !== null && TestsService::deletesChildOnRetest($testType)) {
                $this->db->whereIn($child['key'], $ids);
                $this->db->delete($child['table']);
            }

            $clear = array_fill_keys(TestsService::getColumnsClearedOnRetest($testType), null);
            $clear['result_status'] = $status;
            // Cleared on the lab only unless it is sent: the STS would keep the
            // failed result, and the next pull would bring it back.
            $clear['data_sync'] = 0;
            $clear['last_modified_datetime'] = DateUtility::getCurrentDateTime();

            $this->db->whereIn($module['primaryKey'], $ids);
            $this->db->update($module['tableName'], $clear);

            $this->db->commitTransaction();
        } catch (Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }
        // The samples left the failed list, so the lists count again.
        $this->db->forgetCachedCounts();

        return \count($ids);
    }

    /**
     * Whether a failed run being replaced was tested again, rather than corrected.
     *
     * Labs often keep enough specimen to repeat an invalid run without pressing Retest:
     * the invalid result arrives from the analyzer or a result file, and the repeat run's
     * result later arrives over it. Filed under the path that brought it in, that failure
     * was invisible to every re-test figure, so the sample read as valid first time.
     *
     * The tested time tells the two cases apart. A different time means another run on
     * the analyzer. The same time means the same run, re-sent or corrected, which is not
     * a second test. Minutes only, because the result forms carry no seconds while an
     * analyzer does. No time on either side means it cannot be told, so it is not counted.
     */
    public static function isRetestOfFailedRun(array $row, ?string $incomingTestedAt): bool
    {
        if ((int) ($row['result_status'] ?? 0) !== \SAMPLE_STATUS\TEST_FAILED) {
            return false;
        }

        $before = DateUtility::isoDateFormat($row['sample_tested_datetime'] ?? null, true);
        $after = DateUtility::isoDateFormat($incomingTestedAt, true);

        return $before !== null && $after !== null && substr($before, 0, 16) !== substr($after, 0, 16);
    }

    /**
     * On the STS, keep a failed run that a lab's synced result is about to replace.
     *
     * The lab's LIS keeps its own failed runs, but those never reach the STS, and the
     * STS overwrote its copy of the sample when the repeat's result arrived. A program
     * looking at the STS then saw no re-test at all. Two arrivals replace a failed run
     * with a repeat:
     *
     * - a result tested at another time (isRetestOfFailedRun), from an analyzer, a
     *   result file or the result form on the lab
     * - the sample sent back with Retest on the lab: no result, back to received. The
     *   failed run is kept now, or the repeat's result later lands on an empty row and
     *   the failure is lost.
     *
     * Every other sync keeps nothing, so approvals, prints and re-sends add no rows.
     * Call it inside the transaction that writes the incoming row, before the write.
     *
     * @param array<string, mixed> $incoming the row as the lab sent it
     * @return bool whether a failed run was kept
     */
    public function keepFailedRunReplacedBySync(string $testType, int $recordId, array $incoming): bool
    {
        $module = TestsService::getTestTypes()[$testType] ?? null;
        if ($recordId <= 0 || empty($module['tableName']) || empty($module['primaryKey'])) {
            return false;
        }
        $resultColumn = $module['resultColumn'] ?? 'result';

        $stored = $this->db->rawQueryOne(
            "SELECT result_status, sample_tested_datetime FROM `{$module['tableName']}`
              WHERE `{$module['primaryKey']}` = ?",
            [$recordId]
        );
        if (empty($stored) || (int) ($stored['result_status'] ?? 0) !== \SAMPLE_STATUS\TEST_FAILED) {
            return false;
        }

        $sentBackForRetest = trim((string) ($incoming[$resultColumn] ?? '')) === ''
            && \in_array(
                (int) ($incoming['result_status'] ?? 0),
                [\SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB, \SAMPLE_STATUS\RECEIVED_AT_CLINIC],
                true
            );
        if (!$sentBackForRetest && !self::isRetestOfFailedRun($stored, $incoming['sample_tested_datetime'] ?? null)) {
            return false;
        }

        return $this->archive($testType, $recordId, self::BY_RETEST) > 0;
    }

    /**
     * A row is worth archiving when it carries a result, or when its status records a
     * failure or rejection. The status check matters on its own: a rejected sample has its
     * result NULLed at save time, so status is the only remaining evidence it was handled.
     */
    private function isWorthArchiving(array $row, string $resultColumn): bool
    {
        if (trim((string) ($row[$resultColumn] ?? '')) !== '') {
            return true;
        }

        $status = (int) ($row['result_status'] ?? 0);
        return $status === \SAMPLE_STATUS\TEST_FAILED || $status === \SAMPLE_STATUS\REJECTED;
    }

    /**
     * Child result rows (tb_tests, covid19_tests, generic_test_results) are captured into
     * the snapshot because the TB and Covid-19 re-test paths DELETE them outright and
     * neither table carries audit triggers -- without this they are unrecoverable.
     *
     * @param array{table: string, key: string}|null $child
     */
    private function fetchChildRows(?array $child, int $recordId): array
    {
        if ($child === null) {
            return [];
        }

        return $this->db->rawQuery(
            "SELECT * FROM `{$child['table']}` WHERE `{$child['key']}` = ?",
            [$recordId]
        ) ?: [];
    }

    private function insertAttempt(
        string $testType,
        string $table,
        int $recordId,
        array $row,
        array $childRows,
        string $resultColumn,
        ?string $platformColumn,
        string $supersededBy,
        ?string $reason
    ): bool {
        $status = isset($row['result_status']) && $row['result_status'] !== ''
            ? (int) $row['result_status']
            : null;

        $snapshot = ['row' => $row];
        if ($childRows !== []) {
            $snapshot['childResults'] = $childRows;
        }

        // Migration 5.6.2 levelled reason_for_failure, instrument_id, lot_number and
        // lot_expiration_date across all seven modules, so the shape is uniform. Reads stay
        // null-tolerant so a column missing mid-upgrade archives as null rather than throwing.
        $data = [
            'test_type'              => $testType,
            'form_table'             => $table,
            'record_id'              => $recordId,
            'attempt_number'         => $this->nextAttemptNumber($table, $recordId),
            'superseded_by'          => $supersededBy,

            'lab_id'                 => $this->intOrNull($row['lab_id'] ?? null),
            'facility_id'            => $this->intOrNull($row['facility_id'] ?? null),
            'sample_code'            => $row['sample_code'] ?? null,
            'remote_sample_code'     => $row['remote_sample_code'] ?? null,
            'batch_id'               => $row['sample_batch_id'] ?? null,

            'result'                 => $row[$resultColumn] ?? null,
            'result_status'          => $status,
            'result_failed'          => $status === \SAMPLE_STATUS\TEST_FAILED ? 1 : 0,
            'result_rejected'        => ($status === \SAMPLE_STATUS\REJECTED
                                          || ((string) ($row['is_sample_rejected'] ?? '')) === 'yes') ? 1 : 0,
            'reason_for_failure'     => $row['reason_for_failure'] ?? null,

            'sample_tested_datetime' => $row['sample_tested_datetime'] ?? null,
            'tested_by'              => $row['tested_by'] ?? null,
            'test_platform'          => $platformColumn !== null ? ($row[$platformColumn] ?? null) : null,
            'instrument_id'          => $row['instrument_id'] ?? null,
            'lot_number'             => $row['lot_number'] ?? null,
            'lot_expiration_date'    => $row['lot_expiration_date'] ?? null,

            'sample_reordered'       => $row['sample_reordered'] ?? null,

            'attempt_data'           => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'change_reason'          => ($reason !== null && trim($reason) !== '') ? trim($reason) : null,

            'created_datetime'       => DateUtility::getCurrentDateTime(),
            'created_by'             => $_SESSION['userId'] ?? null,
        ];

        return (bool) $this->db->insert('test_result_attempts', $data);
    }

    /**
     * Attempts are numbered per record. The unique key on
     * (form_table, record_id, attempt_number) means a duplicate archive in the same request
     * is rejected by the database rather than silently doubling the count.
     */
    private function nextAttemptNumber(string $table, int $recordId): int
    {
        $row = $this->db->rawQueryOne(
            "SELECT COALESCE(MAX(`attempt_number`), 0) + 1 AS `next`
               FROM `test_result_attempts`
              WHERE `form_table` = ? AND `record_id` = ?",
            [$table, $recordId]
        );

        return (int) ($row['next'] ?? 1);
    }

    /** @return int[] */
    private static function positiveIds(array $values): array
    {
        return array_values(array_unique(array_filter(
            array_map('intval', $values),
            static fn($id) => $id > 0
        )));
    }

    private function intOrNull($value): ?int
    {
        return ($value === null || $value === '') ? null : (int) $value;
    }

    /**
     * The runs of a sample, oldest first, for the Run history box on its Enter Result page.
     *
     * @param array<string, mixed> $sample The sample's form row, as the page loaded it.
     * @return list<array{testedAt: ?string, result: string, failed: bool, current: bool}>
     */
    public function getRunHistory(string $testType, array $sample): array
    {
        $module = TestsService::getTestTypes()[$testType] ?? null;
        if (empty($module['primaryKey'])) {
            return [];
        }

        return self::runsOf(
            $this->getAttemptsForSample($testType, (int) ($sample[$module['primaryKey']] ?? 0)),
            $sample,
            $module['resultColumn'] ?? 'result'
        );
    }

    /**
     * The runs among a sample's kept attempts and its current row.
     *
     * Runs are told apart by their tested time to the minute, the rule that files a
     * repeat (isRetestOfFailedRun). A kept copy with the same time as the result after it
     * was corrected or re-sent, so only what that run came to is shown. A kept copy with
     * no tested time is a run only when it was filed as a re-test. A bulk status change
     * only rejected the sample, so it is not a run.
     *
     * The current row closes the list. When it has no result yet and is not failed, the
     * sample was sent back for a repeat that has not run, shown as a run with no result.
     *
     * @param list<array<string, mixed>> $attempts oldest first
     * @param array<string, mixed> $current
     * @return list<array{testedAt: ?string, result: string, failed: bool, current: bool}>
     */
    public static function runsOf(array $attempts, array $current, string $resultColumn): array
    {
        $minute = static function (mixed $value): ?string {
            $iso = DateUtility::isoDateFormat($value, true);
            return $iso === null ? null : substr($iso, 0, 16);
        };

        $attempts = array_values(array_filter(
            $attempts,
            static fn(array $attempt): bool => ($attempt['superseded_by'] ?? '') !== self::BY_BULK_STATUS
        ));
        $currentResult = trim((string) ($current[$resultColumn] ?? ''));
        $sequence = array_map(static fn(array $attempt): array => [
            'testedAt' => $minute($attempt['sample_tested_datetime'] ?? null),
            'result' => trim((string) ($attempt['result'] ?? '')),
            'failed' => (int) ($attempt['result_failed'] ?? 0) === 1,
            'current' => false,
            'retest' => ($attempt['superseded_by'] ?? '') === self::BY_RETEST,
        ], $attempts);
        $sequence[] = [
            'testedAt' => $currentResult === '' && (int) ($current['result_status'] ?? 0) !== \SAMPLE_STATUS\TEST_FAILED
                ? null
                : $minute($current['sample_tested_datetime'] ?? null),
            'result' => $currentResult,
            'failed' => (int) ($current['result_status'] ?? 0) === \SAMPLE_STATUS\TEST_FAILED,
            'current' => true,
            'retest' => true,
        ];

        $runs = [];
        $last = \count($sequence) - 1;
        foreach ($sequence as $i => $run) {
            if ($i < $last) {
                $next = $sequence[$i + 1];
                $sameRun = $run['testedAt'] !== null && $run['testedAt'] === $next['testedAt'];
                if ($sameRun || ($run['testedAt'] === null && !$run['retest'])) {
                    continue;
                }
            }
            unset($run['retest']);
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * Attempts previously recorded for a sample, oldest first. Used by the Run history
     * box on the Enter Result pages.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getAttemptsForSample(string $testType, int $recordId): array
    {
        $module = TestsService::getTestTypes()[$testType] ?? null;
        if (empty($module['tableName']) || $recordId <= 0) {
            return [];
        }

        return $this->db->rawQuery(
            "SELECT * FROM `test_result_attempts`
              WHERE `form_table` = ? AND `record_id` = ?
           ORDER BY `attempt_number` ASC",
            [$module['tableName'], $recordId]
        ) ?: [];
    }
}
