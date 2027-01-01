<?php

declare(strict_types=1);

namespace App\Services;

use App\Utilities\AnalyzerRawText;
use App\Utilities\DateUtility;
use App\Utilities\InputSanitizer;
use App\Utilities\LoggerUtility;
use App\Utilities\MiscUtility;
use Normalizer;
use RuntimeException;
use Throwable;

use const COUNTRY\CAMEROON;
use const COUNTRY\RWANDA;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\TEST_FAILED;
use const SAMPLE_STATUS\PENDING_APPROVAL;

/**
 * Turns one row from the Interface Tool `orders` table into a result update.
 *
 * bin/interface.php reads those rows straight out of the Interface Tool database and
 * the Interface API will receive the same rows over HTTP, so everything that decides
 * what a row means lives here and neither caller repeats it.
 *
 * Callers keep what they alone care about: fetching rows, transactions, and writing
 * lims_sync_status back to wherever the row came from.
 */
final class InterfacingService
{
    private const FAILURE_RESULTS = ['fail', 'failed', 'failure', 'error', 'err'];

    /**
     * What the analyzer reported about the run, one column each (5.7.82, 5.7.85): set
     * from every new result, filled in on earlier ones only where empty. The lot and
     * its expiry go separately, as a pair.
     */
    private const RUN_COLUMNS = [
        'assay_name', 'instrument_model', 'instrument_serial', 'analyzer_run_id', 'analyzer_message',
        'analyzer_readings',
    ];

    /** Test tables with an assay_name column (5.7.82). */
    private const ASSAY_TABLES = ['form_vl', 'form_eid'];

    /** @var array<string, string>|null primary key column => test table name */
    private ?array $activeModules = null;
    private ?int $formId = null;
    private ?bool $autoApprove = null;
    private ?TestAttemptService $attempts = null;
    private ?TbPoolService $tbPools = null;
    private ?CustomTestAnalyzerImport $customTests = null;
    private ?InstrumentControlService $controlResults = null;

    /**
     * Resolved lazily rather than constructor-injected, so the existing call sites that
     * build this service by hand keep working unchanged.
     */
    private function attempts(): TestAttemptService
    {
        return $this->attempts ??= new TestAttemptService($this->db->connection('default'));
    }

    private function tbPools(): TbPoolService
    {
        return $this->tbPools ??= new TbPoolService($this->db->connection('default'));
    }

    private function controls(): InstrumentControlService
    {
        return $this->controlResults ??= new InstrumentControlService($this->db);
    }

    private function customTests(): CustomTestAnalyzerImport
    {
        return $this->customTests ??= new CustomTestAnalyzerImport($this->db->connection('default'));
    }

    public function __construct(
        private readonly DatabaseService $db,
        private readonly CommonService $commonService,
        private readonly UsersService $usersService,
        private readonly VlService $vlService
    ) {
    }

    /**
     * Analyzers often report the same run twice, once in copies/ml and once as a log
     * value. Where both exist for an order the copies row wins and the log row is dropped,
     * unless they are different tests of a Custom Test panel.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public function filterDuplicateUnits(array $rows): array
    {
        $grouped = [];
        $filtered = [];
        foreach ($rows as $row) {
            // Every run of a control has the same ID, so they are not one order
            if (InstrumentControlService::isControl($row)) {
                $filtered[] = $row;
                continue;
            }
            $grouped[($row['order_id'] ?? '') . '::' . ($row['test_id'] ?? '')][] = $row;
        }

        foreach ($grouped as $group) {
            $copies = [];
            foreach ($group as $row) {
                $unit = $this->unit($row);
                if (str_contains($unit, 'log')) {
                    continue;
                }
                foreach ($this->vlService->copiesPatterns as $pattern) {
                    if (str_contains($unit, $pattern)) {
                        $copies[] = $row;
                        break;
                    }
                }
            }

            $inCopies = array_merge(...array_map($this->testsOf(...), $copies));
            foreach ($group as $row) {
                if (
                    $copies !== []
                    && str_contains($this->unit($row), 'log')
                    && array_intersect($this->testsOf($row), $inCopies) !== []
                ) {
                    continue;
                }
                $filtered[] = $row;
            }
        }

        return $filtered;
    }

    /**
     * What the rows of one order are told apart by: the Custom Test result groups that
     * list the row's test, or one shared key for every other row.
     *
     * @param array<string, mixed> $row
     * @return non-empty-list<string>
     */
    private function testsOf(array $row): array
    {
        return $this->customTests()->groupsNamed($this->customTestNames($row)) ?: ['none'];
    }

    /**
     * Imports a single `orders` row.
     *
     * `synced` mirrors lims_sync_status: true means the row was dealt with (1), false
     * means it could not be applied and should be retried or reviewed (2). `updated`
     * is false when the sample already held these values, which is a no-op rather
     * than a second import, so callers do not count it as an imported result.
     *
     * `$explainMisses` looks a missed sample up a second time to tell a locked sample
     * apart from an unknown one. That second pass runs against every active test
     * table, so callers that treat both reasons the same should turn it off.
     *
     * @param array<string, mixed> $row
     * @return array{synced: bool, updated: bool, table: ?string, reason: string}
     */
    public function importResult(
        array $row,
        int $labId,
        bool $includeLocked = false,
        bool $updateModifiedTime = true,
        bool $scopeToLab = false,
        bool $explainMisses = true
    ): array {
        // First of all, so that a control never reaches a sample with the same ID.
        if (InstrumentControlService::isControl($row)) {
            $stored = $this->controls()->storeFromTool(
                $row,
                $labId,
                $scopeToLab ? InstrumentActivityService::VIA_API : InstrumentActivityService::VIA_IMPORTER
            );
            // Not counted as an imported result, because it is not the result of a patient
            return $this->outcome(
                $stored !== null,
                false,
                InstrumentControlService::TABLE,
                match ($stored) {
                    true => 'control_stored',
                    false => 'already_up_to_date',
                    null => 'control_without_id',
                }
            );
        }

        $orderId = trim((string) ($row['order_id'] ?? ''));
        $testId = trim((string) ($row['test_id'] ?? ''));

        if ($orderId === '' && $testId === '') {
            return $this->outcome(false, false, null, 'no_order_or_test_id');
        }

        $scopedLabId = $scopeToLab ? $labId : null;

        // Before the TB check: a lab can run an assay such as MTB/XDR as a Custom Test.
        $customOutcome = $this->importCustomTestResult(
            $row,
            $orderId,
            $testId,
            $labId,
            $includeLocked,
            $updateModifiedTime,
            $scopedLabId
        );
        if ($customOutcome !== null) {
            return $customOutcome;
        }

        // A TB result is only ever looked for among TB samples. The codes a GeneXpert
        // reports are often a lab's own register numbers, which a VL or EID sample can
        // carry too.
        if ($this->isTbTest($row)) {
            return $this->importTbResult(
                $row,
                $orderId,
                $testId,
                $labId,
                $includeLocked,
                $updateModifiedTime,
                $scopedLabId
            );
        }

        // An HIV-1 viral load never lands on an EID sample, for the same reason.
        $skipTables = $this->isHivViralLoadTest($row) ? ['form_eid'] : [];

        $sample = $this->findSample($orderId, $testId, $includeLocked, $scopedLabId, null, $skipTables);
        if ($sample === null) {
            $reason = $explainMisses
                ? $this->explainMiss($orderId, $testId, $includeLocked, $scopedLabId, $skipTables)
                : 'no_matching_sample';
            return $this->outcome(false, false, null, $reason);
        }

        $table = $sample['table'];
        $existing = $sample['row'];
        if ($table === 'form_generic') {
            // Its test does not list what the analyzer calls this one.
            return $this->customTestOutcome($row, (int) $existing['sample_id'], CustomTestAnalyzerSetup::UNKNOWN_TEST);
        }
        $instrument = $this->findInstrument($row['instrument_id'] ?? $row['machine_used'] ?? null, $scopedLabId);

        $data = match ($table) {
            'form_vl' => $this->buildVlData($row, $existing, $instrument, $labId),
            'form_eid' => $this->buildEidData($row, $instrument, $labId),
            'form_hepatitis' => $this->buildHepatitisData($row, $existing, $instrument, $labId),
            default => null,
        };

        if ($data === null) {
            // form_covid19 has no mapping yet, and hepatitis rows whose test type is
            // neither HBV nor HCV have nowhere to put the result.
            return $this->outcome(false, false, $table, 'unsupported_test_type');
        }

        // The assay the analyzer ran, as it names it, and the reagent lot when the
        // analyzer reports one. Programs count tests by instrument and assay for
        // reagent planning and failure rates.
        $runDetails = in_array($table, self::ASSAY_TABLES, true) ? self::storedRunDetails($row) : [];
        $data = InputSanitizer::rowWithoutTags($data) + $runDetails;

        // A result from the analyzer means the sample was tested, so it is no longer
        // rejected. The builders above already move result_status off Rejected; without
        // this the rejection flag and reason stay behind from an earlier rejection and
        // the row reads as rejected and resulted at once -- which is how the rejection
        // reports came to count samples that carry a viral load. Every manual path
        // (the result page, the bulk status grid, the file importer) already clears
        // them when a result is recorded.
        // Hepatitis keeps its result in the counts. A 0 there leaves the status as it was,
        // so it leaves the rejection too: see buildHepatitisData().
        $hepatitisCount = trim((string) ($data['hbv_vl_count'] ?? $data['hcv_vl_count'] ?? ''));
        if (trim((string) ($data['result'] ?? '')) !== '' || !in_array($hepatitisCount, ['', '0'], true)) {
            $data['is_sample_rejected'] = 'no';
            $data['reason_for_sample_rejection'] = null;
            $data['rejection_on'] = null;
        }

        if (!$updateModifiedTime) {
            unset($data['last_modified_datetime']);
        }

        // Timestamps always differ, so comparing them would make every row look changed.
        // The assay and lot are left out too: a result re-sent after the upgrade that
        // added them would otherwise read as changed, and an instrument that uploads
        // its whole history (GeneXpert "Automatic Result Upload") would archive,
        // rewrite and re-send every old row. They are filled in quietly instead.
        $ignoredKeys = array_merge(['last_modified_datetime', 'result_printed_datetime'], array_keys($runDetails));
        if (self::holdsSameValues($data, $existing, $ignoredKeys)) {
            $this->backfillRunDetails($table, $sample['primaryKey'], $existing, $runDetails);
            return $this->outcome(true, false, $table, 'already_up_to_date');
        }

        $keptReason = self::reasonToKeepRecordedResult($existing, $data, $row['added_on'] ?? null);
        if ($keptReason !== null) {
            LoggerUtility::log('info', 'Analyzer result not applied: the sample keeps the result on record', [
                'table' => $table,
                'sample' => $existing['sample_code'] ?? $existing[$sample['primaryKey']],
                'reason' => $keptReason,
                'testedAt' => $data['sample_tested_datetime'] ?? null,
            ]);
            return $this->outcome(true, false, $table, $keptReason);
        }

        // Retain the outgoing result before the instrument write replaces it. findSample()
        // guards only on `locked`, never on whether a result is already present, so an
        // instrument re-sending a corrected result silently overwrites the earlier one --
        // including a failure. Nothing is written when there is no prior result to keep.
        $testType = TestsService::getTestTypeByTable($table);
        if ($testType !== null) {
            $this->attempts()->archive(
                $testType,
                (int) $existing[$sample['primaryKey']],
                TestAttemptService::BY_INTERFACE,
                incomingTestedAt: $data['sample_tested_datetime'] ?? null
            );
        }

        $this->db->connection('default')->whereEq($sample['primaryKey'], $existing[$sample['primaryKey']]);
        $updated = $this->db->connection('default')->update($table, $data) === true;

        return $this->outcome($updated, $updated, $table, $updated ? 'updated' : 'update_failed');
    }

    /**
     * Imports a batch of rows submitted over the API and reports each one back.
     *
     * The lab is always taken from the caller's credential, never from the payload,
     * and the match is scoped to that lab. Each row commits on its own so one bad
     * row cannot roll back the rest of the run.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return list<array{id: mixed, outcome: string, limsSyncStatus: int, reason: string}>
     */
    public function importBatch(array $rows, int $labId): array
    {
        // The copies-versus-log rule can only be applied across a whole run, which is
        // why clients are asked to submit a run in one request.
        $kept = $this->filterDuplicateUnits($rows);
        $keptKeys = [];
        foreach ($kept as $row) {
            $keptKeys[$this->rowKey($row)] = true;
        }

        $report = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;

            if (!isset($keptKeys[$this->rowKey($row)])) {
                $report[] = $this->reportRow($id, 'duplicate_unit_discarded');
                continue;
            }

            try {
                $this->db->connection('default')->beginTransaction();
                $outcome = $this->importResult($row, $labId, scopeToLab: true);
                $this->db->connection('default')->commitTransaction();
            } catch (Throwable $e) {
                $this->db->connection('default')->rollbackTransaction();
                LoggerUtility::logError('Interface result import failed: ' . $e->getMessage(), [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                ]);
                $report[] = $this->reportRow($id, 'update_failed');
                continue;
            }

            $report[] = $this->reportRow($id, $outcome['reason'], $outcome['synced'], $outcome['updated']);
        }

        return $report;
    }

    /**
     * Maps an internal reason onto what the client should do with its own row.
     *
     * @return array{id: mixed, outcome: string, limsSyncStatus: int, reason: string}
     */
    private function reportRow(mixed $id, string $reason, bool $synced = false, bool $updated = false): array
    {
        // limsSyncStatus is sent explicitly so a client never has to infer it:
        // 1 dealt with, 2 will not apply, 0 leave for the next run.
        [$outcome, $syncStatus] = match (true) {
            $reason === 'update_failed' => ['retry', 0],
            $synced => [$updated ? 'accepted' : 'unchanged', 1],
            default => ['rejected', 2],
        };

        return [
            'id' => $id,
            'outcome' => $outcome,
            'limsSyncStatus' => $syncStatus,
            'reason' => $reason,
        ];
    }

    /**
     * Says why a lookup found nothing. Only runs once a row has already failed to
     * match, so the extra queries cost nothing on the happy path.
     */
    /** @param list<string> $skipTables the tables the lookup left out */
    private function explainMiss(
        string $orderId,
        string $testId,
        bool $includeLocked,
        ?int $scopedLabId,
        array $skipTables = []
    ): string {
        // Safe to report: the lookup is still lab scoped, so this can only ever
        // describe a sample the caller is entitled to see.
        if (!$includeLocked && $this->findSample($orderId, $testId, true, $scopedLabId, null, $skipTables) !== null) {
            return 'sample_locked';
        }

        // A sample that exists outside the caller's lab is recorded here and not in
        // the response. Telling the caller would turn the endpoint into an oracle for
        // whether a sample code exists anywhere in the fleet, which is enough to
        // enumerate another lab's workload one guess at a time.
        if ($scopedLabId !== null && $this->findSample($orderId, $testId, true, null, null, $skipTables) !== null) {
            $this->logOtherLabsSample($orderId, $testId, $scopedLabId);
        }

        return 'no_matching_sample';
    }

    private function logOtherLabsSample(string $orderId, string $testId, int $submittingLabId): void
    {
        LoggerUtility::logWarning('Interface result rejected: sample belongs to another lab', [
            'submittingLabId' => $submittingLabId,
            'orderId' => $orderId,
            'testId' => $testId,
        ]);
    }

    /** @param array<string, mixed> $row */
    private function rowKey(array $row): string
    {
        return (string) ($row['id'] ?? '') . '|' . ($row['order_id'] ?? '') . '|' . ($row['test_id'] ?? '');
    }

    // -----------------------------------------------------------------
    // Lookups
    // -----------------------------------------------------------------

    /**
     * Searches every active test table for the sample this result belongs to.
     *
     * With `$onlyTable` the search is confined to that table and a code that more than
     * one sample carries matches none of them: the result comes back with `ambiguous`
     * set and no row.
     *
     * @param list<string> $skipTables test tables not to look in
     * @param list<int> $customTestTypes with form_generic, only samples of these Custom Tests
     * @return array{table: string, primaryKey: string, row: array<string, mixed>|null, ambiguous?: bool}|null
     */
    private function findSample(
        string $orderId,
        string $testId,
        bool $includeLocked,
        ?int $restrictToLabId = null,
        ?string $onlyTable = null,
        array $skipTables = [],
        array $customTestTypes = []
    ): ?array {
        // NOTE: the pairing is carried over from bin/interface.php so that moving this
        // lookup did not change which samples match: sample_code gets order_id,
        // remote_sample_code gets both, lab_assigned_code gets test_id.
        //
        // Empty values are left out. Binding '' matched any sample whose code was blank,
        // and a column with no value to look for is dropped from the OR entirely.
        $codesByColumn = [
            'sample_code' => [$orderId],
            'remote_sample_code' => [$orderId, $testId],
            'lab_assigned_code' => [$testId],
        ];
        $codeMatches = [];
        foreach ($codesByColumn as $column => $values) {
            $values = array_filter(array_map('trim', $values), static fn(string $v): bool => $v !== '');
            $values = array_values(array_unique($values));
            if ($values !== []) {
                $codeMatches[$column] = $values;
            }
        }

        if ($codeMatches === []) {
            return null;
        }

        $codeConditions = [];
        $codeParams = [];
        foreach ($codeMatches as $column => $values) {
            $codeConditions[] = "$column IN (" . implode(', ', array_fill(0, count($values), '?')) . ')';
            $codeParams = [...$codeParams, ...$values];
        }

        foreach ($this->activeModules() as $primaryKey => $table) {
            if (($onlyTable !== null && $table !== $onlyTable) || in_array($table, $skipTables, true)) {
                continue;
            }

            $conditions = [];
            $params = $codeParams;

            if (!$includeLocked) {
                $conditions[] = "IFNULL(locked, 'no') = 'no'";
            }

            $conditions[] = '(' . implode(' OR ', $codeConditions) . ')';

            // Callers that cannot be trusted to only send their own samples -- anything
            // arriving over the API -- match strictly on the lab the credential belongs
            // to. A sample not yet assigned to any lab is not claimable this way: the
            // lookup matches on sample codes alone, so anything looser would let an
            // installation reach a sample by guessing a code.
            if ($restrictToLabId !== null) {
                $conditions[] = 'lab_id = ?';
                $params[] = $restrictToLabId;
            }

            if ($table === 'form_generic' && $customTestTypes !== []) {
                $conditions[] = 'test_type IN (' . implode(', ', array_fill(0, count($customTestTypes), '?')) . ')';
                $params = [...$params, ...$customTestTypes];
            }

            $conditions = implode(' AND ', $conditions);

            if ($onlyTable !== null) {
                $matches = $this->db->connection('default')->rawQuery(
                    "SELECT * FROM $table WHERE $conditions LIMIT 2",
                    $params
                ) ?: [];
                if (count($matches) > 1) {
                    return ['table' => $table, 'primaryKey' => $primaryKey, 'row' => null, 'ambiguous' => true];
                }
                return $matches === [] ? null : ['table' => $table, 'primaryKey' => $primaryKey, 'row' => $matches[0]];
            }

            $existing = $this->db->connection('default')->rawQueryOne(
                "SELECT * FROM $table WHERE $conditions",
                $params
            );

            if (!empty($existing)) {
                return ['table' => $table, 'primaryKey' => $primaryKey, 'row' => $existing];
            }
        }

        return null;
    }

    /**
     * Why an analyzer result must not replace what the sample holds, or null to apply it.
     *
     * Analyzer rows are not read once. A days-back run of bin/interface.php, a reset
     * sync marker, or a rebuilt Interface Tool database sends weeks of old runs again,
     * and each one used to be written over the sample as new: a result the lab had
     * corrected went back to the analyzer's reading, and the approver, the approval
     * time and the print date were wiped, so a report already sent out no longer
     * matched the record. A lock after a set number of days does not stop this, since
     * a replay reaches samples that are still inside that window.
     *
     * - A run older than the one on record never replaces it.
     * - A newer run is a real repeat on the analyzer and is applied. The result it
     *   replaces is retained as an attempt, as before.
     * - The same run sent again, or a run with no tested time, is applied only while
     *   no one has acted on the sample since the analyzer wrote it. Once a person has
     *   entered, approved, printed or dispatched the result, the lab owns it.
     *
     * @param array<string, mixed> $existing   The sample as stored.
     * @param array<string, mixed> $data       What the analyzer row would write.
     * @param mixed                $receivedAt When the Interface Tool stored the analyzer
     *                                         row (`added_on`), if known.
     */
    public static function reasonToKeepRecordedResult(array $existing, array $data, mixed $receivedAt = null): ?string
    {
        $incomingRun = self::moment($data['sample_tested_datetime'] ?? null);
        $recordedRun = self::moment($existing['sample_tested_datetime'] ?? null);

        if ($recordedRun === null) {
            return null;
        }
        if ($incomingRun !== null && $incomingRun < $recordedRun) {
            return 'newer_result_on_record';
        }
        if ($incomingRun !== null && $incomingRun > $recordedRun) {
            return null;
        }

        return self::labActedOnResult($existing, $data, $receivedAt) ? 'kept_lab_result' : null;
    }

    /**
     * Whether a person has acted on the sample's result since the analyzer wrote it.
     * The analyzer write clears both release dates and sets manual entry to 'no', so
     * any of these being present was done by someone afterwards.
     *
     * @param array<string, mixed> $existing
     * @param array<string, mixed> $data
     */
    private static function labActedOnResult(array $existing, array $data, mixed $receivedAt): bool
    {
        if (strtolower(trim((string) ($existing['manual_result_entry'] ?? ''))) === 'yes') {
            return true;
        }
        if (
            self::moment($existing['result_printed_datetime'] ?? null) !== null
            || self::moment($existing['result_dispatched_datetime'] ?? null) !== null
        ) {
            return true;
        }

        // The analyzer stamps approval with its own authorised time, so an approval
        // later than the authorised time it reports for this run was given by a person.
        // The tested time is no bound: the analyzer may authorise well after the run.
        // Without an authorised time, the time the Interface Tool stored the row stands
        // in for it, since the analyzer authorises before it sends. That is the weaker
        // bound: a rebuilt tool database stores old runs again with a new time, so a
        // result that was only approved can then still be replaced. Hand entry, print
        // and dispatch above still hold it. With neither time there is nothing to tell
        // the analyzer's approval from a person's, and approval alone does not count.
        $approvedAt = self::moment($existing['result_approved_datetime'] ?? null);
        $analyzerTime = self::moment($data['result_approved_datetime'] ?? null) ?? self::moment($receivedAt);

        return $approvedAt !== null && $analyzerTime !== null && $approvedAt > $analyzerTime;
    }

    /** A stored or reported date-time as a timestamp, or null when it holds no date. */
    private static function moment(mixed $value): ?int
    {
        $value = trim((string) $value);
        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return null;
        }
        $time = strtotime($value);
        return $time === false ? null : $time;
    }

    /**
     * True when the row already holds every value about to be written.
     *
     * The values built from an analyzer result are typed (3.1, 1250.0) while a row
     * reads back as strings ('3.1', '1250'), so a strict comparison never matched a
     * numeric result: every re-send was archived as a superseded attempt, rewritten
     * and queued for the STS again. Numbers are compared as numbers, everything else
     * as text.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $existing
     * @param list<string> $ignoredKeys
     */
    public static function holdsSameValues(array $data, array $existing, array $ignoredKeys = []): bool
    {
        foreach ($data as $key => $value) {
            if (in_array($key, $ignoredKeys, true)) {
                continue;
            }
            if (!array_key_exists($key, $existing)) {
                return false;
            }
            $stored = $existing[$key];
            if ($value === null || $stored === null) {
                if ($value !== $stored) {
                    return false;
                }
            } elseif (is_numeric($value) && is_numeric($stored)) {
                if ((float) $value !== (float) $stored) {
                    return false;
                }
            } elseif ((string) $value !== (string) $stored) {
                return false;
            }
        }
        return true;
    }

    /**
     * The assay as the analyzer reported it, or null. The Interface Tool keeps the
     * test identifier in test_type, and some analyzers send all of its components:
     *
     *   Abbott m2000 (ASTM)  HIV0.6ml^HIV0.6ml^392592^10004378^^F
     *   GeneXpert (HL7)      ^SSD-HRL-QUAL^^SSD-HRL-HIV1^Xpert_HIV-1 Qual^2^HIV-1^
     *
     * Kept whole, every reagent lot would read as an assay of its own. The assay is
     * the longest component with a letter in it: lot numbers, counts and one-letter
     * status flags are shorter or have none.
     */
    public static function assayName(array $row): ?string
    {
        $raw = trim((string) ($row['test_type'] ?? ''));
        if ($raw === '') {
            return null;
        }

        return AnalyzerRawText::longestName(explode('^', $raw)) ?? mb_substr($raw, 0, 255);
    }

    /**
     * The assay, reagent lot and lot expiry of the run, for form_vl and form_eid.
     * Read from the analyzer message first, which every Interface Tool version
     * sends, then the assay from test_type. The assay is always set, so a new run
     * never keeps an earlier run's; the lot only when the analyzer reported one.
     *
     * @param array<string, mixed> $row
     * @return array<string, ?string>
     */
    public static function runDetails(array $row): array
    {
        $message = AnalyzerRawText::read(
            isset($row['raw_text']) ? (string) $row['raw_text'] : null,
            (string) ($row['order_id'] ?? ''),
            (string) ($row['test_id'] ?? '')
        );

        $details = [
            'assay_name' => $message['assay'] ?? self::assayName($row),
            'instrument_model' => $message['model'],
            'instrument_serial' => $message['serial'],
            'analyzer_run_id' => $message['runId'],
            'analyzer_message' => $message['message'],
            'analyzer_readings' => $message['readings'] === []
                ? null
                : json_encode($message['readings'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ];
        if ($message['lot'] !== null) {
            $details['lot_number'] = $message['lot'];
            $details['lot_expiration_date'] = $message['lotExpiry'];
        }
        return $details;
    }

    /**
     * runDetails() as the columns hold it. A Custom Test is matched on the assay name as sent.
     *
     * @param array<string, mixed> $row
     * @return array<string, ?string>
     */
    private static function storedRunDetails(array $row): array
    {
        return InputSanitizer::withoutTags(self::runDetails($row));
    }

    /**
     * Fills in the assay and lot on a row the analyzer re-sent unchanged, each only
     * where the row has none, so nothing a user typed is replaced.
     *
     * last_modified_datetime is not touched: the result did not change, so the row is
     * not re-sorted on its account. data_sync goes back to 0 so the next results sync
     * still carries the assay and lot to the STS, which keeps its own timestamp for a
     * change to these columns alone (STS\ResultsService::RUN_DETAIL_COLUMNS).
     *
     * @param array<string, mixed> $existing
     * @param array<string, ?string> $details
     * @param ?string $testedAt when given, the run's test time, which the row must still
     *                          have when it is written: a sample reset for re-test since
     *                          it was read is another run
     * @return bool whether anything was filled in
     */
    private function backfillRunDetails(
        string $table,
        string $primaryKey,
        array $existing,
        array $details,
        ?string $testedAt = null
    ): bool {
        $db = $this->db->connection('default');
        $id = $existing[$primaryKey];
        $sameRun = $testedAt === null ? '' : ' AND sample_tested_datetime = ?';
        $runParams = $testedAt === null ? [] : [$testedAt];
        $filled = false;

        // Each column only where the row has none, in one statement; the row is
        // matched only while one of them is still empty.
        $fill = array_filter(
            array_intersect_key($details, array_flip(self::RUN_COLUMNS)),
            static fn(?string $value, string $column): bool => $value !== null
                && trim((string) ($existing[$column] ?? '')) === '',
            ARRAY_FILTER_USE_BOTH
        );
        if ($fill !== []) {
            // A JSON column cannot be compared with ''.
            $empty = static fn(string $column): string => $column === 'analyzer_readings'
                ? "`$column` IS NULL"
                : "(`$column` IS NULL OR `$column` = '')";
            $set = array_map(
                static fn(string $column): string => "`$column` = IF({$empty($column)}, ?, `$column`)",
                array_keys($fill)
            );
            $db->rawQuery(
                "UPDATE `$table` SET " . implode(', ', $set) . ", data_sync = 0
                  WHERE `$primaryKey` = ?
                    AND (" . implode(' OR ', array_map($empty, array_keys($fill))) . ")$sameRun",
                [...array_values($fill), $id, ...$runParams]
            );
            $filled = $db->count > 0;
        }

        // A lot and its expiry go in as a pair, and only where the row has neither,
        // checked in the same statement that writes them: never a lot next to an
        // expiry, or an expiry next to a lot, from somewhere else.
        if (
            ($details['lot_number'] ?? null) !== null
            && trim((string) ($existing['lot_number'] ?? '')) === ''
            && trim((string) ($existing['lot_expiration_date'] ?? '')) === ''
        ) {
            $db->rawQuery(
                "UPDATE `$table` SET lot_number = ?, lot_expiration_date = ?, data_sync = 0
                  WHERE `$primaryKey` = ? AND (lot_number IS NULL OR lot_number = '')
                    AND lot_expiration_date IS NULL$sameRun",
                [$details['lot_number'], $details['lot_expiration_date'] ?? null, $id, ...$runParams]
            );
            $filled = $db->count > 0 || $filled;
        }

        return $filled;
    }

    /**
     * Fills in the assay and lot of results imported before they were recorded, from
     * the Interface Tool's stored copies of them (its orders rows, raw_text included).
     * Only the run each row was saved from is filled: the sample's current result when
     * its test time is the run's, or the archived attempt with that test time when the
     * sample was re-tested since. Nothing a user entered is replaced.
     *
     * Samples are found by the codes importResult() matches on, locked ones included,
     * and told apart by the run's test time. They are looked up a batch at a time and
     * on one indexed column per query: run per row, the OR across the code columns
     * scanned form_eid once for every result that was not an EID.
     *
     * @param list<array<string, mixed>> $rows Interface Tool orders rows
     * @param int $labId the lab the Interface Tool belongs to: only its samples are
     *                   looked at, as importResult() saves its results under it
     * @return array<int, string> per row, by its index: 'filled', 'filled_attempt',
     *         'nothing_to_read', 'no_sample', 'no_test_time', 'other_run', 'ambiguous'
     *         or 'already_recorded'
     */
    public function backfillFromStoredResults(array $rows, int $labId): array
    {
        $outcomes = [];
        $pending = [];
        foreach ($rows as $index => $row) {
            $details = array_filter(self::storedRunDetails($row), static fn(?string $value): bool => $value !== null);
            if ($this->isTbTest($row)) {
                $outcomes[$index] = 'no_sample';
            } elseif ($details === []) {
                $outcomes[$index] = 'nothing_to_read';
            } else {
                // The test time as importResult() saved it in sample_tested_datetime.
                $testedAt = trim((string) ($row['result_accepted_date_time'] ?? ''));
                $pending[$index] = [
                    'orderId' => trim((string) ($row['order_id'] ?? '')),
                    'testId' => trim((string) ($row['test_id'] ?? '')),
                    'testedAt' => substr(str_replace('T', ' ', $testedAt), 0, 19),
                    'details' => $details,
                    'hivViralLoad' => $this->isHivViralLoadTest($row),
                ];
            }
        }
        if ($pending === []) {
            return $outcomes;
        }

        $samples = [];
        foreach ($this->activeModules() as $primaryKey => $table) {
            if (in_array($table, self::ASSAY_TABLES, true)) {
                $samples[$table] = [
                    'primaryKey' => $primaryKey,
                    'byCode' => $this->samplesByCode(
                        $table,
                        $primaryKey,
                        $labId,
                        array_column($pending, 'orderId'),
                        array_column($pending, 'testId')
                    ),
                ];
            }
        }

        foreach ($pending as $index => $result) {
            // Every sample in every module the codes name: which one the message
            // belongs to is settled by the run's test time, and more than one with a
            // run at that time is no answer. An HIV-1 viral load is never an EID's.
            $candidates = [];
            foreach ($samples as $table => ['primaryKey' => $primaryKey, 'byCode' => $byCode]) {
                if ($table === 'form_eid' && $result['hivViralLoad']) {
                    continue;
                }
                $matches = [];
                foreach (
                    [
                        ['sample_code', $result['orderId']],
                        ['remote_sample_code', $result['orderId']],
                        ['remote_sample_code', $result['testId']],
                        ['lab_assigned_code', $result['testId']],
                    ] as [$column, $code]
                ) {
                    $matches += $byCode[$column][self::codeKey($code)] ?? [];
                }
                foreach ($matches as $row) {
                    $candidates[] = ['table' => $table, 'primaryKey' => $primaryKey, 'row' => $row];
                }
            }
            $outcomes[$index] = $this->backfillRun($candidates, $result['testedAt'], $result['details']);
        }

        ksort($outcomes);
        return $outcomes;
    }

    /**
     * Fills the run among these samples that has this test time: the sample's current
     * result, or a run archived at a re-test. When more than one sample has a run at
     * that time the message is no answer, and nothing is filled.
     *
     * @param list<array{table: string, primaryKey: string, row: array<string, mixed>}> $candidates
     * @param array<string, string> $details
     * @return string 'filled', 'filled_attempt', 'already_recorded', 'other_run',
     *                'ambiguous', 'no_sample' or 'no_test_time'
     */
    private function backfillRun(array $candidates, string $testedAt, array $details): string
    {
        if ($candidates === []) {
            return 'no_sample';
        }
        if ($testedAt === '') {
            return 'no_test_time';
        }

        $runs = [];
        foreach ($candidates as $candidate) {
            $isCurrent = (string) ($candidate['row']['sample_tested_datetime'] ?? '') === $testedAt;
            $archived = (int) ($this->db->connection('default')->rawQueryOne(
                'SELECT COUNT(*) AS n FROM test_result_attempts
                  WHERE form_table = ? AND record_id = ? AND sample_tested_datetime = ?',
                [$candidate['table'], $candidate['row'][$candidate['primaryKey']], $testedAt]
            )['n'] ?? 0) > 0;
            // The current result and an archived copy of it are one run.
            if ($isCurrent || $archived) {
                $runs[] = $candidate + ['isCurrent' => $isCurrent];
            }
        }
        if ($runs === []) {
            return 'other_run';
        }
        if (count($runs) > 1) {
            return 'ambiguous';
        }

        ['table' => $table, 'primaryKey' => $primaryKey, 'row' => $row, 'isCurrent' => $isCurrent] = $runs[0];
        $filled = $isCurrent && $this->backfillRunDetails($table, $primaryKey, $row, $details, $testedAt);
        // The archived copy too: the run may have been archived at a re-test since the
        // row was read, even between the writes above.
        $filledAttempt = $this->backfillAttempt($table, (int) $row[$primaryKey], $testedAt, $details);
        return match (true) {
            $filled => 'filled',
            $filledAttempt => 'filled_attempt',
            default => 'already_recorded',
        };
    }

    /**
     * The samples any of these codes could name, by the column and code that names
     * them, the pairing importResult() uses: sample_code gets order IDs,
     * remote_sample_code both, lab_assigned_code test IDs. One query per column so
     * each uses its own index.
     *
     * @param list<string> $orderIds
     * @param list<string> $testIds
     * @return array<string, array<string, array<int|string, array<string, mixed>>>>
     *         column => code key => primary key => row
     */
    private function samplesByCode(
        string $table,
        string $primaryKey,
        int $labId,
        array $orderIds,
        array $testIds
    ): array {
        $codes = static fn(array $values): array => array_values(array_unique(array_filter(
            $values,
            static fn(string $value): bool => $value !== ''
        )));
        $byColumn = [
            'sample_code' => $codes($orderIds),
            'remote_sample_code' => $codes([...$orderIds, ...$testIds]),
            'lab_assigned_code' => $codes($testIds),
        ];

        $byCode = [];
        foreach ($byColumn as $column => $values) {
            if ($values === []) {
                continue;
            }
            $rows = $this->db->connection('default')->rawQuery(
                "SELECT `$primaryKey`, sample_code, remote_sample_code, lab_assigned_code,
                        sample_tested_datetime, lot_number, lot_expiration_date,
                        " . implode(', ', self::RUN_COLUMNS) . "
                   FROM `$table`
                  WHERE lab_id = ?
                    AND `$column` IN (" . implode(', ', array_fill(0, count($values), '?')) . ')',
                [$labId, ...$values]
            ) ?: [];
            foreach ($rows as $row) {
                $byCode[$column][self::codeKey((string) $row[$column])][$row[$primaryKey]] = $row;
            }
        }
        return $byCode;
    }

    /**
     * A code compared at least as loosely as the tables' collations compare it: case,
     * accents and trailing spaces ignored. The query already chose the samples and
     * the test time picks the run, so this only has to never miss one.
     */
    private static function codeKey(string $code): string
    {
        $code = rtrim($code);
        if (class_exists(Normalizer::class)) {
            $decomposed = Normalizer::normalize($code, Normalizer::FORM_D);
            $code = is_string($decomposed) ? (preg_replace('/\p{Mn}/u', '', $decomposed) ?? $code) : $code;
        }
        return mb_strtolower($code);
    }

    /**
     * The same for a run archived when the sample was re-tested. The attempt keeps
     * the lot in its own columns and the assay in its snapshot of the row.
     *
     * @param array<string, string> $details
     */
    private function backfillAttempt(string $table, int $recordId, string $testedAt, array $details): bool
    {
        $db = $this->db->connection('default');
        $match = 'form_table = ? AND record_id = ? AND sample_tested_datetime = ?';
        $filled = false;

        // In the snapshot of the row, each as the row itself would hold it (the
        // readings as their JSON text). JSON null reads back as the string 'null'.
        foreach (self::RUN_COLUMNS as $column) {
            if (!isset($details[$column])) {
                continue;
            }
            $path = "$.row.$column";
            $db->rawQuery(
                "UPDATE test_result_attempts
                    SET attempt_data = JSON_SET(attempt_data, '$path', ?)
                  WHERE $match AND JSON_VALID(attempt_data)
                    AND IFNULL(JSON_UNQUOTE(JSON_EXTRACT(attempt_data, '$path')), 'null') IN ('null', '')",
                [$details[$column], $table, $recordId, $testedAt]
            );
            $filled = $db->count > 0 || $filled;
        }

        if (isset($details['lot_number'])) {
            $db->rawQuery(
                "UPDATE test_result_attempts SET lot_number = ?, lot_expiration_date = ?
                  WHERE $match AND (lot_number IS NULL OR lot_number = '') AND lot_expiration_date IS NULL",
                [$details['lot_number'], $details['lot_expiration_date'] ?? null, $table, $recordId, $testedAt]
            );
            $filled = $db->count > 0 || $filled;
        }

        return $filled;
    }

    /**
     * Resolves the instrument from the machine name the analyzer reported, falling
     * back to the configured machine aliases. Carries the approver and reviewer
     * defaults plus the detection limits used to interpret the result.
     *
     * Two labs of one server can give their instruments the same name. With
     * `$restrictToLabId` only an instrument of that lab is used: the limits or the
     * approver of another lab's instrument would change the result.
     *
     * @return array<string, mixed>|null
     */
    private function findInstrument(mixed $machineName, ?int $restrictToLabId = null): ?array
    {
        $labCondition = $restrictToLabId === null ? '' : ' AND instruments.lab_id = ?';
        $labParams = $restrictToLabId === null ? [] : [$restrictToLabId];

        // Names are stored HTML-encoded, but the LIS API hands them out decoded and
        // the interfacing tool sends them back as typed: match either form.
        $encodedName = is_scalar($machineName)
            ? htmlspecialchars((string) $machineName, ENT_NOQUOTES)
            : $machineName;

        $instrument = $this->db->connection('default')->rawQueryOne(
            'SELECT * FROM instruments WHERE instruments.machine_name IN (?, ?)' . $labCondition,
            [$machineName, $encodedName, ...$labParams]
        );

        if (empty($instrument)) {
            $instrument = $this->db->connection('default')->rawQueryOne(
                'SELECT * FROM instruments
                    INNER JOIN instrument_machines ON instruments.instrument_id = instrument_machines.instrument_id
                    WHERE instrument_machines.config_machine_name IN (?, ?)' . $labCondition,
                [$machineName, $encodedName, ...$labParams]
            );
        }

        return empty($instrument) ? null : $instrument;
    }

    // -----------------------------------------------------------------
    // Per module mapping
    // -----------------------------------------------------------------

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $existing
     * @param array<string, mixed>|null $instrument
     * @return array<string, mixed>
     */
    private function buildVlData(array $row, array $existing, ?array $instrument, int $labId): array
    {
        $lowerLimit = $instrument['lower_limit'] ?? null;
        $result = null;
        $logVal = null;
        $absVal = null;
        $absDecimalVal = null;
        $txtVal = null;
        $resultStatus = null;

        if (!empty($row['results'])) {
            $result = trim(str_ireplace(['cp/ml', 'copies/ml'], '', (string) $row['results']));

            if ($result == '-1.00' || $result == 'BT') {
                $result = 'Target Not Detected';
            } elseif (strtolower($result) == 'detected' && !empty($lowerLimit)) {
                $result = "< $lowerLimit";
            }

            if ($result !== '' && $result !== '0' && !in_array(strtolower($result), self::FAILURE_RESULTS)) {
                $interpreted = $this->vlService->interpretViralLoadResult(
                    $result,
                    trim((string) $row['test_unit']),
                    $instrument['low_vl_result_text'] ?? null
                );

                if (!empty($interpreted)) {
                    $logVal = $interpreted['logVal'];
                    $result = $interpreted['result'] ?? $interpreted['txtVal'];
                    $absDecimalVal = $interpreted['absDecimalVal'];
                    $absVal = $interpreted['absVal'];
                    $txtVal = $interpreted['txtVal'];
                    $resultStatus = $interpreted['resultStatus'] ?? ACCEPTED;
                }
            }
        }

        // Nothing to approve if there is no result, and approval stays manual unless
        // the instance has opted into auto approval.
        if (empty($result) || !$this->autoApprove()) {
            $resultStatus = PENDING_APPROVAL;
        }

        $data = [
            'lab_id' => $labId,
            'instrument_id' => $instrument['instrument_id'] ?? null,
            'tested_by' => $this->usersService->getOrCreateUser($this->testerName($row), labId: $labId),
            'result_approved_by' => $this->instrumentUser($instrument, 'approved_by', 'vl'),
            'result_approved_datetime' => $row['authorised_date_time'],
            'result_reviewed_by' => $this->instrumentUser($instrument, 'reviewed_by', 'vl'),
            'result_reviewed_datetime' => $row['authorised_date_time'],
            'sample_tested_datetime' => $row['result_accepted_date_time'],
            'result_value_log' => $logVal,
            'result_value_absolute' => $absVal,
            'result_value_absolute_decimal' => $absDecimalVal,
            'result_value_text' => $txtVal,
            'result' => $result,
            'result_status' => $resultStatus ?? ACCEPTED,
            'vl_test_platform' => $instrument['machine_name'] ?? $row['machine_used'],
            'manual_result_entry' => 'no',
            'import_machine_file_name' => 'interface',
            'result_printed_datetime' => null,
            'result_dispatched_datetime' => null,
            'last_modified_datetime' => DateUtility::getCurrentDateTime(),
            'data_sync' => 0,
        ];

        // Cameroon carries a CV number in the raw ASTM text, keyed by sample code.
        if ($this->formId() === CAMEROON && !empty($row['raw_text'])) {
            $pattern = '/' . preg_quote((string) $existing['sample_code'], '/') . '\^CV\s+(\d+)/i';
            $data['cv_number'] = preg_match($pattern, (string) $row['raw_text'], $matches) ? trim($matches[1]) : null;
        }

        if (in_array(strtolower((string) $result), ['failed', 'fail', 'invalid', 'inconclusive'])) {
            $data['result_status'] = TEST_FAILED;
        }

        // Analyzers report a unit alongside the result and the interpretation follows it,
        // so a mislabelled unit turns into an impossible copies figure. Drop what cannot
        // be true before it reaches the table.
        $data = $this->vlService->sanitizeResultColumnsForWrite($data, 'interfacing');

        $data['vl_result_category'] = $this->vlService->getVLResultCategory($data['result_status'], $data['result']);
        if ($data['vl_result_category'] == 'failed' || $data['vl_result_category'] == 'invalid') {
            $data['result_status'] = TEST_FAILED;
        } elseif ($data['vl_result_category'] == 'rejected') {
            $data['result_status'] = REJECTED;
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $instrument
     * @return array<string, mixed>
     */
    private function buildEidData(array $row, ?array $instrument, int $labId): array
    {
        $result = null;
        if (trim((string) $row['results']) !== '') {
            $reported = strtolower((string) $row['results']);
            $result = EidService::interpretEidResult($row['results']) ?? $reported;
        }

        $data = [
            'lab_id' => $labId,
            'tested_by' => $this->eidTester($row, $labId),
            'instrument_id' => $instrument['instrument_id'] ?? null,
            'result_approved_datetime' => $row['authorised_date_time'],
            'sample_tested_datetime' => $row['result_accepted_date_time'],
            'result' => $result,
            'eid_test_platform' => $row['machine_used'],
            'result_status' => $this->autoApprove() ? ACCEPTED : PENDING_APPROVAL,
            'manual_result_entry' => 'no',
            'result_approved_by' => $this->instrumentUser($instrument, 'approved_by', 'eid'),
            'result_reviewed_by' => $this->instrumentUser($instrument, 'reviewed_by', 'eid'),
            'result_printed_datetime' => null,
            'result_dispatched_datetime' => null,
            'last_modified_datetime' => DateUtility::getCurrentDateTime(),
            'data_sync' => 0,
        ];

        // Nothing to approve if there is no result -- the same rule the viral
        // load branch above states, which this one was missing. bin/interface.php
        // pulls an order on the Interface Tool's own ready flag alone, never on
        // the result being present, so a row flagged ready with an unparsed
        // result reaches here with $result null. Auto-approval then stamped
        // Accepted on a sample holding nothing, which is how the EID grids came
        // to carry accepted samples with no result while viral load stayed clean.
        //
        // The status is dropped from the payload rather than lowered: an order
        // that reports no result says nothing about where the sample got to, so
        // whatever status the lab already recorded stands.
        if (trim((string) $result) === '') {
            unset($data['result_status']);
        }

        return $data;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $existing
     * @param array<string, mixed>|null $instrument
     * @return array<string, mixed>|null null when the sample is neither HBV nor HCV
     */
    private function buildHepatitisData(array $row, array $existing, ?array $instrument, int $labId): ?array
    {
        $testType = strtolower((string) $existing['hepatitis_test_type']);
        if ($testType === 'hbv') {
            $resultField = 'hbv_vl_count';
            $otherField = 'hcv_vl_count';
        } elseif ($testType === 'hcv') {
            $resultField = 'hcv_vl_count';
            $otherField = 'hbv_vl_count';
        } else {
            return null;
        }

        // The count is stored without its unit, as the result-file import stores it.
        // The interpreter drops copy units but not IU/mL, so "1500 IU/mL" was kept as
        // text, and a bare "1500" had the unit added back. Readers compare the stored
        // value as a number: the Rwanda DHIS2 send read "1500 IU/mL" as not detected.
        // A log unit keeps its "Log", which tells the interpreter how to read the value,
        // and a prefixed unit such as kIU/mL is left whole.
        $iuPerMl = '~\s*(?<![a-z])(IU|UI)\s*/\s*ml\b~i';
        $reported = trim((string) preg_replace($iuPerMl, '', (string) $row['results']));
        $unit = trim((string) preg_replace($iuPerMl, '', (string) $row['test_unit']));

        $result = null;
        $interpretedStatus = null;
        if ($reported !== '') {
            $interpreted = $this->vlService->interpretViralLoadResult(
                $reported,
                $unit,
                $instrument['low_vl_result_text'] ?? null
            );
            // The interpreter reads nothing in "0", which the analyzer did report.
            $result = $interpreted['result'] ?? $reported;
            // Invalid, Failed or Error come back as TEST_FAILED, as in the VL branch.
            $interpretedStatus = $interpreted['resultStatus'] ?? null;
        }

        $data = [
            'lab_id' => $labId,
            'instrument_id' => $instrument['instrument_id'] ?? null,
            'tested_by' => $this->usersService->getOrCreateUser($row['tested_by'], labId: $labId),
            'result_approved_datetime' => $row['authorised_date_time'],
            'sample_tested_datetime' => $row['result_accepted_date_time'],
            $resultField => $result,
            $otherField => null,
            'hepatitis_test_platform' => $row['machine_used'],
            'result_status' => $this->autoApprove() ? ACCEPTED : PENDING_APPROVAL,
            'manual_result_entry' => 'no',
            'result_approved_by' => $this->instrumentUser($instrument, 'approved_by', 'hepatitis'),
            'result_reviewed_by' => $this->instrumentUser($instrument, 'reviewed_by', 'hepatitis'),
            'result_printed_datetime' => null,
            'result_dispatched_datetime' => null,
            'last_modified_datetime' => DateUtility::getCurrentDateTime(),
            'data_sync' => 0,
        ];

        if ($interpretedStatus === TEST_FAILED) {
            // A failed run is Test Failed whatever the approval setting.
            $data['result_status'] = TEST_FAILED;
        } elseif (in_array(trim((string) $result), ['', '0'], true)) {
            // As in the EID branch: no result means nothing to approve, and the
            // status the lab already recorded stands. A bare 0 is no count either,
            // as the VL branch reads it; the 0 is still stored as reported.
            unset($data['result_status']);
        }

        return $data;
    }

    // -----------------------------------------------------------------
    // Custom Tests
    // -----------------------------------------------------------------

    /**
     * The outcome for a result of a Custom Test, or null when this row is not one:
     * no active Custom Test lists the analyzer's name for the test. A result that is
     * one is looked for among the samples of those tests only, never matched on its
     * code to a sample of another test.
     *
     * @param array<string, mixed> $row
     * @return array{synced: bool, updated: bool, table: ?string, reason: string}|null
     */
    private function importCustomTestResult(
        array $row,
        string $orderId,
        string $testId,
        int $labId,
        bool $includeLocked,
        bool $updateModifiedTime,
        ?int $scopedLabId
    ): ?array {
        $names = $this->customTestNames($row);
        $testTypes = $this->customTests()->testTypesNamed($names);
        if ($testTypes === []) {
            return null;
        }

        // Locked samples too: one can be the sample this result is for, and then it
        // must not go to another sample or another test where the code repeats.
        $sample = $this->findSample(
            $orderId,
            $testId,
            true,
            $scopedLabId,
            'form_generic',
            customTestTypes: $testTypes
        );
        if ($sample === null) {
            if (
                $scopedLabId !== null
                && $this->findSample($orderId, $testId, true, null, 'form_generic', customTestTypes: $testTypes)
            ) {
                $this->logOtherLabsSample($orderId, $testId, $scopedLabId);
            }
            return $this->outcome(false, false, null, 'no_matching_sample');
        }
        if ($sample['row'] === null) {
            return $this->outcome(false, false, 'form_generic', 'ambiguous_sample');
        }

        $sampleId = (int) $sample['row']['sample_id'];
        $instrument = $this->findInstrument($row['instrument_id'] ?? $row['machine_used'] ?? null, $scopedLabId);
        // An analyzer InteLIS does not know is named as it names itself, as plain text.
        $platform = $instrument['machine_name']
            ?? mb_substr(trim(strip_tags((string) ($row['machine_used'] ?? ''))), 0, 255);
        $details = self::storedRunDetails($row);
        // Called once the result can be recorded, so a refused one adds no user.
        $testedBy = fn(): mixed => $this->usersService->getOrCreateUser($this->testerName($row), labId: $labId);
        $reason = $this->customTests()->record(
            $sampleId,
            $orderId,
            $testId,
            $names,
            trim((string) ($row['results'] ?? '')),
            trim((string) ($row['test_unit'] ?? '')),
            $this->testedAt($row),
            $testedBy,
            [
                'testing_platform' => $platform === '' ? null : $platform,
                'kit_lot_no' => $details['lot_number'] ?? null,
                'kit_expiry_date' => $details['lot_expiration_date'] ?? null,
            ],
            [
                'instrument_id' => isset($instrument['instrument_id']) ? (string) $instrument['instrument_id'] : null,
                'test_platform' => $platform === '' ? null : $platform,
                'manual_result_entry' => 'no',
                'import_machine_file_name' => 'interface',
            ],
            $labId,
            $updateModifiedTime,
            $scopedLabId,
            $includeLocked
        );
        return $this->customTestOutcome($row, $sampleId, $reason);
    }

    /**
     * The analyzer's names for the test this row is of, as far as a Custom Test lists
     * them. The test code names one test of a panel, so it goes before the assay in
     * the message, which can name the whole panel.
     *
     * @param array<string, mixed> $row
     * @return list<string> empty when no active Custom Test lists one
     */
    private function customTestNames(array $row): array
    {
        if (!in_array('form_generic', $this->activeModules(), true) || !$this->customTests()->isSetUp()) {
            return [];
        }
        $code = trim((string) ($row['test_type'] ?? ''));
        $names = array_values(array_filter(array_map('trim', [$code, ...explode('^', $code)])));
        if ($this->customTests()->testTypesNamed($names) !== []) {
            return $names;
        }
        $names = array_values(array_filter([(string) self::runDetails($row)['assay_name']]));
        return $this->customTests()->testTypesNamed($names) === [] ? [] : $names;
    }

    /**
     * A result left for the lab is logged with the analyzer's name for the test and
     * its unit, which is what the lab has to add to the Custom Test. A value the test
     * does not list is logged too, but then without the sample it belongs to.
     *
     * @param array<string, mixed> $row
     * @return array{synced: bool, updated: bool, table: ?string, reason: string}
     */
    private function customTestOutcome(array $row, int $sampleId, string $reason): array
    {
        $synced = in_array($reason, ['updated', 'already_up_to_date', 'newer_result_on_record'], true);
        if (!$synced) {
            LoggerUtility::log('info', 'Analyzer result not recorded on a Custom Test', [
                'reason' => $reason,
                'analyzerTest' => $row['test_type'] ?? null,
                'analyzerUnit' => $row['test_unit'] ?? null,
            ] + ($reason === CustomTestAnalyzerSetup::UNKNOWN_RESULT
                ? ['analyzerResult' => mb_substr((string) ($row['results'] ?? ''), 0, 60)]
                : ['sampleId' => $sampleId]));
        }
        return $this->outcome($synced, $reason === 'updated', 'form_generic', $reason);
    }

    // -----------------------------------------------------------------
    // TB (GeneXpert MTB/RIF and MTB/RIF Ultra)
    // -----------------------------------------------------------------

    /**
     * The MTB/RIF Ultra results the per-test result form offers, exactly as it
     * lists them (app/tb/results/forms/update-rwanda.php and the request forms).
     * A result the form cannot show is not written.
     */
    private const PER_TEST_FORM_ULTRA_RESULTS = [
        'MTB not detected',
        'MTB detected TRACE/RIF indeterminate',
        'MTB Detected Very Low/RIF not detected',
        'MTB Detected Very Low/RIF detected',
        'MTB Detected Low/RIF not detected',
        'MTB Detected Low/RIF detected',
        'MTB Detected Medium/RIF Not Detected',
        'MTB Detected Medium/RIF Detected',
        'MTB Detected High/RIF Not Detected',
        'MTB Detected High/RIF Detected',
        'No result/ invalid',
    ];

    private const PER_TEST_FORM_ULTRA_TEST_TYPE = 'MTB/ RIF Ultra';

    /** @var array<string, int>|null Xpert code (N, T, TI, RR, TT, I) => r_tb_results id */
    private ?array $xpertResultIds = null;
    private ?bool $releaseNegativePools = null;

    /** @param array<string, mixed> $row */
    private function isTbTest(array $row): bool
    {
        // UV2 and MTBXDR are the host test codes GeneXpert ships with; over HL7 the
        // assay name comes through instead ("MTB-RIF_ULTRA").
        return preg_match('/UV2|MTB|XDR/i', (string) ($row['test_type'] ?? '')) === 1;
    }

    /**
     * Whether the analyzer ran an HIV-1 viral load, a quantitative test. The assay
     * from its message or test code says so in one of these ways, and is not a
     * qualitative one ("Xpert_HIV-1 Qual", Roche HI2QLD):
     *
     *   names HIV and a viral load    "Xpert_HIV-1 Viral Load", "HIV-1_VL"
     *   names HIV and Quant           "Aptima HIV-1 Quant Dx"
     *   Abbott m2000 sample volume    HIV0.6ml, HIV1.0mlDBS
     *   Roche CAP/CTM HIV-1           HI2CAP, "CAP/CTM HIV-1"
     *
     * An assay that says none of this is matched in every module as before.
     *
     * @param array<string, mixed> $row
     */
    private function isHivViralLoadTest(array $row): bool
    {
        $message = AnalyzerRawText::read(
            isset($row['raw_text']) ? (string) $row['raw_text'] : null,
            (string) ($row['order_id'] ?? ''),
            (string) ($row['test_id'] ?? '')
        );
        foreach ([$message['assay'], (string) ($row['test_type'] ?? '')] as $assay) {
            $assay = (string) $assay;
            if (preg_match('/qual|HI2QLD/i', $assay) === 1) {
                return false;
            }
            $hivViralLoad = preg_match('/HIV/i', $assay) === 1
                && preg_match('/viral\s*load|(?<![a-z])VL(?![a-z])|quant/i', $assay) === 1;
            $abbottVolume = preg_match('/HIV-?1?\s*\d+(\.\d+)?\s*ml/i', $assay) === 1;
            $rocheCapCtm = preg_match('/HI2CAP|CAP\s*\/\s*CTM\s*HIV/i', $assay) === 1;
            if ($hivViralLoad || $abbottVolume || $rocheCapCtm) {
                return true;
            }
        }
        return false;
    }

    /**
     * What an MTB/RIF or MTB/RIF Ultra result says, read from what the Interfacing
     * Tool stores: the first outcome that has a value as the result ("DETECTED LOW",
     * "MTB Trace DETECTED", "NOT DETECTED", "ERROR") and the rest in the notes
     * ("RIF Resistance NOT DETECTED").
     *
     * null when the result cannot be read. A detected result without its rifampicin
     * reading is one of them: rows stored before Interfacing Tool 4.7.0 carry no
     * notes, and a guess at resistance is worse than a result entered by hand.
     *
     * @return array{mtb: 'not_detected'|'detected'|'trace'|'invalid', level: ?string, rif: ?string}|null
     */
    public static function readXpertMtbRif(mixed $result, mixed $notes): ?array
    {
        $value = strtoupper(trim((string) preg_replace('/\s+/', ' ', (string) $result)));

        if ($value === 'NOT DETECTED') {
            return ['mtb' => 'not_detected', 'level' => null, 'rif' => null];
        }
        if ($value === 'MTB TRACE DETECTED' || $value === 'TRACE DETECTED') {
            // Ultra cannot read rifampicin resistance on a trace result.
            return ['mtb' => 'trace', 'level' => null, 'rif' => 'indeterminate'];
        }
        if (in_array($value, ['ERROR', 'INVALID', 'NO RESULT', 'FAILED', 'FAIL'], true)) {
            return ['mtb' => 'invalid', 'level' => null, 'rif' => null];
        }
        if (preg_match('/^DETECTED(?: (VERY LOW|LOW|MEDIUM|HIGH))?$/', $value, $detected) !== 1) {
            return null;
        }
        if (preg_match('/RIF RESISTANCE (NOT DETECTED|INDETERMINATE|DETECTED)\b/i', (string) $notes, $rif) !== 1) {
            return null;
        }

        return [
            'mtb' => 'detected',
            'level' => isset($detected[1]) ? ucwords(strtolower($detected[1])) : null,
            'rif' => str_replace(' ', '_', strtolower($rif[1])),
        ];
    }

    /**
     * The result as the per-test form lists it, or null when the form has no entry
     * for it (MTB detected with rifampicin resistance indeterminate, or no level).
     *
     * @param array{mtb: string, level: ?string, rif: ?string} $reading
     */
    public static function perTestFormUltraResult(array $reading): ?string
    {
        $wanted = match ($reading['mtb']) {
            'not_detected' => 'MTB not detected',
            'trace' => 'MTB detected TRACE/RIF indeterminate',
            'invalid' => 'No result/ invalid',
            default => match (true) {
                $reading['level'] === null => null,
                $reading['rif'] === 'not_detected' => "MTB Detected {$reading['level']}/RIF not detected",
                $reading['rif'] === 'detected' => "MTB Detected {$reading['level']}/RIF detected",
                default => null,
            },
        };
        if ($wanted === null) {
            return null;
        }

        // The form's own wording, whose capitalisation varies from line to line.
        foreach (self::PER_TEST_FORM_ULTRA_RESULTS as $listed) {
            if (strcasecmp($listed, $wanted) === 0) {
                return $listed;
            }
        }
        return null;
    }

    /**
     * The Xpert code the single-result forms record (r_tb_results, result_type x-pert).
     *
     * @param array{mtb: string, level: ?string, rif: ?string} $reading
     */
    public static function xpertResultCode(array $reading): ?string
    {
        return match ($reading['mtb']) {
            'not_detected' => 'N',
            'trace' => 'TT',
            'invalid' => 'I',
            default => match ($reading['rif']) {
                'not_detected' => 'T',
                'indeterminate' => 'TI',
                'detected' => 'RR',
                default => null,
            },
        };
    }

    /**
     * The sample codes in a pooled run whose sample ID lists its members, separated
     * by commas. A pool made in a TB batch is named by its pool code instead (see
     * TbPoolService).
     *
     * @return list<string>
     */
    public static function poolMembers(string $orderId): array
    {
        $members = array_filter(array_map('trim', explode(',', $orderId)), static fn(string $m): bool => $m !== '');
        return array_values(array_unique($members));
    }

    /**
     * @param array<string, mixed> $row
     * @return array{synced: bool, updated: bool, table: ?string, reason: string}
     */
    private function importTbResult(
        array $row,
        string $orderId,
        string $testId,
        int $labId,
        bool $includeLocked,
        bool $updateModifiedTime,
        ?int $scopedLabId
    ): array {
        if (!in_array('form_tb', $this->activeModules(), true)) {
            return $this->outcome(false, false, null, 'unsupported_test_type');
        }

        // MTB/XDR reports one outcome per drug, and neither result form has a place
        // for most of them yet.
        if (stripos((string) ($row['test_type'] ?? ''), 'XDR') !== false) {
            return $this->outcome(false, false, 'form_tb', 'unsupported_tb_test');
        }

        $reading = self::readXpertMtbRif($row['results'] ?? null, $row['notes'] ?? null);
        if ($reading === null) {
            return $this->outcome(false, false, 'form_tb', 'unreadable_tb_result');
        }

        $runId = $orderId !== '' ? $orderId : $testId;
        $poolRows = TbPoolService::isPoolCode($runId) ? $this->tbPools()->samplesInPool($runId, $scopedLabId) : [];
        $batchPool = $poolRows !== [];
        // A pool code is never a sample's code. If one sample carries it anyway, the
        // run could be either, and neither is written.
        if ($batchPool && $this->findSample($runId, $runId, true, $scopedLabId, 'form_tb') !== null) {
            return $this->outcome(false, false, 'form_tb', 'pool_code_ambiguous');
        }
        // A cartridge holds at most four samples. More under one code means two pools
        // came to share it, and which samples were in this run cannot be told.
        if (count($poolRows) > TbPoolService::MAX_POOL_SIZE) {
            return $this->outcome(false, false, 'form_tb', 'pool_code_ambiguous');
        }

        if ($batchPool) {
            // A pool from a batch knows its samples by their pool code.
            $samples = [];
            foreach ($poolRows as $poolRow) {
                $code = trim((string) ($poolRow['sample_code'] ?: $poolRow['remote_sample_code']));
                // Keyed by code for the pool note; a code missing or shared falls back to
                // the record, so no member is dropped.
                $key = ($code === '' || isset($samples[$code])) ? trim("$code #" . $poolRow['tb_id']) : $code;
                $samples[$key] = [
                    'table' => 'form_tb',
                    'primaryKey' => 'tb_id',
                    'row' => $poolRow,
                ];
            }
            $members = array_keys($samples);
        } else {
            $members = self::poolMembers($runId);
            if (count($members) <= 1) {
                $code = $members[0] ?? $orderId;
                $sample = $this->findSample(
                    $code,
                    $orderId === '' ? $code : $testId,
                    $includeLocked,
                    $scopedLabId,
                    'form_tb'
                );
                if ($sample === null) {
                    return $this->outcome(false, false, null, 'no_matching_sample');
                }
                if (!empty($sample['ambiguous'])) {
                    return $this->outcome(false, false, 'form_tb', 'ambiguous_sample');
                }
                return $this->writeTbResult($row, $sample, $reading, null, $labId, $updateModifiedTime, $scopedLabId);
            }

            // A pool listed by sample codes is applied whole or not at all: every
            // member has to be one known sample before anything is written.
            $samples = [];
            foreach ($members as $member) {
                $sample = $this->findSample($member, $member, $includeLocked, $scopedLabId, 'form_tb');
                if ($sample === null) {
                    return $this->outcome(false, false, 'form_tb', 'pool_member_not_found');
                }
                if (!empty($sample['ambiguous'])) {
                    return $this->outcome(false, false, 'form_tb', 'pool_member_ambiguous');
                }
                $samples[$member] = $sample;
            }
        }
        $tbIds = array_map(static fn(array $s): mixed => $s['row']['tb_id'], $samples);
        if (count(array_unique($tbIds)) !== count($tbIds)) {
            return $this->outcome(false, false, 'form_tb', 'pool_member_ambiguous');
        }
        $isLocked = static fn(array $s): bool => !$includeLocked && ($s['row']['locked'] ?? 'no') === 'yes';

        // A pool from a batch has one result. A run that reads differently from the
        // one recorded is the lab's to look into, and changes nothing.
        $memberIds = array_values(array_map('intval', $tbIds));
        $poolResult = $reading['mtb'] === 'not_detected'
            ? TbPoolService::RESULT_NEGATIVE
            : TbPoolService::RESULT_RETEST;
        if ($batchPool) {
            $recorded = $this->tbPools()->recordedResults($memberIds);
            if ($recorded !== [] && $recorded !== [$poolResult]) {
                return $this->outcome(false, false, 'form_tb', 'pool_result_on_record');
            }
        }

        // Anything but a negative pool means each member is tested on its own, and
        // those results arrive as rows of their own.
        if ($poolResult === TbPoolService::RESULT_RETEST) {
            $reason = $reading['mtb'] === 'invalid' ? 'pool_invalid_retest' : 'pool_positive_test_individually';
            // A pool written as a list of sample codes is left for the lab, as it
            // always was.
            if (!$batchPool) {
                return $this->outcome(false, false, 'form_tb', $reason);
            }
            // A pool from a batch marks its members and takes those still waiting out
            // of its batch, so the lab can put them in a new one. A member that is
            // locked, rejected or already has a final interpretation stays where it is.
            $waiting = array_values(array_map(
                static fn(array $s): int => (int) $s['row']['tb_id'],
                array_filter($samples, static fn(array $s): bool => !$isLocked($s)
                    && ($s['row']['is_sample_rejected'] ?? null) !== 'yes'
                    && trim((string) ($s['row']['result'] ?? '')) === '')
            ));
            $marked = $this->tbPools()->recordResult(
                $memberIds,
                TbPoolService::RESULT_RETEST,
                $this->tbPools()->batchIdOfPool($runId),
                $waiting
            );
            return $this->outcome(true, $marked, 'form_tb', $reason);
        }
        if (!$this->releaseNegativePools()) {
            // The samples are left for the lab to enter by hand. A pool from a batch
            // still records that it was negative: the cartridge was run, so its pools
            // are fixed and its samples are not pooled again.
            $marked = $batchPool && $this->tbPools()->recordResult($memberIds, TbPoolService::RESULT_NEGATIVE);
            return $this->outcome(false, $marked, 'form_tb', 'pool_release_off');
        }

        // Anything that would stop one member being recorded stops the pool. A member
        // that already has a later Xpert run of its own is only passed over.
        // A pool from a batch still records that it was negative: the cartridge was
        // run, so its pools are fixed and its samples are not pooled again.
        foreach ($samples as $sample) {
            $refusal = $isLocked($sample)
                ? ['synced' => false, 'reason' => 'locked']
                : $this->tbRefusal($row, $sample['row'], $reading);
            if ($refusal !== null && !$refusal['synced']) {
                $marked = $batchPool && $this->tbPools()->recordResult($memberIds, TbPoolService::RESULT_NEGATIVE);
                return $this->outcome(false, $marked, 'form_tb', 'pool_member_' . $refusal['reason']);
            }
        }

        $updated = false;
        foreach ($samples as $member => $sample) {
            $others = array_values(array_diff($members, [$member]));
            $note = $batchPool
                ? "Pool $runId NOT DETECTED, pooled with " . implode(', ', $others)
                : 'Pooled with ' . implode(', ', $others) . ': pool NOT DETECTED';
            $outcome = $this->writeTbResult($row, $sample, $reading, $note, $labId, $updateModifiedTime, $scopedLabId);
            if ($outcome['reason'] === 'update_failed') {
                // Thrown rather than returned, so the caller rolls back the members
                // already written instead of committing part of the pool.
                throw new RuntimeException("Could not record pool $orderId on sample $member");
            }
            $updated = $updated || $outcome['updated'];
        }
        if ($batchPool) {
            $updated = $this->tbPools()->recordResult($memberIds, TbPoolService::RESULT_NEGATIVE) || $updated;
        }

        return $this->outcome(true, $updated, 'form_tb', $updated ? 'updated' : 'already_up_to_date');
    }

    /**
     * Records one Xpert result on one TB sample. The final interpretation
     * (form_tb.result) and the sample's status are the clinician's and are never
     * written here.
     *
     * @param array<string, mixed> $row
     * @param array{table: string, primaryKey: string, row: array<string, mixed>} $sample
     * @param array{mtb: string, level: ?string, rif: ?string} $reading
     * @return array{synced: bool, updated: bool, table: ?string, reason: string}
     */
    private function writeTbResult(
        array $row,
        array $sample,
        array $reading,
        ?string $poolNote,
        int $labId,
        bool $updateModifiedTime,
        ?int $scopedLabId
    ): array {
        $existing = $sample['row'];
        $tbId = (int) $existing['tb_id'];

        $refusal = $this->tbRefusal($row, $existing, $reading);
        if ($refusal !== null) {
            return $refusal;
        }
        $testedAt = (string) $this->testedAt($row);

        $instrument = $this->findInstrument($row['instrument_id'] ?? $row['machine_used'] ?? null, $scopedLabId);
        $testedBy = $this->usersService->getOrCreateUser($this->testerName($row), labId: $labId);
        $comment = $poolNote;
        if ($reading['mtb'] === 'invalid' && trim((string) ($row['notes'] ?? '')) !== '') {
            $comment = trim(($comment ?? '') . ' ' . trim((string) $row['notes']));
        }

        $formData = [
            'sample_tested_datetime' => $testedAt,
            'tested_by' => $testedBy === null ? null : (string) $testedBy,
            'instrument_id' => isset($instrument['instrument_id']) ? (string) $instrument['instrument_id'] : null,
            'tb_test_platform' => $instrument['machine_name'] ?? $row['machine_used'] ?? null,
            'manual_result_entry' => 'no',
            'import_machine_file_name' => 'interface',
        ];
        $formData = InputSanitizer::rowWithoutTags($formData);
        $comment = InputSanitizer::withoutTags($comment);
        // A sample referred in from another lab keeps that lab, as on the result page.
        if (empty($existing['lab_id'])) {
            $formData['lab_id'] = (string) $labId;
        }

        if ($this->formId() === RWANDA) {
            return $this->writeTbTestRow(
                $existing,
                $reading,
                $comment,
                $formData,
                $testedAt,
                $testedBy === null ? null : (string) $testedBy,
                $labId,
                $updateModifiedTime
            );
        }

        // The sample's tested date, tester and platform are those of its latest test
        // of any kind. A run older than that is still recorded but leaves them alone.
        $recordedAt = trim((string) ($existing['sample_tested_datetime'] ?? ''));
        if ($recordedAt !== '' && substr($testedAt, 0, 16) < substr($recordedAt, 0, 16)) {
            $formData = array_intersect_key($formData, ['lab_id' => true]);
        }

        $code = self::xpertResultCode($reading);
        $resultId = $code === null ? null : ($this->xpertResultIds()[$code] ?? null);
        if ($resultId === null) {
            return $this->outcome(false, false, 'form_tb', 'tb_result_not_on_form');
        }

        $data = $formData + [
            'xpert_mtb_result' => (string) $resultId,
            'xpert_result_date' => substr($testedAt, 0, 10),
        ];
        // The lab's own comments are never overwritten.
        if ($comment !== null && trim((string) ($existing['lab_tech_comments'] ?? '')) === '') {
            $data['lab_tech_comments'] = $comment;
        }

        if (MiscUtility::isArrayEqual($data, $existing)) {
            return $this->outcome(true, false, 'form_tb', 'already_up_to_date');
        }

        $this->attempts()->archive(
            'tb',
            $tbId,
            TestAttemptService::BY_INTERFACE,
            incomingTestedAt: $data['sample_tested_datetime'] ?? null
        );

        $data['data_sync'] = 0;
        if ($updateModifiedTime) {
            $data['last_modified_datetime'] = DateUtility::getCurrentDateTime();
        }

        $this->db->connection('default')->whereEq('tb_id', $tbId);
        $updated = $this->db->connection('default')->update('form_tb', $data) === true;

        return $this->outcome($updated, $updated, 'form_tb', $updated ? 'updated' : 'update_failed');
    }

    /**
     * Why this run cannot be recorded on this sample, or null when it can.
     *
     * An outcome with `synced` true is not a failure: the sample already has a later
     * Xpert run, so this one is passed over. Everything else is left for the lab,
     * and a pool with any member in that state is not recorded at all.
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed> $existing
     * @param array{mtb: string, level: ?string, rif: ?string} $reading
     * @return array{synced: bool, updated: bool, table: ?string, reason: string}|null
     */
    private function tbRefusal(array $row, array $existing, array $reading): ?array
    {
        if (($existing['is_sample_rejected'] ?? null) === 'yes') {
            return $this->outcome(false, false, 'form_tb', 'sample_rejected');
        }
        // Once the clinician has written the final interpretation, a result that
        // arrives after it is theirs to weigh, not ours to slip in underneath.
        if (trim((string) ($existing['result'] ?? '')) !== '') {
            return $this->outcome(false, false, 'form_tb', 'result_finalized');
        }

        $testedAt = $this->testedAt($row);
        if ($testedAt === null) {
            return $this->outcome(false, false, 'form_tb', 'no_test_datetime');
        }

        if ($this->formId() === RWANDA) {
            if (self::perTestFormUltraResult($reading) === null) {
                return $this->outcome(false, false, 'form_tb', 'tb_result_not_on_form');
            }
            // Against the sample's Xpert runs only: a smear entered later says
            // nothing about whether this run is still to be recorded.
            $latest = $this->db->connection('default')->rawQueryOne(
                "SELECT DATE_FORMAT(MAX(sample_tested_datetime), '%Y-%m-%d %H:%i') AS latest
                    FROM tb_tests WHERE tb_id = ? AND test_type = ?",
                [(int) $existing['tb_id'], self::PER_TEST_FORM_ULTRA_TEST_TYPE]
            );
            $latest = (string) ($latest['latest'] ?? '');
            if ($latest !== '' && substr($testedAt, 0, 16) < $latest) {
                return $this->outcome(true, false, 'form_tb', 'newer_result_on_record');
            }
            return null;
        }

        $code = self::xpertResultCode($reading);
        $resultId = $code === null ? null : ($this->xpertResultIds()[$code] ?? null);
        if ($resultId === null) {
            return $this->outcome(false, false, 'form_tb', 'tb_result_not_on_form');
        }

        // The single-result forms hold one Xpert result, and the attempt history
        // keeps nothing of it until there is a final interpretation. So a recorded
        // result is only ever replaced when it was I (invalid, error or no result)
        // and this is the retest; any other difference is the lab's to resolve.
        $recorded = trim((string) ($existing['xpert_mtb_result'] ?? ''));
        if ($recorded === '' || $recorded === (string) $resultId) {
            return null;
        }
        if ($recorded !== (string) ($this->xpertResultIds()['I'] ?? '')) {
            return $this->outcome(false, false, 'form_tb', 'xpert_result_on_record');
        }
        $recordedOn = trim((string) ($existing['xpert_result_date'] ?? ''));
        if ($recordedOn !== '' && substr($testedAt, 0, 10) < $recordedOn) {
            return $this->outcome(true, false, 'form_tb', 'newer_result_on_record');
        }
        return null;
    }

    /** @param array<string, mixed> $row */
    private function testedAt(array $row): ?string
    {
        return DateUtility::getDateTime(
            (string) (($row['result_accepted_date_time'] ?? null) ?: ($row['analysed_date_time'] ?? ''))
        );
    }

    /**
     * The per-test form keeps each test as a tb_tests row, and its pages save those
     * rows in place and keep a row they did not show. An import only ever adds a
     * row: it never rewrites or removes one the lab has seen.
     *
     * Whether a run is already recorded is decided by the row's own content -- the
     * test type and when it was tested, to the minute -- because that is what
     * survives a save of the result page, which posts no column of ours back and
     * drops the seconds.
     *
     * @param array<string, mixed> $existing
     * @param array{mtb: string, level: ?string, rif: ?string} $reading
     * @param array<string, mixed> $formData
     * @return array{synced: bool, updated: bool, table: ?string, reason: string}
     */
    private function writeTbTestRow(
        array $existing,
        array $reading,
        ?string $comment,
        array $formData,
        string $testedAt,
        ?string $testedBy,
        int $labId,
        bool $updateModifiedTime
    ): array {
        $tbId = (int) $existing['tb_id'];
        $testResult = (string) self::perTestFormUltraResult($reading);

        $db = $this->db->connection('default');
        $recorded = $db->rawQueryOne(
            "SELECT tb_test_id FROM tb_tests
                WHERE tb_id = ? AND test_type = ?
                AND DATE_FORMAT(sample_tested_datetime, '%Y-%m-%d %H:%i') = ?",
            [$tbId, self::PER_TEST_FORM_ULTRA_TEST_TYPE, substr($testedAt, 0, 16)]
        );
        if (!empty($recorded)) {
            // Also when the lab has since changed that row's result: theirs stands.
            return $this->outcome(true, false, 'form_tb', 'already_up_to_date');
        }

        $inserted = $db->insert('tb_tests', [
            'tb_id' => $tbId,
            'lab_id' => $labId,
            'specimen_type' => $existing['specimen_type'] ?? null,
            'sample_received_at_lab_datetime' => $existing['sample_received_at_lab_datetime'] ?? null,
            'test_type' => self::PER_TEST_FORM_ULTRA_TEST_TYPE,
            'test_result' => $testResult,
            'sample_tested_datetime' => $testedAt,
            'tested_by' => $testedBy,
            'comments' => $comment,
            'updated_datetime' => DateUtility::getCurrentDateTime(),
        ]);
        if (!$inserted) {
            return $this->outcome(false, false, 'form_tb', 'update_failed');
        }

        // form_tb carries the details of the test with the latest tested date, as the
        // result page leaves them. The analyzer and platform are this run's only when
        // this run is that test.
        $latest = (new TbTestsService($db))->latestTest($tbId);
        $sampleData = TbTestsService::sampleColumnsOf($latest);
        if ((int) ($latest['tb_test_id'] ?? 0) === (int) $inserted) {
            $sampleData += array_intersect_key($formData, array_flip([
                'instrument_id', 'tb_test_platform', 'manual_result_entry', 'import_machine_file_name',
            ]));
        }
        if (isset($formData['lab_id'])) {
            $sampleData['lab_id'] = $formData['lab_id'];
        }
        $sampleData['data_sync'] = 0;
        if ($updateModifiedTime) {
            $sampleData['last_modified_datetime'] = DateUtility::getCurrentDateTime();
        }
        $db->whereEq('tb_id', $tbId);
        if ($db->update('form_tb', $sampleData) !== true) {
            throw new RuntimeException("Recorded a TB test on sample $tbId but could not update the sample");
        }

        return $this->outcome(true, true, 'form_tb', 'updated');
    }

    /** @return array<string, int> */
    private function xpertResultIds(): array
    {
        if ($this->xpertResultIds === null) {
            $this->xpertResultIds = [];
            // By the code each entry starts with rather than by id: ids are
            // AUTO_INCREMENT and differ between installs. Only what the forms list
            // as Xpert results: an entry filed under another type (RR was, before
            // 5.7.79, and an STS that has not upgraded sends it back that way) is
            // not shown on the form, and its next save would blank it.
            $rows = $this->db->connection('default')->rawQuery(
                "SELECT result_id, result FROM r_tb_results
                    WHERE status = 'active' AND result_type = 'x-pert'
                    AND result REGEXP '^(N|T|TI|RR|TT|I) \\\\('
                    ORDER BY result_id ASC"
            ) ?: [];
            foreach ($rows as $result) {
                $code = strstr((string) $result['result'], ' (', true);
                $this->xpertResultIds[$code] ??= (int) $result['result_id'];
            }
        }

        return $this->xpertResultIds;
    }

    private function releaseNegativePools(): bool
    {
        return $this->releaseNegativePools ??= $this->commonService->getGlobalConfig(
            'tb_interface_release_negative_pools'
        ) === 'yes';
    }

    // -----------------------------------------------------------------
    // Small helpers
    // -----------------------------------------------------------------

    /** @param array<string, mixed> $row */
    private function unit(array $row): string
    {
        return strtolower((string) preg_replace('/\s+/', '', (string) ($row['test_unit'] ?? '')));
    }

    /**
     * Some analyzers pack both the tester and the releaser into the operator field
     * as "tester^releaser". Only the tester is recorded.
     *
     * @param array<string, mixed> $row
     */
    private function testerName(array $row): mixed
    {
        $tester = $row['tested_by'];
        if (str_contains(strtolower((string) $tester), '^')) {
            return explode('^', (string) $tester)[0];
        }

        return $tester;
    }

    /**
     * The user who tested an EID sample. On an STS, a person who signs in there is
     * not taken for the lab's tester of the same name.
     *
     * @param array<string, mixed> $row
     */
    private function eidTester(array $row, int $labId): ?string
    {
        $name = trim((string) $this->testerName($row));
        return $name === '' ? null : $this->usersService->getOrCreateUser(
            $name,
            labId: $labId,
            unclaimedOnly: $this->commonService->isSTSInstance()
        );
    }

    /** @param array<string, mixed>|null $instrument */
    private function instrumentUser(?array $instrument, string $column, string $testType): mixed
    {
        if (empty($instrument[$column])) {
            return null;
        }

        $users = json_decode((string) $instrument[$column], true);
        return is_array($users) ? ($users[$testType] ?? null) : null;
    }

    /** @return array<string, string> */
    private function activeModules(): array
    {
        if ($this->activeModules === null) {
            $this->activeModules = [];
            foreach (TestsService::getActiveTests() as $module) {
                $this->activeModules[TestsService::getPrimaryColumn($module)] = TestsService::getTestTableName($module);
            }
        }

        return $this->activeModules;
    }

    private function formId(): int
    {
        return $this->formId ??= (int) $this->commonService->getGlobalConfig('vl_form');
    }

    private function autoApprove(): bool
    {
        return $this->autoApprove ??= $this->commonService->getGlobalConfig('auto_approve_interface_results') === 'yes';
    }

    /** @return array{synced: bool, updated: bool, table: ?string, reason: string} */
    private function outcome(bool $synced, bool $updated, ?string $table, string $reason): array
    {
        return ['synced' => $synced, 'updated' => $updated, 'table' => $table, 'reason' => $reason];
    }
}
