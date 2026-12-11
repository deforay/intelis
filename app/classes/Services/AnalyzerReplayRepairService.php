<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;

/**
 * Puts back results that an analyzer replay overwrote.
 *
 * Before the replay guard in InterfacingService::importResult(), an analyzer run
 * offered a second time was written over the sample as new. Lab corrections went
 * back to the analyzer's reading, and approvals and print dates were wiped. Each
 * of those writes saved the row it replaced in test_result_attempts (superseded_by
 * 'interface'), so what the lab had is still on record.
 *
 * A sample is restored only when all of these hold:
 *   - its most recent saved attempt is that interface write, so nothing has
 *     replaced the result since;
 *   - the replay guard would have refused the write: an older run over a newer
 *     one, or the same run over a result a person had acted on. A real repeat
 *     or an analyzer correcting its own untouched run is left alone;
 *   - no one has worked on the sample since the write: not modified, entered by
 *     hand, printed or dispatched. A sample printed after the overwrite already
 *     went out with the replayed result, and a person has to decide what to do.
 *
 * Only the columns the analyzer write sets are restored, so request details the
 * STS sent since are kept. The restore is an ordinary audited update and sets
 * data_sync back to 0, so the corrected result reaches the STS on the next send.
 */
final class AnalyzerReplayRepairService
{
    /** Test types whose analyzer results go through InterfacingService::importResult(). */
    public const TEST_TYPES = ['vl', 'eid', 'hepatitis'];

    /** Every column an analyzer write sets, across the three test types. */
    private const RESTORED_COLUMNS = [
        'instrument_id', 'tested_by', 'sample_tested_datetime',
        'result_approved_by', 'result_approved_datetime', 'result_reviewed_by', 'result_reviewed_datetime',
        'result_status', 'manual_result_entry', 'result_printed_datetime', 'result_dispatched_datetime',
        'is_sample_rejected', 'reason_for_sample_rejection',
        'assay_name', 'instrument_model', 'instrument_serial', 'analyzer_run_id', 'analyzer_message',
        'analyzer_readings', 'lot_number', 'lot_expiration_date',
        // VL
        'result', 'result_value_log', 'result_value_absolute', 'result_value_absolute_decimal',
        'result_value_text', 'vl_result_category', 'vl_test_platform', 'import_machine_file_name', 'cv_number',
        // EID
        'eid_test_platform',
        // Hepatitis
        'hbv_vl_count', 'hcv_vl_count', 'hepatitis_test_platform',
    ];

    /**
     * How long after the attempt was saved the analyzer write can still be stamped.
     * Both are taken within one import of one row, so seconds apart in practice.
     */
    private const WRITE_WINDOW_SECONDS = 300;

    private const BATCH_SIZE = 500;

    public function __construct(private readonly DatabaseService $db)
    {
    }

    /**
     * @param bool $apply False reports what would change and writes nothing.
     * @return array{
     *     restored: array<string, int>,
     *     review: list<array{testType: string, sampleCode: string, why: string, before: string, now: string}>
     * }
     */
    public function repair(bool $apply): array
    {
        $report = ['restored' => [], 'review' => []];
        if (!$this->tableExists('test_result_attempts')) {
            return $report;
        }

        foreach (self::TEST_TYPES as $testType) {
            $table = TestsService::getTestTableName($testType);
            $primaryKey = TestsService::getPrimaryColumn($testType);
            if ($table === '' || $primaryKey === '' || !$this->tableExists($table)) {
                continue;
            }
            $report['restored'][$testType] = 0;

            $lastAttemptId = 0;
            while (true) {
                $attempts = $this->db->rawQuery(
                    "SELECT a.attempt_id, a.record_id, a.created_datetime, a.attempt_data
                       FROM test_result_attempts a
                      WHERE a.form_table = ?
                        AND a.superseded_by = 'interface'
                        AND a.attempt_id > ?
                        AND a.attempt_number = (
                            SELECT MAX(b.attempt_number) FROM test_result_attempts b
                             WHERE b.form_table = a.form_table AND b.record_id = a.record_id
                        )
                      ORDER BY a.attempt_id
                      LIMIT " . self::BATCH_SIZE,
                    [$table, $lastAttemptId]
                ) ?: [];
                if ($attempts === []) {
                    break;
                }

                $batchStart = $lastAttemptId;
                foreach ($attempts as $attempt) {
                    $lastAttemptId = max($lastAttemptId, (int) $attempt['attempt_id']);
                    $outcome = $this->repairOne($table, $primaryKey, $attempt, $apply);
                    if ($outcome === true) {
                        $report['restored'][$testType]++;
                    } elseif (is_array($outcome)) {
                        $report['review'][] = ['testType' => $testType] + $outcome;
                    }
                }
                // Paging moves forward by attempt id. A batch that does not would read
                // the same rows for ever on a lab server, so stop instead.
                if ($lastAttemptId <= $batchStart) {
                    break;
                }
            }
        }

        return $report;
    }

    /**
     * @param array<string, mixed> $attempt
     * @return bool|array{sampleCode: string, why: string, before: string, now: string}
     *         true restored, false nothing to do, an array when a person has to decide
     */
    private function repairOne(string $table, string $primaryKey, array $attempt, bool $apply): bool|array
    {
        $snapshot = JsonUtility::decodeJson((string) $attempt['attempt_data'], true);
        $before = is_array($snapshot) ? ($snapshot['row'] ?? null) : null;
        if (!is_array($before)) {
            return false;
        }

        $now = $this->db->rawQueryOne(
            "SELECT * FROM `$table` WHERE `$primaryKey` = ?",
            [(int) $attempt['record_id']]
        );
        if (!is_array($now)) {
            return false;
        }

        $columns = array_values(array_filter(
            self::RESTORED_COLUMNS,
            static fn(string $column): bool => array_key_exists($column, $before) && array_key_exists($column, $now)
        ));
        $changes = [];
        foreach ($columns as $column) {
            if ((string) ($before[$column] ?? '') !== (string) ($now[$column] ?? '')) {
                $changes[$column] = $before[$column];
            }
        }
        if ($changes === []) {
            return false;
        }

        // The current row stands for what the analyzer wrote. Would the guard have refused it?
        if (InterfacingService::reasonToKeepRecordedResult($before, $now) === null) {
            return false;
        }

        $touched = $this->touchedSinceWrite($now, (string) $attempt['created_datetime']);
        if ($touched !== null) {
            return [
                'sampleCode' => (string) ($now['sample_code'] ?? $attempt['record_id']),
                'why' => $touched,
                'before' => self::resultOf($before),
                'now' => self::resultOf($now),
            ];
        }

        if (!$apply) {
            return true;
        }

        $changes['data_sync'] = 0;
        $changes['last_modified_datetime'] = DateUtility::getCurrentDateTime();
        $this->db->where($primaryKey, (int) $attempt['record_id']);
        return $this->db->update($table, $changes) === true;
    }

    /**
     * Why the sample may have been worked on since the analyzer write, or null.
     *
     * @param array<string, mixed> $now
     */
    private function touchedSinceWrite(array $now, string $writtenAt): ?string
    {
        if (self::hasDate($now['result_printed_datetime'] ?? null)) {
            return 'printed after the overwrite';
        }
        if (self::hasDate($now['result_dispatched_datetime'] ?? null)) {
            return 'dispatched after the overwrite';
        }
        if (strtolower(trim((string) ($now['manual_result_entry'] ?? ''))) === 'yes') {
            return 'result entered by hand after the overwrite';
        }
        $written = strtotime($writtenAt);
        $modified = strtotime((string) ($now['last_modified_datetime'] ?? ''));
        if ($written === false || ($modified !== false && $modified > $written + self::WRITE_WINDOW_SECONDS)) {
            return 'changed after the overwrite';
        }
        return null;
    }

    /** @param array<string, mixed> $row */
    private static function resultOf(array $row): string
    {
        foreach (['result', 'hbv_vl_count', 'hcv_vl_count'] as $column) {
            if (trim((string) ($row[$column] ?? '')) !== '') {
                return (string) $row[$column];
            }
        }
        return '';
    }

    private static function hasDate(mixed $value): bool
    {
        $value = trim((string) $value);
        return $value !== '' && !str_starts_with($value, '0000-00-00');
    }

    private function tableExists(string $table): bool
    {
        return (bool) $this->db->rawQueryOne(
            'SELECT 1 AS present FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',
            [$table]
        );
    }
}
