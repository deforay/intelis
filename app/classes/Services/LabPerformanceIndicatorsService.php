<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\SystemException;
use App\Utilities\DateUtility;
use App\Utilities\TurnaroundTimeUtility;
use App\Utilities\SampleCountUtility;
use App\Utilities\SampleRejectionUtility;

/**
 * Query layer for the Lab Performance Indicators report.
 *
 * Works on whichever test module the caller selects; table and column names
 * come from the TestsService registry, never from request input, so a raw
 * request value can never reach a table or column position. Lab scoping is
 * applied inside every query because the report endpoints are reachable
 * directly (AJAX requests bypass the access control layer).
 *
 * Every indicator is measured on the date that belongs to the event it counts,
 * and the selected date range is applied to that date. Samples registered uses
 * the registration date, samples tested uses the test date, rejections use the
 * registration date of the sample rejected. A sample registered in November is
 * therefore counted in November no matter when it was tested, and a test run in
 * November is counted in November no matter when its sample arrived. Nothing on
 * this report silently re-buckets a figure onto a different date.
 */
final class LabPerformanceIndicatorsService
{
    public const GROUPINGS = ['monthly', 'quarterly', 'yearly'];

    /** What the analyzer reported about a run, carried by the instrument breakdown (5.7.85). */
    private const RUN_DETAIL_COLUMNS = ['instrument_model', 'instrument_serial', 'analyzer_run_id', 'analyzer_message'];

    /** Modules whose form table records the assay (assay_name, 5.7.82). */
    public const ASSAY_TEST_KEYS = ['vl', 'eid'];

    /**
     * How a result reached the system. A row is classified by the first rule
     * that matches, so a result imported and later corrected by hand counts as
     * manual -- the markers describe its final state:
     *   manual      manual_result_entry = 'yes'
     *   interface   import_machine_file_name = 'interface' (set by InterfacingService)
     *   file-import any other non-empty import_machine_file_name
     * Rows that match none stay 'unclassified': results recorded before these
     * markers existed. Real installs carry a lot of them (~29% on one large
     * instance), so they are reported as their own bucket rather than being
     * silently folded into any of the above.
     */
    private const ENTRY_MANUAL = "t.manual_result_entry = 'yes'";
    private const ENTRY_INTERFACE = "COALESCE(t.manual_result_entry, 'no') != 'yes' AND t.import_machine_file_name = 'interface'";
    private const ENTRY_FILE_IMPORT = "COALESCE(t.manual_result_entry, 'no') != 'yes' AND COALESCE(t.import_machine_file_name, '') NOT IN ('', 'interface')";

    /**
     * reason_for_sample_rejection is an int FK on most modules but a
     * varchar on these two, sometimes holding free text instead of an id.
     */
    private const TEXT_REJECTION_REASON_MODULES = ['covid19', 'hepatitis'];

    /** The date a sample entered the system, falling back for older rows. */
    private const REGISTERED_ON = "COALESCE(t.sample_collection_date, t.request_created_datetime)";

    /** The date a test was performed on the sample. */
    private const TESTED_ON = "t.sample_tested_datetime";

    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $general
    ) {
    }

    /**
     * Normalizes raw request input into the filter set every query method
     * takes. Throws if the test type is not in the registry.
     *
     * @return array{testKey: string, grouping: string, startDate: string,
     *               endDate: string, labId: int, genericTestTypeId: int}
     */
    public function resolveFilters(array $input): array
    {
        // 'all' drives the cross-test overview; every other value must be a
        // registry key so it can never reach a query as a table name.
        $testKey = strtolower(trim((string) ($input['testType'] ?? '')));
        if ($testKey !== 'all' && !isset(TestsService::getTestTypes()[$testKey])) {
            throw new SystemException('Invalid test type for the indicators report');
        }

        $grouping = (string) ($input['grouping'] ?? '');
        if (!in_array($grouping, self::GROUPINGS, true)) {
            $grouping = 'monthly';
        }

        [$startDate, $endDate] = DateUtility::convertDateRange((string) ($input['dateRange'] ?? ''));

        return [
            'testKey' => $testKey,
            'grouping' => $grouping,
            'startDate' => $startDate,
            'endDate' => $endDate,
            'labId' => (int) ($input['labId'] ?? 0),
            'genericTestTypeId' => (int) ($input['genericTestTypeId'] ?? 0),
        ];
    }

    /** Test module keys the all-tests overview iterates. */
    public function overviewTestKeys(): array
    {
        // recency is an alias onto form_vl; including it would count VL twice
        return array_values(array_diff(TestsService::getActiveTests(), ['recency']));
    }

    /**
     * Registered and rejected are bucketed on the registration date; tested,
     * resulted and the entry-mode split on the test date. A period row is the
     * union of both, so "March" shows the samples registered in March next to
     * the tests run in March, each on its own footing.
     */
    public function getVolume(array $f): array
    {
        $table = TestsService::getTestTableName($f['testKey']);
        $resulted = $this->resultedPredicate($f['testKey']);
        $labName = "COALESCE(f.facility_name, '" . $this->db->escape(_translate('Not assigned to a lab')) . "')";
        $join = "LEFT JOIN facility_details AS f ON f.facility_id = t.lab_id";

        $registeredRows = $this->db->rawQuery(
            "SELECT " . $this->periodExpr($f, self::REGISTERED_ON) . " AS period,
                    $labName AS lab_name,
                    COUNT(*) AS registered
               FROM $table AS t $join
              " . $this->buildWhere($f, dateClause: $this->registeredInRange($f)) . "
              GROUP BY period, lab_name"
        ) ?: [];

        $testedRows = $this->db->rawQuery(
            "SELECT " . $this->periodExpr($f, self::TESTED_ON) . " AS period,
                    $labName AS lab_name,
                    COUNT(*) AS sample_tested,
                    SUM($resulted) AS resulted,
                    SUM(NOT ($resulted)) AS tested_pending,
                    SUM(($resulted) AND (" . self::ENTRY_MANUAL . ")) AS manual_entry,
                    SUM(($resulted) AND (" . self::ENTRY_INTERFACE . ")) AS interfaced,
                    SUM(($resulted) AND (" . self::ENTRY_FILE_IMPORT . ")) AS file_imported
               FROM $table AS t $join
              " . $this->buildWhere($f, dateClause: $this->testedInRange($f)) . "
              GROUP BY period, lab_name"
        ) ?: [];

        $merged = [];
        $blank = [
            'registered' => 0, 'sampleTested' => 0, 'resulted' => 0, 'testedPending' => 0,
            'manual' => 0, 'interface' => 0, 'fileImport' => 0,
        ];
        foreach ($registeredRows as $row) {
            $key = $row['period'] . '|' . $row['lab_name'];
            $merged[$key] = array_merge(
                ['period' => (string) $row['period'], 'lab' => (string) $row['lab_name']],
                $blank,
                ['registered' => (int) $row['registered']]
            );
        }
        foreach ($testedRows as $row) {
            $key = $row['period'] . '|' . $row['lab_name'];
            $merged[$key] ??= array_merge(
                ['period' => (string) $row['period'], 'lab' => (string) $row['lab_name']],
                $blank
            );
            $merged[$key]['sampleTested'] = (int) $row['sample_tested'];
            $merged[$key]['resulted'] = (int) $row['resulted'];
            $merged[$key]['testedPending'] = (int) $row['tested_pending'];
            $merged[$key]['manual'] = (int) $row['manual_entry'];
            $merged[$key]['interface'] = (int) $row['interfaced'];
            $merged[$key]['fileImport'] = (int) $row['file_imported'];
        }

        $rows = array_values($merged);
        foreach ($rows as &$row) {
            $classified = $row['manual'] + $row['interface'] + $row['fileImport'];
            $row['unclassified'] = max(0, $row['resulted'] - $classified);
        }
        unset($row);

        usort($rows, static fn(array $a, array $b): int => [$a['period'], $a['lab']] <=> [$b['period'], $b['lab']]);
        return $rows;
    }

    /**
     * Failures are a property of tests, so this counts tests run in range -- including the
     * ones that were re-tested afterwards, which the live row no longer remembers.
     *
     * `retested` is the count of those earlier attempts. It is reported alongside rather
     * than folded away, because "how often do we have to run a sample twice" is the
     * operational question a failure rate is usually a proxy for.
     */
    public function getFailure(array $f): array
    {
        $events = $this->testEventsFrom($f['testKey']);
        $period = $this->periodExpr($f, self::TESTED_ON);
        $where = $this->buildWhere($f, dateClause: $this->testedInRange($f));

        // Denominator = every test with an outcome: a usable result or a
        // recorded test failure. A test still awaiting approval has not
        // resolved either way, so it stays out of the rate.
        $sql = "SELECT $period AS period,
                       COALESCE(f.facility_name, '" . $this->db->escape(_translate('Not assigned to a lab')) . "') AS lab_name,
                       SUM(t.is_resulted OR t.is_failed) AS tested,
                       SUM(t.is_failed) AS failed,
                       SUM(t.is_retest) AS retested
                  FROM $events
                  LEFT JOIN facility_details AS f ON f.facility_id = t.lab_id
                 $where
                 GROUP BY period, lab_name
                 ORDER BY period ASC, lab_name ASC";

        $rows = [];
        foreach ($this->db->rawQuery($sql) ?: [] as $row) {
            $tested = (int) $row['tested'];
            $failed = (int) $row['failed'];
            $rows[] = [
                'period' => (string) $row['period'],
                'lab' => (string) $row['lab_name'],
                'tested' => $tested,
                'failed' => $failed,
                'failureRate' => $tested > 0 ? round($failed * 100 / $tested, 2) : null,
                'retested' => (int) $row['retested'],
                'retestRate' => $tested > 0 ? round((int) $row['retested'] * 100 / $tested, 2) : null,
            ];
        }
        return $rows;
    }

    /**
     * Tests by lab, instrument and assay, counted over the same events as the failure
     * rate: a run with a usable result or a recorded failure, plus each earlier failed
     * run a re-test replaced. Programs use it to account for reagents by platform, so a
     * failed run counts as a test used.
     *
     * The instrument is the one the result came from (instrument_id). Older file
     * imports stored the machine configuration there instead, and results entered by
     * hand may carry only the platform name, so those take the result file format of
     * an instrument with that name, the test's own lab first, then one not tied to a
     * lab. The lookup reads a single row, so two instruments sharing a name can
     * neither count a test twice nor lend one lab's format to another lab.
     *
     * Beside the runs, each row counts its samples once each (see sampleRuns()):
     * valid the first time, valid after a re-test, or still failed.
     *
     * @return list<array{labId: ?int, lab: string, instrument: string, instrumentFile: string, instrumentMake: string,
     *                    instrumentType: string, instrumentLabel: string, assay: string, tested: int,
     *                    failed: int, valid: int, failureRate: float|null, retested: int, samples: int,
     *                    validFirstTime: int, validAfterRetest: int, stillFailed: int}>
     */
    public function getByInstrument(array $f): array
    {
        $sql = "SELECT t.lab_id,
                       " . self::LAB_NAME . " AS lab_name,
                       " . self::INSTRUMENT . " AS instrument,
                       " . self::INSTRUMENT_FILE . " AS instrument_file,
                       COALESCE(MAX(NULLIF(i.instrument_make, '')), '') AS instrument_make,
                       " . self::ASSAY . " AS assay,
                       " . self::SERIAL . " AS serial,
                       MAX(t.instrument_model) AS model,
                       COUNT(*) AS tested,
                       SUM(t.is_failed) AS failed,
                       SUM(t.is_retest) AS retested,
                       SUM(t.is_last_run) AS samples,
                       SUM(t.is_last_run AND t.outcome = 'valid_first_time') AS valid_first_time,
                       SUM(t.is_last_run AND t.outcome = 'valid_after_retest') AS valid_after_retest,
                       SUM(t.is_last_run AND t.outcome = 'still_failed') AS still_failed
                  FROM " . $this->sampleRuns($f) . "
                  LEFT JOIN instruments AS i ON i.instrument_id = t.instrument_id
                  LEFT JOIN facility_details AS f ON f.facility_id = t.lab_id
                 GROUP BY t.lab_id, lab_name, instrument, serial, assay
                 ORDER BY lab_name ASC, instrument = '' ASC, instrument ASC, serial ASC, assay = '' ASC, assay ASC";

        $rows = [];
        foreach ($this->db->rawQuery($sql) ?: [] as $row) {
            $tested = (int) $row['tested'];
            $failed = (int) $row['failed'];
            $instrument = (string) $row['instrument'];
            $model = (string) ($row['model'] ?? '');
            $serial = (string) $row['serial'];
            $rows[] = [
                'labId' => $row['lab_id'] === null ? null : (int) $row['lab_id'],
                'serial' => $serial,
                'model' => $model,
                'lab' => $row['lab_name'] !== '' ? (string) $row['lab_name'] : _translate('Not assigned to a lab'),
                'instrument' => $instrument,
                'instrumentFile' => (string) $row['instrument_file'],
                'instrumentMake' => (string) $row['instrument_make'],
                'instrumentType' => '',
                'instrumentLabel' => '',
                'assay' => (string) $row['assay'],
                'tested' => $tested,
                'failed' => $failed,
                'valid' => $tested - $failed,
                'failureRate' => $tested > 0 ? round($failed * 100 / $tested, 2) : null,
                'retested' => (int) $row['retested'],
                'samples' => (int) $row['samples'],
                'validFirstTime' => (int) $row['valid_first_time'],
                'validAfterRetest' => (int) $row['valid_after_retest'],
                'stillFailed' => (int) $row['still_failed'],
            ];
        }
        return self::nameMachines($rows);
    }

    private static function machineKey(?int $labId, string $instrument, string $serial): string
    {
        return json_encode([$labId, $instrument, $serial]);
    }

    /**
     * One make and one label per machine (lab, instrument, serial), over all its rows:
     * a model or file format reported for one assay names the machine for all of
     * them, so the failure messages and the column filters see the same label.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function nameMachines(array $rows): array
    {
        $machines = [];
        foreach ($rows as $row) {
            $key = self::machineKey($row['labId'], $row['instrument'], $row['serial']);
            $machines[$key]['model'] = max($machines[$key]['model'] ?? '', $row['model']);
            $machines[$key]['file'] = max($machines[$key]['file'] ?? '', $row['instrumentFile']);
            $machines[$key]['make'] = max($machines[$key]['make'] ?? '', $row['instrumentMake']);
        }
        foreach ($rows as &$row) {
            $machine = $machines[self::machineKey($row['labId'], $row['instrument'], $row['serial'])];
            $row['model'] = $machine['model'];
            $row['instrumentFile'] = $machine['file'];
            $row['instrumentMake'] = $machine['make'];
            $row['instrumentType'] = self::instrumentType(
                $machine['file'],
                $row['instrument'],
                $machine['model'],
                $machine['make']
            );
            $row['instrumentLabel'] = self::instrumentLabel(
                $row['instrument'] !== '' ? $row['instrument'] : $machine['model'],
                $row['instrumentType'],
                $row['serial']
            );
        }
        unset($row);
        return $rows;
    }

    /** What a repeated sample came to, by its result now. */
    public const REPEATED_OUTCOMES = ['valid_after_retest', 'still_failed', 'rejected', 'awaiting_result'];

    /** Most samples the Repeated Tests page shows; its export has them all. */
    public const REPEATED_LIST_LIMIT = 10000;

    /**
     * Samples whose test failed and was run again, one row each, newest failure first:
     * the first failed run, how many runs the sample has had, and what it came to.
     *
     * A sample is listed once a failed run of it was kept as a re-test (see
     * TestAttemptService::isRetestOfFailedRun), whichever way the repeat was recorded.
     * The date range applies to the first failed run, so a month's list is the
     * failures of that month and where each one ended.
     *
     * A sample ID, when given, narrows the list to that sample, by its lab or remote code,
     * at any date: whoever looks one up does not know when it first failed.
     *
     * Returned as SQL so the page can cap it and the export can stream it whole.
     */
    public function repeatedTestsQuery(array $f, string $sampleCode = ''): string
    {
        $testKey = $f['testKey'];
        if ($testKey === 'all' || $testKey === 'recency') {
            throw new SystemException('Select a test for the repeated tests list');
        }
        $table = TestsService::getTestTableName($testKey);
        $primaryKey = TestsService::getPrimaryColumn($testKey);
        $resultColumn = TestsService::getResultColumn($testKey);
        $formTable = $this->db->escape($table);
        $failed = \SAMPLE_STATUS\TEST_FAILED;
        $rejected = \SAMPLE_STATUS\REJECTED;
        $resulted = $this->resultedExpr($testKey, 't');
        $sampleCode = trim($sampleCode);
        $sampleMatch = '';
        if ($sampleCode !== '') {
            $code = $this->db->escape($sampleCode);
            $sampleMatch = "(t.sample_code = '$code' OR t.remote_sample_code = '$code')";
        }
        $where = $this->buildWhere(
            $f,
            extra: $sampleMatch,
            dateClause: $sampleMatch === '' ? $this->inRange($f, 'first.sample_tested_datetime') : ''
        );
        $retest = TestAttemptService::BY_RETEST;
        $minute = static fn(string $column): string => "DATE_FORMAT($column, '%Y-%m-%d %H:%i')";

        // Runs are told apart by their tested time to the minute, the rule that files a
        // repeat (TestAttemptService::isRetestOfFailedRun). Kept copies of one run, such as
        // a corrected result, share its time and count once. A valid run later replaced by
        // another run is not a re-test, but it is still a run. A bulk status change only
        // rejects the sample, so it adds no run. A kept re-test with no tested time is a
        // run of its own.
        $currentRunIsNew = "(($resulted OR t.result_status = $failed)
                             AND (t.sample_tested_datetime IS NULL OR NOT EXISTS (
                                 SELECT 1 FROM test_result_attempts AS seen
                                  WHERE seen.form_table = '$formTable'
                                    AND seen.record_id = r.record_id
                                    AND seen.superseded_by != '" . TestAttemptService::BY_BULK_STATUS . "'
                                    AND " . $minute('seen.sample_tested_datetime') . "
                                        = " . $minute('t.sample_tested_datetime') . ")))";

        return "SELECT COALESCE(NULLIF(t.sample_code, ''), t.remote_sample_code) AS sample_code,
                       lab.facility_name AS lab_name,
                       clinic.facility_name AS facility_name,
                       first.sample_tested_datetime AS first_failed_on,
                       first.result AS first_failed_result,
                       r.earlier_runs + $currentRunIsNew AS runs,
                       t.`$resultColumn` AS latest_result,
                       t.sample_tested_datetime AS latest_tested_on,
                       CASE WHEN t.result_status = $failed THEN 'still_failed'
                            WHEN t.result_status = $rejected THEN 'rejected'
                            WHEN $resulted THEN 'valid_after_retest'
                            ELSE 'awaiting_result'
                       END AS outcome
                  FROM (SELECT record_id,
                               COUNT(DISTINCT CASE WHEN superseded_by != '" . TestAttemptService::BY_BULK_STATUS . "'
                                                   THEN " . $minute('sample_tested_datetime') . " END)
                               + SUM(superseded_by = '$retest' AND sample_tested_datetime IS NULL) AS earlier_runs,
                               MIN(CASE WHEN superseded_by = '$retest' AND result_failed = 1
                                        THEN attempt_number END) AS first_failed
                          FROM test_result_attempts
                         WHERE form_table = '$formTable'
                         GROUP BY record_id
                        HAVING first_failed IS NOT NULL) AS r
                  JOIN test_result_attempts AS first
                    ON first.form_table = '$formTable'
                   AND first.record_id = r.record_id
                   AND first.attempt_number = r.first_failed
                  JOIN `$table` AS t ON t.`$primaryKey` = r.record_id
                  LEFT JOIN facility_details AS lab ON lab.facility_id = t.lab_id
                  LEFT JOIN facility_details AS clinic ON clinic.facility_id = t.facility_id
                $where
                 ORDER BY first.sample_tested_datetime DESC, sample_code ASC";
    }

    /**
     * The repeated samples for the page, at most REPEATED_LIST_LIMIT of them.
     *
     * @return list<array{sampleCode: string, lab: string, facility: string, firstFailedOn: string,
     *                    firstFailedResult: string, runs: int, latestResult: string,
     *                    latestTestedOn: string, outcome: string}>
     */
    public function getRepeatedTests(array $f, string $sampleCode = ''): array
    {
        $sql = $this->repeatedTestsQuery($f, $sampleCode) . ' LIMIT ' . self::REPEATED_LIST_LIMIT;
        $rows = $this->db->rawQuery($sql) ?: [];
        return array_map(self::repeatedTestRow(...), $rows);
    }

    /** One row of repeatedTestsQuery(), with the names the page and export use. */
    public static function repeatedTestRow(array $row): array
    {
        return [
            'sampleCode' => (string) ($row['sample_code'] ?? ''),
            'lab' => (string) ($row['lab_name'] ?? ''),
            'facility' => (string) ($row['facility_name'] ?? ''),
            'firstFailedOn' => (string) ($row['first_failed_on'] ?? ''),
            'firstFailedResult' => (string) ($row['first_failed_result'] ?? ''),
            'runs' => (int) $row['runs'],
            'latestResult' => (string) ($row['latest_result'] ?? ''),
            'latestTestedOn' => (string) ($row['latest_tested_on'] ?? ''),
            'outcome' => (string) $row['outcome'],
        ];
    }

    /** What a sample came to, by its latest run in the range. */
    public const SAMPLE_OUTCOMES = ['valid_first_time', 'valid_after_retest', 'still_failed'];

    /** Most samples a list returns; the counts beside it are always complete. */
    public const SAMPLE_LIST_LIMIT = 5000;

    /**
     * The samples behind one row of getByInstrument(), for the links on its sample
     * counts: each with its latest run in the range, that run's batch, and how many
     * runs it had in the range.
     *
     * @param array{labId: ?int, instrument: string, serial?: string, assay: string} $row the row's keys
     * @param ?string $outcome one of SAMPLE_OUTCOMES, or null for every sample
     * @return list<array{sampleCode: string, batchCode: string, testedOn: string, result: string,
     *                    outcome: string, runs: int, runId: string, message: string}>
     */
    public function getInstrumentSamples(array $f, array $row, ?string $outcome): array
    {
        $params = [(string) $row['instrument'], (string) ($row['serial'] ?? ''), (string) $row['assay']];
        $labMatch = 't.lab_id IS NULL';
        if ($row['labId'] !== null) {
            $labMatch = 't.lab_id = ?';
            array_unshift($params, (int) $row['labId']);
        }
        $outcomeMatch = '';
        if ($outcome !== null) {
            if (!in_array($outcome, self::SAMPLE_OUTCOMES, true)) {
                throw new SystemException('Unknown sample outcome');
            }
            $outcomeMatch = 'AND t.outcome = ?';
            $params[] = $outcome;
        }

        $sql = "SELECT t.sample_code, b.batch_code, t.sample_tested_datetime, t.result, t.outcome, t.runs,
                       t.analyzer_run_id, t.analyzer_message
                  FROM " . $this->sampleRuns($f) . "
                  LEFT JOIN instruments AS i ON i.instrument_id = t.instrument_id
                  LEFT JOIN batch_details AS b ON b.batch_id = t.batch_id
                 WHERE t.is_last_run AND $labMatch
                   AND " . self::INSTRUMENT . " = ?
                   AND " . self::SERIAL . " = ?
                   AND " . self::ASSAY . " = ?
                   $outcomeMatch
                 ORDER BY t.sample_tested_datetime DESC, t.sample_code ASC
                 LIMIT " . self::SAMPLE_LIST_LIMIT;

        return array_map(static fn(array $sample): array => [
            'sampleCode' => (string) $sample['sample_code'],
            'batchCode' => (string) ($sample['batch_code'] ?? ''),
            'testedOn' => (string) ($sample['sample_tested_datetime'] ?? ''),
            'result' => (string) ($sample['result'] ?? ''),
            'outcome' => (string) $sample['outcome'],
            'runs' => (int) $sample['runs'],
            'runId' => (string) ($sample['analyzer_run_id'] ?? ''),
            'message' => (string) ($sample['analyzer_message'] ?? ''),
        ], $this->db->rawQuery($sql, $params) ?: []);
    }

    /**
     * Failed runs by lab, instrument, assay and what the analyzer said about them,
     * most frequent first: why tests fail, machine by machine. Over the same runs as
     * getByInstrument()'s Failed or Invalid, so a row's messages add up to its failed
     * runs; a failure the analyzer explained nothing about is counted with an empty
     * message.
     *
     * Each machine is labelled as in getByInstrument(), whose rows for the same filters
     * can be passed in so they are not counted twice.
     *
     * @param ?list<array<string, mixed>> $byInstrument getByInstrument($f), when at hand
     * @return list<array{lab: string, instrumentLabel: string, assay: string, message: string, failed: int}>
     */
    public function getFailureMessages(array $f, ?array $byInstrument = null): array
    {
        $labels = [];
        foreach ($byInstrument ?? $this->getByInstrument($f) as $row) {
            $labels[self::machineKey($row['labId'], $row['instrument'], $row['serial'])] = $row['instrumentLabel'];
        }

        $sql = "SELECT t.lab_id,
                       " . self::LAB_NAME . " AS lab_name,
                       " . self::INSTRUMENT . " AS instrument,
                       " . self::SERIAL . " AS serial,
                       " . self::ASSAY . " AS assay,
                       COALESCE(NULLIF(TRIM(t.analyzer_message), ''), '') AS message,
                       COUNT(*) AS failed
                  FROM " . $this->sampleRuns($f) . "
                  LEFT JOIN instruments AS i ON i.instrument_id = t.instrument_id
                  LEFT JOIN facility_details AS f ON f.facility_id = t.lab_id
                 WHERE t.is_failed
                 GROUP BY t.lab_id, lab_name, instrument, serial, assay, message
                 ORDER BY failed DESC, lab_name ASC, instrument ASC, message ASC";

        $rows = [];
        foreach ($this->db->rawQuery($sql) ?: [] as $row) {
            $labId = $row['lab_id'] === null ? null : (int) $row['lab_id'];
            $rows[] = [
                'lab' => $row['lab_name'] !== '' ? (string) $row['lab_name'] : _translate('Not assigned to a lab'),
                // Every failed run is also a run of getByInstrument(), so its machine is there.
                'instrumentLabel' => $labels[self::machineKey($labId, (string) $row['instrument'], (string) $row['serial'])]
                    ?? (string) $row['instrument'],
                'assay' => (string) $row['assay'],
                'message' => (string) $row['message'],
                'failed' => (int) $row['failed'],
            ];
        }
        return $rows;
    }

    /** The grouping columns of getByInstrument(), over sampleRuns() as `t`. */
    private const LAB_NAME = "COALESCE(f.facility_name, '')";
    private const INSTRUMENT = "COALESCE(i.machine_name, NULLIF(TRIM(t.test_platform), ''), '')";
    private const ASSAY = "COALESCE(NULLIF(TRIM(t.assay_name), ''), '')";
    private const SERIAL = "COALESCE(NULLIF(TRIM(t.instrument_serial), ''), '')";

    /**
     * The result file format of a group's instrument, for its make: the instrument's
     * own, else that of an instrument with the platform's name, the test's lab first.
     */
    private const INSTRUMENT_FILE = "MAX(COALESCE(
                           NULLIF(i.import_machine_file_name, ''),
                           (SELECT n.import_machine_file_name
                              FROM instruments AS n
                             WHERE i.instrument_id IS NULL
                               AND n.machine_name = TRIM(t.test_platform)
                               AND (n.lab_id = t.lab_id OR n.lab_id IS NULL)
                               AND COALESCE(n.import_machine_file_name, '') != ''
                             ORDER BY n.lab_id IS NULL
                             LIMIT 1),
                           ''
                       ))";

    /**
     * The test events of the instrument breakdown in the range, each marked with
     * whether it is its sample's latest run there and what the sample came to.
     *
     * A sample is counted once, under its latest run in the range: its current result,
     * else the last run archived at a re-test. So the samples of the rows add up to the
     * samples in the range, and a total over any rows the page filters to stays true.
     * A sample whose latest run failed is still failed (re-test pending or failed
     * again); one whose latest run is valid after a run that failed before it, in
     * the range or not, is valid after re-test.
     */
    private function sampleRuns(array $f): string
    {
        if (!in_array($f['testKey'], self::ASSAY_TEST_KEYS, true)) {
            throw new SystemException('Select viral load or EID for the instrument breakdown');
        }
        $table = $this->db->escape(TestsService::getTestTableName($f['testKey']));
        $events = $this->testEventsFrom($f['testKey'], withInstrument: true);
        $where = $this->buildWhere(
            $f,
            extra: '(t.is_resulted OR t.is_failed)',
            dateClause: $this->testedInRange($f)
        );

        return "(
                    SELECT t.*,
                           ROW_NUMBER() OVER (
                               PARTITION BY t.sample_id
                               ORDER BY t.is_retest ASC, t.sample_tested_datetime DESC, t.attempt_number DESC
                           ) = 1 AS is_last_run,
                           COUNT(*) OVER (PARTITION BY t.sample_id) AS runs,
                           CASE
                               WHEN t.is_failed THEN 'still_failed'
                               -- A failure before this run: any archived one for the current
                               -- result, an earlier attempt for an archived run.
                               WHEN earlier.first_failed IS NOT NULL
                                    AND (t.attempt_number IS NULL OR earlier.first_failed < t.attempt_number)
                                   THEN 'valid_after_retest'
                               ELSE 'valid_first_time'
                           END AS outcome
                      FROM $events
                      -- Each sample's first failed run archived at a re-test, at any date.
                      LEFT JOIN (
                          SELECT record_id, MIN(attempt_number) AS first_failed
                            FROM test_result_attempts
                           WHERE form_table = '$table'
                             AND superseded_by = '" . TestAttemptService::BY_RETEST . "'
                             AND result_failed = 1
                           GROUP BY record_id
                      ) AS earlier ON earlier.record_id = t.sample_id
                      $where
                ) AS t";
    }

    /**
     * The instrument as one label: its name, with its make added when the name does
     * not already say it ("Cobas 6800 NRL (Roche)", but "GeneXpert" as it is).
     */
    public static function instrumentLabel(string $instrument, string $type, string $serial = ''): string
    {
        if ($instrument === '') {
            return $serial;
        }
        $label = $instrument;
        if (
            !in_array($type, [_translate('Other'), _translate('Not recorded')], true)
            // Letters and digits only, so "BioRad PCR" already says Bio-Rad.
            && !str_contains(
                (string) preg_replace('/[^a-z0-9]/', '', strtolower($instrument)),
                (string) preg_replace('/[^a-z0-9]/', '', strtolower($type))
            )
        ) {
            $label = "$instrument ($type)";
        }
        // The serial the analyzer reported tells two machines of one name apart.
        return $serial === '' ? $label : "$label · $serial";
    }

    /** Each make, with the words that identify it in a model, file format or name. */
    public const array INSTRUMENT_MAKES = [
        'Abbott' => ['abbott', 'alinity', 'm2000'],
        'Roche' => ['roche', 'cobas', 'taqman', 'lightcycler', 'c4800', 'c5800', 'c6800', 'c8800'],
        'GeneXpert' => ['genexpert', 'xpert'],
        'Hologic' => ['hologic', 'panther'],
        'bioMérieux' => ['biomerieux', 'nuclisens'],
        'Bio-Rad' => ['biorad', 'bio-rad'],
        'Applied Biosystems' => ['abi7500', 'quantstudio', 'thermo'],
        'Qiagen' => ['rotor-gene', 'rotor gene', 'rotorgene'],
    ];

    /**
     * The make of an instrument, for grouping tests by platform: read from the result
     * file format the instrument is set up with, else from its name. Instrument names
     * are typed by each lab ("Cobas 6800 NRL", "m2000 1"), so the format is the
     * reliable signal; the name covers results that came in without one. A make the
     * lab set on the instrument overrides all of them.
     */
    public static function instrumentType(string $instrumentFile, string $instrumentName, string $model = '', string $make = ''): string
    {
        // A make the lab set on the instrument comes first.
        if ($make !== '') {
            return $make === 'Other' ? _translate('Other') : $make;
        }
        $makes = self::INSTRUMENT_MAKES;
        // The model the analyzer reports of itself first: it does not depend on how
        // the lab set the instrument up or named it.
        foreach ([$model, $instrumentFile, $instrumentName] as $text) {
            $text = strtolower($text);
            if ($text === '') {
                continue;
            }
            foreach ($makes as $make => $keywords) {
                foreach ($keywords as $keyword) {
                    if (str_contains($text, $keyword)) {
                        return $make;
                    }
                }
            }
        }
        return $instrumentFile === '' && $instrumentName === '' && $model === ''
            ? _translate('Not recorded')
            : _translate('Other');
    }

    /**
     * Why tests failed, counted over the same events as the failure rate so the two
     * breakdowns always add up to the same total.
     *
     * This covered viral load alone until reason_for_failure was levelled across every
     * module (5.6.2), and it read r_vl_test_failure_reasons, which ships empty -- which is
     * why the breakdown reported "Not specified" for practically everything. It now reads
     * the shared r_test_failure_reasons vocabulary, and falls back to the legacy VL table
     * for ids recorded before the merge.
     */
    public function getFailureReasons(array $f): array
    {
        $events = $this->testEventsFrom($f['testKey']);
        $where = $this->buildWhere(
            $f,
            extra: ' t.is_failed = 1 ',
            dateClause: $this->testedInRange($f)
        );

        $sql = "SELECT COALESCE(r.failure_reason, legacy.failure_reason,
                                '" . $this->db->escape(_translate('Not specified')) . "') AS reason,
                       COUNT(*) AS total
                  FROM $events
                  LEFT JOIN r_test_failure_reasons AS r ON r.failure_id = t.reason_for_failure
                  LEFT JOIN r_vl_test_failure_reasons AS legacy ON legacy.failure_id = t.reason_for_failure
                 $where
                 GROUP BY reason
                 ORDER BY total DESC";

        return array_map(
            static fn(array $row): array => ['reason' => (string) $row['reason'], 'total' => (int) $row['total']],
            $this->db->rawQuery($sql) ?: []
        );
    }

    /**
     * Rejection happens at registration, before any test, so both sides of the
     * rate are bucketed on the registration date.
     */
    public function getRejection(array $f): array
    {
        $table = TestsService::getTestTableName($f['testKey']);
        $period = $this->periodExpr($f, self::REGISTERED_ON);
        $where = $this->buildWhere($f, dateClause: $this->registeredInRange($f));

        $sql = "SELECT $period AS period,
                       COALESCE(f.facility_name, '" . $this->db->escape(_translate('Not assigned to a lab')) . "') AS lab_name,
                       COUNT(*) AS received,
                       SUM(" . $this->rejectedPredicate() . ") AS rejected
                  FROM $table AS t
                  LEFT JOIN facility_details AS f ON f.facility_id = t.lab_id
                 $where
                 GROUP BY period, lab_name
                 ORDER BY period ASC, lab_name ASC";

        $rows = [];
        foreach ($this->db->rawQuery($sql) ?: [] as $row) {
            $received = (int) $row['received'];
            $rejected = (int) $row['rejected'];
            $rows[] = [
                'period' => (string) $row['period'],
                'lab' => (string) $row['lab_name'],
                'received' => $received,
                'rejected' => $rejected,
                'rejectionRate' => $received > 0 ? round($rejected * 100 / $received, 2) : null,
            ];
        }
        return $rows;
    }

    public function getRejectionReasons(array $f): array
    {
        $table = TestsService::getTestTableName($f['testKey']);
        $reasonTable = $this->rejectionReasonTable($f['testKey']);
        $where = $this->buildWhere(
            $f,
            extra: $this->rejectedPredicate(),
            dateClause: $this->registeredInRange($f)
        );

        if (in_array($f['testKey'], self::TEXT_REJECTION_REASON_MODULES, true)) {
            // The varchar column may hold a master-table id or free text; join
            // on the id when it is numeric and fall back to showing the text.
            $join = "ON t.reason_for_sample_rejection REGEXP '^[0-9]+$'
                     AND r.rejection_reason_id = CAST(t.reason_for_sample_rejection AS UNSIGNED)";
            $fallback = "NULLIF(CAST(t.reason_for_sample_rejection AS CHAR), '')";
        } else {
            $join = "ON r.rejection_reason_id = t.reason_for_sample_rejection";
            // A reason id with no master row (deleted, or synced from an
            // instance with different ids) is still worth grouping; the #
            // marks it as an id rather than a reason name.
            $fallback = "CONCAT('#', t.reason_for_sample_rejection)";
        }

        $sql = "SELECT COALESCE(r.rejection_reason_name,
                                $fallback,
                                '" . $this->db->escape(_translate('Not specified')) . "') AS reason,
                       COUNT(*) AS total
                  FROM $table AS t
                  LEFT JOIN $reasonTable AS r $join
                 $where
                 GROUP BY reason
                 ORDER BY total DESC";

        return array_map(
            static fn(array $row): array => ['reason' => (string) $row['reason'], 'total' => (int) $row['total']],
            $this->db->rawQuery($sql) ?: []
        );
    }

    /**
     * Turnaround is a property of a completed test, so a period holds the
     * tests performed in it and reports how long each leg took to get there.
     *
     * Measured exactly as every module's Sample Status page measures it, by
     * taking the milestone pairs and the sanity rules from
     * TurnaroundTimeUtility rather than keeping a second hand-written copy:
     * calendar days via DATEDIFF, only tests that produced a result, and
     * impossible test dates excluded. The three shared stages therefore
     * reconcile figure for figure against that page. The two release stages are
     * additional -- Sample Status stops at the print date, which understates a
     * lab that dispatches results without printing them.
     */
    public function getTat(array $f): array
    {
        $table = TestsService::getTestTableName($f['testKey']);
        $period = $this->periodExpr($f, self::TESTED_ON);

        $guards = array_merge(
            [$this->resultedPredicate($f['testKey'])],
            TurnaroundTimeUtility::plausibleDateConditions('t')
        );
        $where = $this->buildWhere(
            $f,
            extra: implode(' AND ', $guards),
            dateClause: $this->testedInRange($f)
        );

        // A result is "released" when dispatched, or failing that, printed.
        $released = "COALESCE(t.result_dispatched_datetime, t.result_printed_datetime)";
        $shared = TurnaroundTimeUtility::STAGES;
        $col = static fn(string $column): string => "t.$column";

        $stages = [
            'collectionToReceipt' => [$col($shared['collectedToReceived'][0]), $col($shared['collectedToReceived'][1])],
            'receiptToTested' => [$col($shared['receivedToTested'][0]), $col($shared['receivedToTested'][1])],
            'testedToPrinted' => [$col($shared['testedToPrinted'][0]), $col($shared['testedToPrinted'][1])],
            'testedToReleased' => [self::TESTED_ON, $released],
            'collectionToReleased' => ['t.sample_collection_date', $released],
        ];

        $selects = [];
        foreach ($stages as $name => [$from, $to]) {
            // DATEDIFF is NULL when either milestone is missing, so a stage the
            // sample never reached drops out of the average and the count
            // without a separate null test. Out-of-order dates are data entry
            // errors and are left out rather than counted as zero days.
            $diff = "DATEDIFF($to, $from)";
            $selects[] = "ROUND(AVG(CASE WHEN $diff >= 0 THEN $diff END), 2) AS {$name}_days";
            $selects[] = "SUM($diff >= 0) AS {$name}_n";
        }

        $sql = "SELECT $period AS period, COUNT(*) AS samples, " . implode(', ', $selects) . "
                  FROM $table AS t
                 $where
                 GROUP BY period
                 ORDER BY period ASC";

        $rows = [];
        foreach ($this->db->rawQuery($sql) ?: [] as $row) {
            $out = ['period' => (string) $row['period'], 'samples' => (int) $row['samples']];
            foreach (array_keys($stages) as $name) {
                $out[$name] = isset($row["{$name}_days"]) ? round((float) $row["{$name}_days"], 2) : null;
                $out["{$name}N"] = (int) $row["{$name}_n"];
            }
            $rows[] = $out;
        }
        return $rows;
    }

    /**
     * Patients with more than one resulted test in range, with their first
     * and last result. Identity is the module's patient id, falling back to
     * system_patient_code; rows with neither cannot be matched across visits,
     * which is why the summary reports identifier coverage alongside.
     *
     * @return array{summary: array, total: int, rows: array}
     */
    public function getRepeatPatients(array $f, int $offset = 0, int $limit = 25, string $search = ''): array
    {
        $table = TestsService::getTestTableName($f['testKey']);
        $resultCol = 't.' . TestsService::getResultColumn($f['testKey']);
        $resulted = $this->resultedPredicate($f['testKey']);
        $basis = self::TESTED_ON;
        $patientKey = "COALESCE(NULLIF(t." . TestsService::getPatientIdColumn($f['testKey']) . ", ''), t.system_patient_code)";

        $where = $this->buildWhere($f, extra: "($resulted)", dateClause: $this->testedInRange($f));

        $coverage = $this->db->rawQueryOne(
            "SELECT COUNT(*) AS resulted_samples, SUM($patientKey IS NOT NULL) AS with_identifier
               FROM $table AS t $where"
        ) ?: [];

        $groupedWhere = $where . " AND $patientKey IS NOT NULL";
        if ($search !== '') {
            $groupedWhere .= " AND $patientKey LIKE '%" . $this->db->escape($search) . "%'";
        }

        // For the generic module the first/last values come from the summary
        // result on the request row; per-sub-test values live in
        // generic_test_results and are out of scope for this overview.
        $grouped = "SELECT $patientKey AS patient_key,
                           COUNT(*) AS total_tests,
                           MIN(DATE($basis)) AS first_date,
                           MAX(DATE($basis)) AS last_date,
                           SUBSTRING_INDEX(GROUP_CONCAT($resultCol ORDER BY $basis ASC SEPARATOR '|~|'), '|~|', 1) AS first_result,
                           SUBSTRING_INDEX(GROUP_CONCAT($resultCol ORDER BY $basis DESC SEPARATOR '|~|'), '|~|', 1) AS last_result,
                           COUNT(DISTINCT $resultCol) AS distinct_results
                      FROM $table AS t
                     $groupedWhere
                     GROUP BY patient_key
                    HAVING COUNT(*) > 1";

        $summaryRow = $this->db->rawQueryOne(
            "SELECT COUNT(*) AS repeat_patients, SUM(x.distinct_results > 1) AS changed_patients
               FROM ($grouped) AS x"
        ) ?: [];

        $rows = $this->db->rawQuery(
            "SELECT x.* FROM ($grouped) AS x
              ORDER BY x.total_tests DESC, x.last_date DESC
              LIMIT " . max(0, $offset) . ", " . max(1, $limit)
        ) ?: [];

        $resultedSamples = (int) ($coverage['resulted_samples'] ?? 0);
        $withIdentifier = (int) ($coverage['with_identifier'] ?? 0);

        return [
            'summary' => [
                'resultedSamples' => $resultedSamples,
                'withIdentifier' => $withIdentifier,
                'identifierCoverage' => $resultedSamples > 0
                    ? round($withIdentifier * 100 / $resultedSamples, 1) : null,
                'repeatPatients' => (int) ($summaryRow['repeat_patients'] ?? 0),
                'changedPatients' => (int) ($summaryRow['changed_patients'] ?? 0),
            ],
            'total' => (int) ($summaryRow['repeat_patients'] ?? 0),
            'rows' => array_map(static fn(array $row): array => [
                'patient' => (string) $row['patient_key'],
                'tests' => (int) $row['total_tests'],
                'firstDate' => (string) $row['first_date'],
                'firstResult' => (string) ($row['first_result'] ?? ''),
                'lastDate' => (string) $row['last_date'],
                'lastResult' => (string) ($row['last_result'] ?? ''),
                'changed' => ((int) $row['distinct_results']) > 1,
            ], $rows),
        ];
    }

    /**
     * One summary row per active test at test level: every module, and each
     * custom test individually rather than one combined Other Tests lump.
     */
    public function getOverview(array $f): array
    {
        $rows = [];
        foreach ($this->overviewTestKeys() as $testKey) {
            $moduleFilters = array_merge($f, ['testKey' => $testKey, 'genericTestTypeId' => 0]);
            $table = TestsService::getTestTableName($testKey);
            $where = $this->buildWhere($moduleFilters, dateClause: $this->anyEventInRange($moduleFilters));
            $aggregates = $this->overviewAggregates($moduleFilters);

            // Failure figures come from the shared event definition, not from this pass over
            // the live rows, so the overview and the failure-rate chart cannot disagree.
            $failures = $this->failureEventTotals($moduleFilters);

            if ($testKey === 'generic-tests') {
                $grouped = $this->db->rawQuery(
                    "SELECT tt.test_standard_name, t.test_type, $aggregates
                       FROM $table AS t
                       LEFT JOIN r_test_types AS tt ON tt.test_type_id = t.test_type
                      $where
                      GROUP BY t.test_type, tt.test_standard_name
                      ORDER BY tt.test_standard_name ASC"
                ) ?: [];
                foreach ($grouped as $row) {
                    $genericTestTypeId = (int) ($row['test_type'] ?? 0);
                    $rows[] = $this->shapeOverviewRow(
                        $testKey,
                        (string) ($row['test_standard_name'] ?? TestsService::getTestName($testKey)),
                        $row,
                        $genericTestTypeId,
                        $failures[(string) $genericTestTypeId] ?? []
                    );
                }
                continue;
            }

            $row = $this->db->rawQueryOne("SELECT $aggregates FROM $table AS t $where") ?: [];
            $rows[] = $this->shapeOverviewRow(
                $testKey,
                TestsService::getTestName($testKey),
                $row,
                0,
                $failures[''] ?? []
            );
        }
        return $rows;
    }

    /**
     * Each figure carries its own date test inside the SUM, so one pass over
     * the rows produces registration-dated and test-dated counts that are
     * each correct for the selected range.
     */
    private function overviewAggregates(array $f): string
    {
        $resulted = $this->resultedPredicate($f['testKey']);
        $registered = $this->registeredInRange($f);
        $tested = $this->testedInRange($f);

        return "SUM($registered) AS registered,
                SUM($tested) AS sample_tested,
                SUM(($tested) AND ($resulted)) AS resulted,
                SUM(($tested) AND NOT ($resulted)) AS tested_pending,
                SUM(($tested) AND (($resulted) AND (" . self::ENTRY_MANUAL . "))) AS manual_entry,
                SUM(($tested) AND (($resulted) AND (" . self::ENTRY_INTERFACE . "))) AS interfaced,
                SUM(($tested) AND (($resulted) AND (" . self::ENTRY_FILE_IMPORT . "))) AS file_imported,
                SUM(($registered) AND " . $this->rejectedPredicate() . ") AS rejected";
        // outcomes and failed are deliberately absent: they are counted per test event by
        // failureEventTotals(), because a form_* row no longer holds every test run on the
        // sample once a failure has been re-tested.
    }

    /**
     * Failure figures for the overview, over the same events as getFailure().
     *
     * Keyed by custom test type id for generic-tests -- which the overview breaks out
     * individually -- and under '' for every other module, which reports as one row.
     *
     * @return array<string, array{outcomes: int, failed: int, retested: int}>
     */
    private function failureEventTotals(array $f): array
    {
        $events = $this->testEventsFrom($f['testKey']);
        $where = $this->buildWhere($f, dateClause: $this->testedInRange($f));
        $groupKey = $f['testKey'] === 'generic-tests' ? 't.test_type' : "''";

        $sql = "SELECT $groupKey AS grp,
                       SUM(t.is_resulted OR t.is_failed) AS outcomes,
                       SUM(t.is_failed) AS failed,
                       SUM(t.is_retest) AS retested
                  FROM $events
                 $where
                 GROUP BY grp";

        $totals = [];
        foreach ($this->db->rawQuery($sql) ?: [] as $row) {
            $totals[(string) ($row['grp'] ?? '')] = [
                'outcomes' => (int) $row['outcomes'],
                'failed' => (int) $row['failed'],
                'retested' => (int) $row['retested'],
            ];
        }
        return $totals;
    }

    /**
     * @param array{outcomes?: int, failed?: int, retested?: int} $failures
     *        Per-test-event figures from failureEventTotals(); empty when the module had no
     *        events in range, which reads as zero rather than as a missing figure.
     */
    private function shapeOverviewRow(
        string $testKey,
        string $testName,
        array $row,
        int $genericTestTypeId = 0,
        array $failures = []
    ): array {
        $registered = (int) ($row['registered'] ?? 0);
        $sampleTested = (int) ($row['sample_tested'] ?? 0);
        $testedPending = (int) ($row['tested_pending'] ?? 0);
        $resultedCount = (int) ($row['resulted'] ?? 0);
        $classified = (int) ($row['manual_entry'] ?? 0) + (int) ($row['interfaced'] ?? 0) + (int) ($row['file_imported'] ?? 0);
        $outcomes = (int) ($failures['outcomes'] ?? 0);
        $failed = (int) ($failures['failed'] ?? 0);
        $retested = (int) ($failures['retested'] ?? 0);
        $rejected = (int) ($row['rejected'] ?? 0);

        return [
            'testKey' => $testKey,
            'genericTestTypeId' => $genericTestTypeId,
            'testName' => $testName,
            'registered' => $registered,
            'sampleTested' => $sampleTested,
            'resulted' => $resultedCount,
            'testedPending' => $testedPending,
            'manual' => (int) ($row['manual_entry'] ?? 0),
            'interface' => (int) ($row['interfaced'] ?? 0),
            'fileImport' => (int) ($row['file_imported'] ?? 0),
            'unclassified' => max(0, $resultedCount - $classified),
            'outcomes' => $outcomes,
            'failed' => $failed,
            'failureRate' => $outcomes > 0 ? round($failed * 100 / $outcomes, 2) : null,
            'retested' => $retested,
            'retestRate' => $outcomes > 0 ? round($retested * 100 / $outcomes, 2) : null,
            'rejected' => $rejected,
            'rejectionRate' => $registered > 0 ? round($rejected * 100 / $registered, 2) : null,
        ];
    }

    /** Everything at once, for the machine-readable full export. */
    public function getAllIndicators(array $f): array
    {
        return [
            'filters' => [
                'testType' => $f['testKey'],
                'testName' => TestsService::getTestName($f['testKey']),
                'grouping' => $f['grouping'],
                'startDate' => $f['startDate'],
                'endDate' => $f['endDate'],
            ],
            'turnaroundTime' => $this->getTat($f),
            'testingVolume' => $this->getVolume($f),
            'failureRates' => $this->getFailure($f),
            'failureReasons' => $this->getFailureReasons($f),
            'rejectionRates' => $this->getRejection($f),
            'rejectionReasons' => $this->getRejectionReasons($f),
            'repeatPatients' => $this->getRepeatPatients($f, 0, 1000),
        ];
    }

    /** The sample was registered inside the selected range. */
    private function registeredInRange(array $f): string
    {
        return $this->inRange($f, self::REGISTERED_ON);
    }

    /** A test was performed on the sample inside the selected range. */
    private function testedInRange(array $f): string
    {
        return $this->inRange($f, self::TESTED_ON);
    }

    /**
     * Either event landed in range. Only used to bound the overview scan: the
     * per-figure date tests inside the SUMs still decide what each number
     * counts, this just keeps the query off rows that can match neither.
     */
    private function anyEventInRange(array $f): string
    {
        if (!$this->hasRange($f)) {
            return '';
        }
        return '(' . $this->registeredInRange($f) . ' OR ' . $this->testedInRange($f) . ')';
    }

    private function hasRange(array $f): bool
    {
        return !empty($f['startDate']) && !empty($f['endDate']);
    }

    /**
     * With no range selected the test degrades to "the event happened at all",
     * never to "true", so a figure counting an event is never inflated by rows
     * where the event never occurred.
     */
    private function inRange(array $f, string $column): string
    {
        if (!$this->hasRange($f)) {
            return "($column IS NOT NULL)";
        }
        return "($column IS NOT NULL AND $column BETWEEN '" . $this->db->escape($f['startDate'] . ' 00:00:00') . "'
                    AND '" . $this->db->escape($f['endDate'] . ' 23:59:59') . "')";
    }

    private function periodExpr(array $f, string $basis): string
    {
        return match ($f['grouping']) {
            'yearly' => "YEAR($basis)",
            'quarterly' => "CONCAT(YEAR($basis), '-Q', QUARTER($basis))",
            default => "DATE_FORMAT($basis, '%Y-%m')",
        };
    }

    private function resultedPredicate(string $testKey): string
    {
        $resultCol = 't.' . TestsService::getResultColumn($testKey);
        $resulted = "($resultCol IS NOT NULL AND $resultCol != '')";
        if ($testKey === 'generic-tests') {
            // Multi-test custom results live in the child table, with nothing
            // on the request row itself.
            $resulted = "($resulted OR EXISTS (SELECT 1 FROM generic_test_results AS gtr
                            WHERE gtr.generic_id = t.sample_id
                              AND COALESCE(gtr.final_result, gtr.result, '') != ''))";
        }
        return $resulted;
    }

    private function rejectedPredicate(): string
    {
        return SampleRejectionUtility::sqlPredicate('t');
    }

    /**
     * Every completed test, as a derived table aliased `t`.
     *
     * A form_* row holds only the CURRENT result, so counting failures off it undercounts
     * badly: re-testing a failed sample resets result_status, and the failure that was
     * acted on disappears from the numerator. The better a lab is at re-testing, the fewer
     * failures it appeared to have. Retained attempts (see TestAttemptService) are the rest
     * of the picture, and this is the one place the two are combined, so every failure
     * figure on this report counts the same thing.
     *
     * Only attempts superseded by a RE-TEST are counted as separate tests. The other
     * supersession reasons -- a result edit, an import, an instrument re-send -- replace the
     * value of the same run rather than recording a second run, so counting them would
     * inflate the test count every time somebody corrected a typo. They stay retained for
     * audit; they are simply not events here.
     *
     * Each event is dated by its own sample_tested_datetime, so a failure lands in the month
     * it happened rather than being re-bucketed onto the date of the test that replaced it.
     *
     * Columns are named to match the live table so buildWhere() and the lab scope apply
     * unchanged. is_failed / is_resulted are precomputed because the resulted test differs
     * per module and must not be re-derived per call site.
     */
    private function testEventsFrom(string $testKey, bool $withInstrument = false): string
    {
        $table = TestsService::getTestTableName($testKey);
        $primaryKey = TestsService::getPrimaryColumn($testKey);
        $resultColumn = TestsService::getResultColumn($testKey);
        $failed = \SAMPLE_STATUS\TEST_FAILED;
        $isGeneric = $testKey === 'generic-tests';
        $liveResulted = $this->resultedExpr($testKey, 'live');

        // Only generic-tests filters on a test_type column, and the two sides mean different
        // things: form_generic.test_type is the custom test type id, while
        // test_result_attempts.test_type is the module key. The archived id is read back out
        // of the row snapshot so both sides carry the same value.
        $liveTestType = $isGeneric ? "live.test_type AS test_type," : '';
        $archivedTestType = $isGeneric
            ? "CAST(JSON_UNQUOTE(JSON_EXTRACT(a.attempt_data, '$.row.test_type')) AS UNSIGNED) AS test_type,"
            : '';

        // The instrument a test ran on, for the instrument breakdown only. An archived
        // attempt keeps the platform and instrument as promoted columns; the assay is
        // read from its row snapshot (JSON null reads back as the string 'null').
        // Each is given one collation: installs upgraded through 5.2.0 keep
        // utf8mb4_general_ci on some form columns, and the UNION below and the joins
        // on instruments fail with "Illegal mix of collations" otherwise.
        $liveInstrument = $archivedInstrument = '';
        if ($withInstrument) {
            $text = static fn(string $expr): string
                => "CONVERT($expr USING utf8mb4) COLLATE utf8mb4_0900_ai_ci";
            $platformColumn = TestsService::getTestPlatformColumn($testKey);
            $hasAssay = in_array($testKey, self::ASSAY_TEST_KEYS, true);
            $resultColumnText = $text("live.`$resultColumn`");
            $liveInstrument = "live.`$primaryKey` AS sample_id,
                           NULL AS attempt_number,
                           " . $text('live.sample_code') . " AS sample_code,
                           live.sample_batch_id AS batch_id,
                           $resultColumnText AS result,
                           " . $text("live.`$platformColumn`") . " AS test_platform,
                           " . $text('live.instrument_id') . " AS instrument_id,
                           " . ($hasAssay ? $text('live.assay_name') : 'NULL') . " AS assay_name,";

            $archivedInstrument = "a.record_id,
                           a.attempt_number,
                           " . $text('a.sample_code') . ",
                           a.batch_id,
                           " . $text('a.result') . ",
                           " . $text('a.test_platform') . ",
                           " . $text('a.instrument_id') . ",
                           " . ($hasAssay
                ? $text("NULLIF(JSON_UNQUOTE(JSON_EXTRACT(a.attempt_data, '$.row.assay_name')), 'null')")
                : 'NULL') . ",";
            // What the analyzer reported about the run (5.7.85), from the row or from
            // the archived run's snapshot of it.
            foreach (self::RUN_DETAIL_COLUMNS as $column) {
                $liveInstrument .= "
                           " . ($hasAssay ? $text("live.`$column`") : 'NULL') . " AS $column,";
                $archivedInstrument .= "
                           " . ($hasAssay
                    ? $text("NULLIF(JSON_UNQUOTE(JSON_EXTRACT(a.attempt_data, '$.row.$column')), 'null')")
                    : 'NULL') . ",";
            }
        }

        // result_status is carried through because buildWhere() excludes cancelled
        // samples by it, and this derived table is aliased `t` exactly like the
        // form tables the other indicators read. An archived attempt takes the
        // status of the sample as it stands now, not the snapshot stored with
        // the attempt: a sample cancelled after a test was run should drop out
        // of these figures the same way its live row does. The join is LEFT so
        // an attempt whose sample row has since gone still counts, on its own
        // recorded status, rather than vanishing from the totals.
        return "(
                    SELECT live.lab_id AS lab_id,
                           live.facility_id AS facility_id,
                           $liveTestType
                           $liveInstrument
                           live.sample_tested_datetime AS sample_tested_datetime,
                           (live.result_status = $failed) AS is_failed,
                           $liveResulted AS is_resulted,
                           live.reason_for_failure AS reason_for_failure,
                           0 AS is_retest,
                           live.result_status AS result_status
                      FROM `$table` AS live

                    UNION ALL

                    SELECT a.lab_id,
                           a.facility_id,
                           $archivedTestType
                           $archivedInstrument
                           a.sample_tested_datetime,
                           a.result_failed,
                           (a.result IS NOT NULL AND a.result != ''),
                           a.reason_for_failure,
                           1,
                           COALESCE(sample.result_status, a.result_status)
                      FROM test_result_attempts AS a
                      LEFT JOIN `$table` AS sample ON sample.`$primaryKey` = a.record_id
                     WHERE a.form_table = '" . $this->db->escape($table) . "'
                       AND a.superseded_by = '" . TestAttemptService::BY_RETEST . "'
                ) AS t";
    }

    /**
     * Whether a form row carries a result. A Custom Test can hold its results only in
     * generic_test_results, so that table counts too.
     */
    private function resultedExpr(string $testKey, string $alias): string
    {
        $resultColumn = TestsService::getResultColumn($testKey);
        $resulted = "($alias.`$resultColumn` IS NOT NULL AND $alias.`$resultColumn` != '')";
        if ($testKey !== 'generic-tests') {
            return $resulted;
        }

        $primaryKey = TestsService::getPrimaryColumn($testKey);
        return "($resulted OR EXISTS (SELECT 1 FROM generic_test_results AS gtr
                                WHERE gtr.generic_id = $alias.`$primaryKey`
                                  AND COALESCE(gtr.final_result, gtr.result, '') != ''))";
    }

    private function rejectionReasonTable(string $testKey): string
    {
        return match ($testKey) {
            'vl', 'recency' => 'r_vl_sample_rejection_reasons',
            'cd4' => 'r_cd4_sample_rejection_reasons',
            'eid' => 'r_eid_sample_rejection_reasons',
            'covid19' => 'r_covid19_sample_rejection_reasons',
            'hepatitis' => 'r_hepatitis_sample_rejection_reasons',
            'tb' => 'r_tb_sample_rejection_reasons',
            'generic-tests' => 'r_generic_sample_rejection_reasons',
            default => throw new SystemException('Invalid test type key'),
        };
    }

    /**
     * Shared WHERE for every indicator: lab filter, lab scope, facility map,
     * plus the date predicate the calling indicator measures itself on.
     *
     * Alias `t` is not always a form table. The failure indicators read
     * testEventsFrom(), a derived table also aliased `t`, so every column named
     * here has to exist on that one too -- it is not enough for it to exist on
     * form_vl. Adding a column to this method without adding it there returns
     * an error the page renders as a row of zeros.
     */
    private function buildWhere(array $f, string $extra = '', string $dateClause = ''): string
    {
        // A cancelled sample was called off before testing, so no figure on this
        // page counts one -- not registrations, not the rates built on them.
        // Applied here rather than per query because every figure the page shows
        // comes through this method.
        $clauses = [SampleCountUtility::countableWhere('t')];

        if ($dateClause !== '') {
            $clauses[] = $dateClause;
        }
        if ($f['labId'] > 0) {
            $clauses[] = " t.lab_id = " . $f['labId'] . " ";
        }
        if ($f['testKey'] === 'generic-tests' && $f['genericTestTypeId'] > 0) {
            $clauses[] = " t.test_type = " . $f['genericTestTypeId'] . " ";
        }
        if ($labScope = $this->general->labScopeWhere('t')) {
            $clauses[] = $labScope;
        }
        if (!empty($_SESSION['facilityMap'])) {
            $clauses[] = " t.facility_id IN (" . $_SESSION['facilityMap'] . ") ";
        }
        if ($extra !== '') {
            $clauses[] = $extra;
        }

        return empty($clauses) ? '' : ' WHERE ' . implode(' AND ', $clauses);
    }
}
