<?php

namespace App\Services;

use InvalidArgumentException;
use const SAMPLE_STATUS\REJECTED;
use const SAMPLE_STATUS\ACCEPTED;
use const SAMPLE_STATUS\PENDING_APPROVAL;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const COUNTRY\PNG;
use const SAMPLE_STATUS\REFERRED;
use COUNTRY;
use DateTime;
use Throwable;
use SAMPLE_STATUS;
use App\Services\ApiService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MemoUtility;
use App\Utilities\MiscUtility;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Exceptions\SystemException;
use App\Exceptions\PermanentQueueFailureException;
use App\Utilities\FileCacheUtility;
use App\Utilities\TestedSampleRule;
use App\Registries\ContainerRegistry;
use App\Services\GenericTestsService;
use App\Services\GeoLocationsService;
use App\Services\FacilitiesService;

final class TestRequestsService
{
    /**
     * Sentinel manifest hash used when this LIS holds no local samples for a
     * manifest. It is deliberately NOT a 64-char SHA-256, so it can never equal
     * a real manifest hash. Effect: STS answers 'mismatch' for a manifest this
     * lab owns (LIS then syncs), while still being free to classify the code as
     * not-found / wrong-lab. The "skip sync when already 100% in sync"
     * optimization is unaffected -- this value is only ever sent when there are
     * no local samples to match against in the first place.
     */
    private const MANIFEST_HASH_NONE = 'no-local-samples';

    public function __construct(protected DatabaseService $db, protected CommonService $commonService)
    {
    }

    public function addToSampleCodeQueue(?string $uniqueId, string $testType, string $sampleCollectionDate, ?string $provinceCode = null, ?string $sampleCodeFormat = null, ?string $prefix = null, ?string $accessType = null, ?int $labId = null): bool
    {
        return $this->db->insert("queue_sample_code_generation", [
            'unique_id' => $uniqueId,
            'test_type' => $testType,
            'sample_collection_date' => DateUtility::isoDateFormat($sampleCollectionDate, true),
            'province_code' => $provinceCode,
            'sample_code_format' => $sampleCodeFormat,
            'prefix' => $prefix,
            'lab_id' => $labId,
            'access_type' => $accessType
        ]);
    }

    /**
     * Resolve every sample in an API payload in one keyed lookup, returning a map of
     * "<labId>|<appSampleCode>" to the stored row.
     *
     * api/*\/save-request.php used to ask this question once per record, so a lab
     * pushing 1472 samples paid 1472 round trips to answer it. Each form table carries
     * a UNIQUE index on (lab_id, app_sample_code), and MySQL rewrites the row-constructor
     * IN below into a range scan over it: one round trip, one index row examined per
     * sample, whatever the size of the table behind it.
     *
     * The pairs are bound, not interpolated. Four of the five endpoints used to build
     * this predicate by concatenating appSampleCode -- a value that arrives verbatim in
     * the request body -- straight into the SQL.
     *
     * Rows are keyed on the pair the caller asked for rather than on appSampleCode
     * alone, because the same code may legitimately exist under a different lab.
     *
     * @param list<string>    $selectColumns Columns to read, or [] for the whole row --
     *                                       which a caller comparing the payload against
     *                                       what is stored needs. `lab_id` and
     *                                       `app_sample_code` are always included so the
     *                                       result can be keyed.
     * @param iterable<array> $items         Decoded payload records.
     * @return array<string, array<string, mixed>>
     */
    public function mapSamplesByAppSampleCode(string $formTable, array $selectColumns, iterable $items): array
    {
        $pairs = [];
        foreach ($items as $item) {
            $labId = $item['labId'] ?? null;
            $appSampleCode = $item['appSampleCode'] ?? null;
            // Same guard the per-record lookup applied, so a payload that skipped the
            // lookup before still skips it now.
            if (empty($labId) || empty($appSampleCode)) {
                continue;
            }
            // Keyed, so a payload repeating a sample asks for it once.
            $pairs[$labId . '|' . $appSampleCode] = [$labId, $appSampleCode];
        }

        if ($pairs === []) {
            return [];
        }

        // Identifiers are ours (a form table and its columns), never request data, but
        // they are still quoted rather than trusted -- this method is a step removed
        // from its callers and a future one may be less careful about what it passes.
        $columns = $selectColumns === []
            ? []
            : array_unique([...$selectColumns, 'lab_id', 'app_sample_code']);
        foreach ([$formTable, ...$columns] as $identifier) {
            if (preg_match('/^[A-Za-z0-9_]+$/', (string) $identifier) !== 1) {
                throw new SystemException("Refusing to build a lookup for identifier '{$identifier}'");
            }
        }
        $columnList = $columns === [] ? '*' : '`' . implode('`, `', $columns) . '`';

        $map = [];
        // Chunked so a very large payload cannot approach the placeholder limit, and so
        // no single statement grows past what is comfortable to log or retry.
        foreach (array_chunk(array_values($pairs), 500) as $chunk) {
            $params = [];
            foreach ($chunk as [$labId, $appSampleCode]) {
                $params[] = $labId;
                $params[] = $appSampleCode;
            }

            $placeholders = implode(',', array_fill(0, count($chunk), '(?,?)'));
            $rows = $this->db->rawQuery(
                "SELECT {$columnList} FROM `{$formTable}` WHERE (`lab_id`, `app_sample_code`) IN ({$placeholders})",
                $params
            ) ?: [];

            foreach ($rows as $row) {
                // First row wins, matching the rawQueryOne this replaces. The unique
                // index means there should never be a second.
                $map[$row['lab_id'] . '|' . $row['app_sample_code']] ??= $row;
            }
        }

        return $map;
    }

    /**
     * Which columns of an incoming API record actually differ from what is stored.
     *
     * An API client that re-posts its whole dataset every sync sends mostly records that
     * have not changed since last time, and rewriting those costs a duplicate check, a
     * result archive, a full-row UPDATE and an audit row apiece. An empty return here
     * means all of that can be skipped.
     *
     * The comparison is deliberately NOT `===`. MySQL hands back every column as a
     * string while the caller's array holds ints, floats and nulls, so an identity
     * comparison reports `4 !== "4"` and finds every record changed -- which looks like
     * a working optimisation that silently never fires. Columns are compared as the
     * schema types them: numeric ones by value, so `1.5` matches a stored `1.50`, and
     * everything else as exact strings, so a real edit is never mistaken for a match.
     *
     * Untrimmed on purpose. Treating "abc " as "abc" would be a false match, and a false
     * match means skipping a write that was needed -- the one failure this must not have.
     * null and '' are the exception: they are treated as equal, because the caller
     * normalises '' to null on the way to the database anyway.
     *
     * @param array<string, mixed> $incoming       The row about to be written.
     * @param array<string, mixed> $stored         The row currently held.
     * @param list<string>         $ignoreColumns  Columns the API rewrites unconditionally
     *                                             with values that are not the record's
     *                                             data (timestamps, audit stamps).
     * @return list<string> Differing column names; empty when the record is unchanged.
     */
    public function changedColumnsAgainstStored(array $incoming, array $stored, string $formTable, array $ignoreColumns = []): array
    {
        if ($stored === []) {
            return array_keys($incoming);
        }

        $numeric = $this->numericColumns($formTable);
        $ignored = array_flip($ignoreColumns);
        $changed = [];

        foreach ($incoming as $column => $newValue) {
            if (isset($ignored[$column]) || !array_key_exists($column, $stored)) {
                continue;
            }

            // Values wrapped for the driver (db->func(...)) carry an expression, not a
            // comparable value. A caller that writes one must ignore that column.
            if (is_object($newValue) || is_array($newValue)) {
                continue;
            }

            $oldValue = $stored[$column];

            $newIsBlank = $newValue === null || $newValue === '';
            $oldIsBlank = $oldValue === null || $oldValue === '';
            if ($newIsBlank || $oldIsBlank) {
                if ($newIsBlank !== $oldIsBlank) {
                    $changed[] = $column;
                }
                continue;
            }

            if (isset($numeric[$column]) && is_numeric($newValue) && is_numeric($oldValue)) {
                if ((float) $newValue !== (float) $oldValue) {
                    $changed[] = $column;
                }
                continue;
            }

            if ((string) $newValue !== (string) $oldValue) {
                $changed[] = $column;
            }
        }

        return $changed;
    }

    /**
     * Columns the schema types as numeric, so the comparison above can match `1.5`
     * against a stored `1.50` without loosening it for text columns, where "1.0" and
     * "1.00" are genuinely different values.
     *
     * @return array<string, true>
     */
    private function numericColumns(string $formTable): array
    {
        if (preg_match('/^[A-Za-z0-9_]+$/', $formTable) !== 1) {
            throw new SystemException("Refusing to inspect identifier '{$formTable}'");
        }

        return MemoUtility::memo(
            'numeric-columns-' . $formTable,
            function () use ($formTable): array {
                $rows = $this->db->rawQuery(
                    "SELECT COLUMN_NAME, DATA_TYPE
                       FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?",
                    [$formTable]
                ) ?: [];

                $numericTypes = array_flip([
                    'tinyint', 'smallint', 'mediumint', 'int', 'bigint',
                    'decimal', 'float', 'double', 'bit',
                ]);

                $numeric = [];
                foreach ($rows as $row) {
                    if (isset($numericTypes[strtolower((string) $row['DATA_TYPE'])])) {
                        $numeric[$row['COLUMN_NAME']] = true;
                    }
                }
                return $numeric;
            },
            crossRequest: false
        );
    }

    /**
     * Give a sample registered from a request form its code before the form
     * finishes saving, rather than at the next cron run.
     *
     * The form shows a predicted code: the counter plus one. A saved sample can
     * wait up to a minute in the queue, and the counter does not move until it
     * gets its code. In that minute the next form (Save and Next) predicts the
     * same code again. That sample is then stored under a different code, and a
     * user who copied the code from the form sees it "change".
     *
     * Never fails the save. A sample left in the queue gets its code from the
     * cron.
     *
     * @param array{id?: int, uniqueId?: string} $inserted what insertSample($params, true) returned
     */
    public function assignCodeNow(array $inserted): void
    {
        if (empty($inserted['id']) || empty($inserted['uniqueId'])) {
            return;
        }
        try {
            $this->processSampleCodeQueue(uniqueIds: [$inserted['uniqueId']], parallelProcess: true);
        } catch (Throwable $e) {
            LoggerUtility::logError('Sample code not assigned on save; the cron will assign it: ' . $e->getMessage(), [
                'unique_id' => $inserted['uniqueId'],
                'exception' => $e,
            ]);
        }
    }

    /**
     * @return mixed[]
     */
    public function processSampleCodeQueue($uniqueIds = [], $parallelProcess = false, $maxTries = 5): array
    {
        $response = [];
        $lockFile = null;

        $uniqueIds = $uniqueIds === null ? [] : (is_array($uniqueIds) ? $uniqueIds : [$uniqueIds]);

        // A caller that named the samples it wants is waiting on those codes, so the
        // batch has to cover all of them. Capping it at the background default left a
        // 1472-sample API payload with 100 codes and the rest answering null until the
        // cron caught up. Unnamed (cron) runs keep the default so one pass stays bounded.
        $batchSize = $uniqueIds === [] ? 100 : max(100, count(array_unique($uniqueIds)));

        try {
            $isCli = CommonService::isCliRequest();

            // Handle process locking
            if (!$parallelProcess) {
                try {
                    $lockFile = MiscUtility::getLockFile(strtolower(__CLASS__ . '-' . __FUNCTION__));

                    if (!MiscUtility::isLockFileExpired($lockFile, 1800)) {
                        if ($isCli) {
                            echo 'Another instance of the sample code generation script is already running' . PHP_EOL;
                        }
                        return $response;
                    }

                    MiscUtility::touchLockFile($lockFile);
                } catch (Throwable $e) {
                    LoggerUtility::logError("Error initializing lock file: " . $e->getMessage(), ['exception' => $e]);
                    return $response;
                }
            }

            // Get queue items to process.
            //
            // 0 = new, 2 = retryable failure, 3 = permanent failure (only when the caller
            // named the samples). Statuses are gathered rather than stopped at the first
            // that yields rows: breaking there meant retryable failures were only ever
            // attempted when no new work existed, so on an instance with steady inflow a
            // sample that failed once could wait indefinitely for a code -- and a sample
            // with no code is a sample nobody can find. Order still matters, so new work
            // fills the batch first and retries take what room is left.
            $queueItems = [];
            $priorityStatuses = [0, 2, 3];

            foreach ($priorityStatuses as $status) {
                if (count($queueItems) >= $batchSize) {
                    break;
                }
                if ($status === 3 && $uniqueIds === []) {
                    continue;
                }

                try {
                    $this->db->reset();

                    if ($uniqueIds !== []) {
                        // strval: a null id binds as '', which matches nothing, as before.
                        $this->db->whereIn('unique_id', array_map('strval', $uniqueIds));
                    }

                    $this->db->whereEq('processed', $status);

                    $found = $this->db->get('queue_sample_code_generation', $batchSize - count($queueItems));
                    if (!empty($found)) {
                        $queueItems = [...$queueItems, ...$found];
                    }
                } catch (Throwable $e) {
                    LoggerUtility::logError("Error fetching queue items (status {$status}): " . $e->getMessage(), [
                        'exception' => $e,
                        'last_db_query' => $this->db->getLastQuery(),
                        'last_db_error' => $this->db->getLastError()
                    ]);
                    if ($status === 0) {
                        return $response;
                    }
                }
            }

            if (empty($queueItems)) {
                return $response;
            }

            // Everything below that does not vary per item is resolved once. These were
            // all inside the loop, so a batch of 1472 asked the same questions 1472 times.
            $isStsInstance = $this->commonService->isSTSInstance();
            $testConfig = $this->resolveTestConfig($queueItems);
            $sampleRows = $this->mapQueuedSamples($queueItems, $testConfig);

            // Marking the queue was an UPDATE per item. Completions are collected and
            // written once at the end instead -- and in the finally, so a throw part-way
            // still records the work that did land. Deferring is safe because the marking
            // is not what makes the work durable: the sample already carries its code, so
            // an item left unmarked is simply seen again and short-circuits on the
            // already-has-a-code branch. Failures stay per-item; each carries its own
            // message and they are rare.
            $completedQueueIds = [];

            // Process queue items
            $counter = 0;

            foreach ($queueItems as $item) {
                $counter++;

                // Which series this sample belongs to is decided by WHO is acting
                // on it: a testing-lab actor (incl. cloud-LIS on an STS box) mints
                // the local "lis" series into sample_code; collection-site / legacy
                // actors on STS mint the network "sts" series into remote_sample_code.
                $sampleCodeColumn = ($isStsInstance && ($item['access_type'] ?? '') !== 'testing-lab')
                    ? 'remote_sample_code'
                    : 'sample_code';

                try {
                    // Refresh lock file periodically
                    if (!$parallelProcess && $counter % 10 === 0) {
                        try {
                            if ($lockFile !== '' && $lockFile !== '0') {
                                MiscUtility::touchLockFile($lockFile);
                            }
                        } catch (Throwable $e) {
                            LoggerUtility::logError("Error refreshing lock file: " . $e->getMessage(), ['exception' => $e]);
                        }
                    }

                    // Validate required fields. The fields checked live on the queue row
                    // itself and are frozen at enqueue time, so a row failing this can
                    // never pass it later -- retrying is pure noise. Parked permanently;
                    // fixing the sample means re-queueing it, which makes a new row.
                    if (empty($item['test_type']) || empty($item['sample_collection_date']) || empty($item['unique_id'])) {
                        $this->updateQueueItem($item['id'], 3, 'Missing required fields on the queue row; re-queue the sample to retry');
                        continue;
                    }

                    // Test configuration, resolved once per test type above.
                    if (!isset($testConfig[$item['test_type']])) {
                        throw new SystemException("Invalid test type configuration for '{$item['test_type']}'");
                    }
                    $formTable = $testConfig[$item['test_type']]['formTable'];
                    $testTypeService = $testConfig[$item['test_type']]['service'];

                    // Already carries a code? Read from the batched lookup above.
                    $rowData = $sampleRows[$item['test_type']][$item['unique_id']] ?? null;
                    if (!empty($rowData) && !empty($rowData[$sampleCodeColumn])) {
                        if ($isCli) {
                            echo "Sample ID {$rowData[$sampleCodeColumn]} exists for {$item['unique_id']}" . PHP_EOL;
                        }
                        $completedQueueIds[] = $item['id'];
                        continue;
                    }

                    // Get preset status for excluded statuses
                    $presetStatus = null;
                    try {
                        $excludedStatuses = [
                            REJECTED,
                            ACCEPTED,
                            PENDING_APPROVAL
                        ];

                        if (isset($rowData['result_status']) && in_array($rowData['result_status'], $excludedStatuses)) {
                            $presetStatus = $rowData['result_status'];
                        }
                    } catch (Throwable $e) {
                        LoggerUtility::logError("Error getting preset status: " . $e->getMessage(), [
                            'unique_id' => $item['unique_id'],
                            'exception' => $e
                        ]);
                    }

                    // Attempt sample code generation + update with retries for duplicate/locking issues
                    $attempt = 0;
                    $updated = false;

                    while ($attempt < $maxTries && !$updated) {
                        $attempt++;

                        // One transaction spans claiming the number and writing it onto
                        // the sample, so the counter only advances when the sample
                        // actually ends up carrying the code. Claiming and committing
                        // separately meant a failure after the claim spent a number
                        // nobody could see -- a hole in the series, which is exactly what
                        // a lab notices and asks about.
                        $this->db->beginTransaction();

                        // Generate sample code
                        try {
                            $sampleCodeParams = [
                                'sampleCollectionDate' => $item['sample_collection_date'],
                                'provinceCode' => $item['province_code'] ?? null,
                                'testType' => $item['test_type'],
                                'sampleCodeFormat' => $item['sample_code_format'] ?? 'MMYY',
                                'prefix' => $item['prefix'] ?? $testTypeService->shortCode ?? 'T',
                                'labId' => isset($item['lab_id']) ? (int) $item['lab_id'] : null,
                                'accessType' => $item['access_type'] ?? null,
                                'insertOperation' => true,
                                // This loop owns the transaction; the generator must not
                                // commit the claim on its own.
                                'manageTransaction' => false,
                            ];

                            $sampleJson = $testTypeService->getSampleCode($sampleCodeParams);
                            $sampleData = json_decode((string) $sampleJson, true);

                            if (empty($sampleData) || empty($sampleData['sampleCode'])) {
                                throw new SystemException("Sample code generation returned empty result");
                            }
                        } catch (Throwable $e) {
                            // Rolling back returns the claimed number to the series.
                            $this->db->rollbackTransaction();

                            if ($attempt < $maxTries) {
                                LoggerUtility::logInfo("Retrying sample code generation for {$item['unique_id']} (attempt {$attempt}/{$maxTries}): " . $e->getMessage());
                                usleep($attempt * 100000);
                                continue;
                            }

                            throw new SystemException("Sample code generation failed: " . $e->getMessage(), 0, $e);
                        }

                        // Build test request data for this attempt
                        try {
                            $accessType = $item['access_type'] ?? null;
                            $tesRequestData = [];

                            if ($this->commonService->isSTSInstance() && $accessType === 'testing-lab') {
                                // Cloud-LIS: the testing lab mints its own LIS-series
                                // code (no R, may carry a lab postfix) into sample_code
                                // -- a separate series, on its own counter, from the
                                // collection-site/network code.
                                $tesRequestData = [
                                    'remote_sample' => 'yes',
                                    'sample_code' => $sampleData['sampleCode'],
                                    'sample_code_format' => $sampleData['sampleCodeFormat'],
                                    'sample_code_key' => $sampleData['sampleCodeKey'],
                                    'result_status' => $presetStatus ?? RECEIVED_AT_TESTING_LAB
                                ];

                                // On STS every sample also carries a network code. When
                                // it came from a collection site (case 2) remote_sample_code
                                // is already set; when the lab added it directly (case 3)
                                // it is empty, so mint the STS-series code here too -- from
                                // its OWN counter, always R-prefixed, never a postfix.
                                if (empty($rowData['remote_sample_code'])) {
                                    $stsParams = $sampleCodeParams;
                                    $stsParams['codeSeries'] = 'sts';
                                    $stsParams['postfix'] = '';
                                    $stsJson = $testTypeService->getSampleCode($stsParams);
                                    $stsData = json_decode((string) $stsJson, true);
                                    if (!empty($stsData) && !empty($stsData['sampleCode'])) {
                                        $tesRequestData['remote_sample_code'] = $stsData['sampleCode'];
                                        $tesRequestData['remote_sample_code_format'] = $stsData['sampleCodeFormat'];
                                        $tesRequestData['remote_sample_code_key'] = $stsData['sampleCodeKey'];
                                    }
                                }
                            } elseif ($this->commonService->isSTSInstance()) {
                                // Collection-site (or unset/legacy) actor on STS -> network
                                // "sts" series. Legacy non-collection-site rows keep the
                                // historical behaviour of mirroring into sample_code.
                                $tesRequestData = [
                                    'remote_sample' => 'yes',
                                    'remote_sample_code' => $sampleData['sampleCode'],
                                    'remote_sample_code_format' => $sampleData['sampleCodeFormat'],
                                    'remote_sample_code_key' => $sampleData['sampleCodeKey'],
                                    'result_status' => $presetStatus ?? (($accessType === 'collection-site') ? RECEIVED_AT_CLINIC : RECEIVED_AT_TESTING_LAB)
                                ];

                                if ($accessType !== 'collection-site') {
                                    $tesRequestData['sample_code'] = $sampleData['sampleCode'];
                                }
                            } else {
                                $tesRequestData = [
                                    'remote_sample' => 'no',
                                    'result_status' => $presetStatus ?? RECEIVED_AT_TESTING_LAB,
                                    'sample_code' => $sampleData['sampleCode'],
                                    'sample_code_format' => $sampleData['sampleCodeFormat'],
                                    'sample_code_key' => $sampleData['sampleCodeKey']
                                ];
                            }
                        } catch (Throwable $e) {
                            $this->db->rollbackTransaction();
                            throw new SystemException("Error building test request data: " . $e->getMessage(), 0, $e);
                        }

                        // Update test record with race condition handling
                        try {
                            $this->db->reset();
                            $this->db->whereEq('unique_id', (string) $item['unique_id']);
                            $this->db->whereRaw(
                                "{$sampleCodeColumn} IS NULL OR {$sampleCodeColumn} = '' OR {$sampleCodeColumn} = 'null'"
                            );

                            $success = $this->db->update($formTable, $tesRequestData);
                            $errno = $this->db->getLastErrno();
                            $lastDbError = $this->db->getLastError();

                            if ($success && $this->db->count > 0) {
                                // The sample now carries the code, so the claim behind it
                                // is earned and both are committed together.
                                $this->db->commitTransaction();
                                $response[$item['unique_id']] = $tesRequestData;
                                $completedQueueIds[] = $item['id'];
                                $updated = true;
                                break;
                            }

                            // Nothing was written, so give the number back before looking
                            // at why -- the checks below do not need the transaction and
                            // holding it only keeps the counter locked.
                            $this->db->rollbackTransaction();

                            // Check if another process updated the record
                            $checkQuery = "SELECT {$sampleCodeColumn} FROM {$formTable} WHERE unique_id = ?";
                            $checkData = $this->db->rawQueryOne($checkQuery, [$item['unique_id']]);

                            if (!empty($checkData) && !empty($checkData[$sampleCodeColumn])) {
                                LoggerUtility::logInfo("Sample ID for {$item['unique_id']} was set by another process: {$checkData[$sampleCodeColumn]}");
                                $completedQueueIds[] = $item['id'];
                                $updated = true;
                                break;
                            }

                            // A duplicate-key failure can be self-inflicted -- see
                            // parkIfCodeCollidesWithItself() -- and then no retry can
                            // ever succeed.
                            if ($errno === 1062) {
                                $this->parkIfCodeCollidesWithItself($formTable, $item);
                            }

                            // Retry on duplicate key or lock wait/deadlock
                            if (in_array($errno, [1062, 1205, 1213], true)) {
                                $retryReason = $errno === 1062 ? 'duplicate sample code' : 'lock wait/deadlock';
                                LoggerUtility::logWarning("Retrying sample code update for {$item['unique_id']} ({$sampleData['sampleCode']}) due to {$retryReason} (attempt {$attempt}/{$maxTries})", [
                                    'last_db_errno' => $errno,
                                    'last_db_error' => $lastDbError,
                                    'formTable' => $formTable,
                                    'unique_id' => $item['unique_id']
                                ]);

                                usleep($attempt * 100000); // backoff: 100ms, 200ms, etc.
                                continue;
                            }

                            $errorMessage = $lastDbError ?: 'Unknown database error during sample code update';
                            throw new SystemException("Database update failed: {$errorMessage}");
                        } catch (Throwable $e) {
                            // Read before the rollback below runs its own statement.
                            // With the driver in strict mode the failed UPDATE arrives
                            // here as a thrown exception, not a false return, so this
                            // catch is the main road, not the edge case.
                            $caughtErrno = $this->db->getLastErrno() ?: (int) $e->getCode();

                            // Safe to call unconditionally: rollbackTransaction() is a
                            // no-op once the transaction has already been resolved.
                            $this->db->rollbackTransaction();

                            // Unretryable by definition -- reaches the item handler as
                            // itself so the item is parked, not requeued.
                            if ($e instanceof PermanentQueueFailureException) {
                                throw $e;
                            }

                            if ($caughtErrno === 1062) {
                                $this->parkIfCodeCollidesWithItself($formTable, $item);
                            }

                            if ($attempt >= $maxTries) {
                                throw new SystemException($e->getMessage(), 0, $e);
                            }

                            // Retry for transient database errors
                            if (in_array($caughtErrno, [1062, 1205, 1213], true)) {
                                usleep($attempt * 100000);
                                continue;
                            }

                            throw $e;
                        }
                    }

                    if (!$updated) {
                        throw new SystemException("Failed to set sample code for {$item['unique_id']} after {$maxTries} attempts");
                    }
                } catch (Throwable $e) {
                    // Backstop. Every path above resolves its own transaction, but one
                    // left open here would be inherited by the next item and by the
                    // batched queue update in the finally. A no-op when there is none.
                    $this->db->rollbackTransaction();

                    // Handle individual item errors. Permanent failures park at 3 (the
                    // cron skips them; a named run can still reach them); everything
                    // else stays retryable at 2. The old escalation test compared the
                    // item's STATUS against the try count -- two unrelated quantities --
                    // so it never fired and unfixable items retried on every cron run.
                    try {
                        $newStatus = $e instanceof PermanentQueueFailureException ? 3 : 2;
                        $this->updateQueueItem($item['id'], $newStatus, $e->getMessage());

                        LoggerUtility::logError("Error processing queue item {$item['id']}: " . $e->getMessage(), [
                            'exception' => $e,
                            'file' => $e->getFile(),
                            'line' => $e->getLine(),
                            'item_id' => $item['id'],
                            'unique_id' => $item['unique_id'] ?? 'unknown',
                            'last_db_query' => $this->db->getLastQuery(),
                            'last_db_error' => $this->db->getLastError(),
                            'stacktrace' => $e->getTraceAsString()
                        ]);
                    } catch (Throwable $updateError) {
                        LoggerUtility::logError("Error handling item error: " . $updateError->getMessage(), [
                            'exception' => $updateError,
                            'original_exception' => $e
                        ]);
                    }

                    continue;
                }
            }

            return $response;
        } catch (Throwable $e) {
            LoggerUtility::logError("Critical error in TestRequestsService::processSampleCodeQueue: " . $e->getMessage(), [
                'exception' => $e,
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'last_db_query' => $this->db->getLastQuery(),
                'last_db_error' => $this->db->getLastError(),
                'stacktrace' => $e->getTraceAsString()
            ]);

            return $response;
        } finally {
            // In the finally so an escaping throw still records the items that completed
            // before it. Chunked because this list is as long as the batch.
            try {
                foreach (array_chunk($completedQueueIds ?? [], 500) as $chunk) {
                    $this->db->reset();
                    $this->db->whereIn('id', $chunk);
                    $this->db->update('queue_sample_code_generation', [
                        'processed' => 1,
                        'updated_datetime' => DateUtility::getCurrentDateTime(),
                    ]);
                }
            } catch (Throwable $e) {
                // An unmarked item is re-read next run and short-circuits on the
                // already-has-a-code branch, so this is a cost rather than a loss.
                LoggerUtility::logError("Error marking sample code queue items complete: " . $e->getMessage(), [
                    'exception' => $e,
                    'itemCount' => count($completedQueueIds ?? []),
                ]);
            }

            // Cleanup lock file
            try {
                if (!$parallelProcess && $lockFile) {
                    MiscUtility::deleteLockFile($lockFile);
                }
            } catch (Throwable $e) {
                LoggerUtility::logError("Error cleaning up lock file: " . $e->getMessage(), [
                    'exception' => $e,
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'stacktrace' => $e->getTraceAsString()
                ]);
            }
        }
    }

    /**
     * Test-type configuration for a batch, resolved once per distinct type rather than
     * once per item.
     *
     * @param list<array<string, mixed>> $queueItems
     * @return array<string, array{formTable: string, service: object}>
     */
    private function resolveTestConfig(array $queueItems): array
    {
        $config = [];
        foreach ($queueItems as $item) {
            $testType = (string) ($item['test_type'] ?? '');
            if ($testType === '' || isset($config[$testType])) {
                continue;
            }
            try {
                $config[$testType] = [
                    'formTable' => TestsService::getTestTableName($testType),
                    'service' => ContainerRegistry::get(TestsService::getTestServiceClass($testType)),
                ];
            } catch (Throwable $e) {
                // Left out of the map; the loop fails just the items of this type rather
                // than the batch.
                LoggerUtility::logError("Invalid test type configuration for '{$testType}': " . $e->getMessage(), [
                    'exception' => $e,
                ]);
            }
        }
        return $config;
    }

    /**
     * The stored row for every sample in the batch, keyed by test type then unique_id.
     * This was one query per item; it is now one per distinct form table.
     *
     * @param list<array<string, mixed>>                          $queueItems
     * @param array<string, array{formTable: string, service: object}> $testConfig
     * @return array<string, array<string, array<string, mixed>>>
     */
    private function mapQueuedSamples(array $queueItems, array $testConfig): array
    {
        $idsByTestType = [];
        foreach ($queueItems as $item) {
            $testType = (string) ($item['test_type'] ?? '');
            $uniqueId = $item['unique_id'] ?? null;
            if ($testType === '' || empty($uniqueId) || !isset($testConfig[$testType])) {
                continue;
            }
            $idsByTestType[$testType][$uniqueId] = $uniqueId;
        }

        $rows = [];
        foreach ($idsByTestType as $testType => $uniqueIdSet) {
            $formTable = $testConfig[$testType]['formTable'];
            if (preg_match('/^[A-Za-z0-9_]+$/', $formTable) !== 1) {
                continue;
            }

            foreach (array_chunk(array_values($uniqueIdSet), 500) as $chunk) {
                try {
                    $placeholders = implode(',', array_fill(0, count($chunk), '?'));
                    $found = $this->db->rawQuery(
                        "SELECT `unique_id`, `result_status`, `sample_code`, `remote_sample_code`
                           FROM `{$formTable}` WHERE `unique_id` IN ({$placeholders})",
                        $chunk
                    ) ?: [];

                    foreach ($found as $row) {
                        $rows[$testType][$row['unique_id']] = $row;
                    }
                } catch (Throwable $e) {
                    // A miss here reads as "no code yet", which is the safe reading: the
                    // update that follows is guarded on the code column still being empty.
                    LoggerUtility::logError("Error reading queued samples from {$formTable}: " . $e->getMessage(), [
                        'exception' => $e,
                    ]);
                }
            }
        }

        return $rows;
    }

    /**
     * Park a queue item whose duplicate-key failure is self-inflicted.
     *
     * When several rows share one unique_id (the duplicate rows an old
     * sync-matcher bug left behind -- 2 to 8 apiece at the lab that surfaced
     * this), the mint's UPDATE stamps the same freshly-minted code on all of
     * them and the second row violates UNIQUE(sample_code, lab_id): the code
     * collides with itself, deterministically, so no retry can ever succeed.
     * Retrying anyway is what filled a lab's log with 296k lines in half a
     * day. Throws PermanentQueueFailureException so the item lands at
     * processed = 3; does nothing when the unique_id maps to a single row,
     * because then the 1062 came from a real, retryable collision.
     */
    private function parkIfCodeCollidesWithItself(string $formTable, array $item): void
    {
        $dupCount = $this->db->rawQueryOne(
            "SELECT COUNT(*) AS n FROM {$formTable} WHERE unique_id = ?",
            [$item['unique_id']]
        );
        if ((int) ($dupCount['n'] ?? 0) > 1) {
            throw new PermanentQueueFailureException(
                "{$dupCount['n']} rows in {$formTable} share unique_id {$item['unique_id']}; " .
                "a sample code cannot be assigned until the duplicate rows are cleaned up"
            );
        }
    }

    private function updateQueueItem($id, int $processed, $error = null)
    {
        $data = [
            'processed' => $processed,
            'updated_datetime' => DateUtility::getCurrentDateTime()
        ];

        if ($error !== null) {
            $data['processing_error'] = $error;
        }

        $this->db->reset();
        $this->db->whereEq('id', $id);
        return $this->db->update('queue_sample_code_generation', $data);
    }

    /**
     * Generate a SHA-256 hash representing the set of sample IDs in a manifest.
     *  $selectedSamples - Array of sample IDs included in the manifest. If empty, will be fetched based on manifestCode.
     *  $testType - The type of test (e.g., 'vl', 'eid', 'covid19', etc.)
     *  $manifestCode - The manifest code associated with the samples. Required if $selectedSamples is empty.
     */
    public function getManifestHash($selectedSamples = [], $testType = null, $manifestCode = null)
    {

        /** @var FileCacheUtility $fileCache */
        $fileCache = ContainerRegistry::get(FileCacheUtility::class);
        $keyHash = hash('sha256', json_encode([
            'selectedSamples' => $selectedSamples,
            'testType' => $testType,
            'manifestCode' => $manifestCode
        ], JSON_UNESCAPED_UNICODE));

        return $fileCache->get($keyHash, function () use ($selectedSamples, $testType, $manifestCode): string {

            $selectedSamples = is_array($selectedSamples) ? $selectedSamples : [];

            $tableName = TestsService::getTestTableName($testType);
            $primaryKey = TestsService::getPrimaryColumn($testType);
            $uniqueIds = [];

            if ($testType !== null && $selectedSamples !== []) {
                $this->db->reset();
                $this->db->whereIn($primaryKey, $selectedSamples);
                $uniqueIds = $this->db->getValue($tableName, 'unique_id', null);
            } elseif ($testType !== null && $manifestCode !== null) {
                $this->db->reset();
                $code = trim((string) $manifestCode);
                if ($testType == 'tb' || $testType == 'generic-tests') {
                    $this->db->whereRaw('sample_package_code = ? OR referral_manifest_code = ?', [$code, $code]);
                } else {
                    $this->db->whereEq('sample_package_code', $code);
                }
                $uniqueIds = $this->db->getValue($tableName, 'unique_id', null);
            }

            if (empty($uniqueIds)) {
                return '';
            }

            sort($uniqueIds, SORT_STRING);

            return hash('sha256', json_encode($uniqueIds, JSON_UNESCAPED_UNICODE));
        });
    }

    /**
     * Cloud LIS verification: the manifest and its samples already live on this
     * instance, so there is no remote hash to compare. We only need to confirm
     * the manifest is registered to the current user's testing lab
     * (getOwnLabId()) before activation. Mirrors the ownership branch of
     * app/remote/v2/verify-manifest.php, run locally.
     *
     * @return array{status: string, message?: string, labName?: string, manifestTestType?: string}
     */
    private function verifyManifestLocally(string $manifestCode, string $testType): array
    {
        // getOwnLabId(), not a raw sc_testing_lab_id fallback: on cloud-LIS that
        // install-wide value is the STS's own setup lab, not this user's.
        $labId = (int) ($this->commonService->getOwnLabId() ?? 0);

        // A cloud-LIS operator with no testing lab assigned acts on no manifest.
        // The answer is the one for a code that does not exist, so it does not
        // reveal which manifests exist. An operator WITH a lab stays scoped to it.
        if ($this->commonService->hasNoAssignedLab()) {
            return ['status' => 'not-found', 'message' => 'Manifest not found.'];
        }

        // TB and Custom (generic) tests link samples via referral_manifest_code;
        // their manifest row may not exist even when samples do.
        $isReferralModule = ($testType === 'tb' || $testType === 'generic-tests');

        $tableName = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);

        // Is the manifest registered to THIS user's lab?
        $this->db->reset();
        $this->db->whereEq('manifest_code', $manifestCode);
        $this->db->whereEq('module', $testType);
        if ($labId > 0) {
            $this->db->whereEq('lab_id', $labId);
        }
        $manifestRecord = $this->db->getOne('specimen_manifests');

        if (!empty($manifestRecord)) {
            // A lab that OWNS the manifest may act on every sample under the code, so
            // for it this is only an existence check. With no own lab we just matched
            // SOMEONE ELSE's manifest and ownership justifies nothing, so the facility
            // axis has to carry the isolation instead: every sample under the code must
            // be one the user may act on. Activation updates them all, so admitting on
            // a manifest row alone would reach outside facilityMap.
            //
            // Built as one predicate rather than where()/orWhere(): AND binds tighter
            // than OR, so appending a filter to those would parse as
            // `code = ? OR (referral = ? AND facility IN (...))` and leak the first arm.
            $sampleWhere = $isReferralModule
                ? "(sample_package_code = ? OR referral_manifest_code = ?)"
                : "sample_package_code = ?";
            $sampleParams = $isReferralModule ? [$manifestCode, $manifestCode] : [$manifestCode];

            // Step 1: is there anything here for this user at all? Answered FIRST, and
            // with the facility filter applied, so a manifest they can see no part of is
            // indistinguishable from a code that does not exist. Answering step 2 first
            // would turn the distinct message into an oracle: a direct caller could
            // confirm an otherwise inaccessible manifest exists.
            $inScopeWhere = $sampleWhere;
            if ($labId <= 0 && !empty($_SESSION['facilityMap'])) {
                $inScopeWhere .= " AND facility_id IN (" . $_SESSION['facilityMap'] . ")";
            }
            $selectedSamples = $this->db->rawQueryOne(
                "SELECT $primaryKey FROM $tableName WHERE $inScopeWhere LIMIT 1",
                $sampleParams
            );
            if (empty($selectedSamples)) {
                return ['status' => 'not-found', 'message' => 'Manifest not found.'];
            }

            // Step 2: they can see PART of it. "At least one sample I can see" is still
            // the wrong admission rule, because admission and effect have different
            // scopes: activateSamplesFromManifest() selects on the manifest code with NO
            // facility predicate, so that one in-scope sample would drag every
            // out-of-scope one under the same code with it -- new sample codes, statuses
            // and timestamps on samples this user cannot see.
            //
            // Refuse the whole manifest. Failing closed beats a partial write, and
            // pushing the predicate down into activation is worse: it would make a
            // mapped lab user silently activate only PART of its own manifest, leaving
            // the rest stuck with no indication why. Naming the reason is safe here --
            // they already hold a sample under this code, so it reveals nothing new.
            // A NULL facility cannot be proven in scope, so it counts as out of scope.
            if ($labId <= 0 && !empty($_SESSION['facilityMap'])) {
                $foreign = $this->db->rawQueryOne(
                    "SELECT $primaryKey FROM $tableName
                      WHERE $sampleWhere
                        AND (facility_id IS NULL OR facility_id NOT IN (" . $_SESSION['facilityMap'] . "))
                      LIMIT 1",
                    $sampleParams
                );
                if (!empty($foreign)) {
                    return [
                        'status' => 'not-found',
                        'message' => 'This manifest contains samples from facilities outside your access.',
                    ];
                }
            }

            return ['status' => 'match'];
        }

        // Not owned by this lab -- is it registered to a DIFFERENT lab?
        $this->db->reset();
        $this->db->whereEq('manifest_code', $manifestCode);
        $this->db->whereEq('module', $testType);
        $otherLabManifest = $this->db->getOne('specimen_manifests', ['lab_id']);

        // Unreachable when $labId is 0 (the lookup above already matched any lab),
        // but guarded so an all-labs operator can never be told "wrong lab".
        if ($labId > 0 && !empty($otherLabManifest['lab_id']) && (int) $otherLabManifest['lab_id'] !== $labId) {
            /** @var FacilitiesService $facilitiesService */
            $facilitiesService = ContainerRegistry::get(FacilitiesService::class);
            $otherLab = $facilitiesService->getFacilityById((int) $otherLabManifest['lab_id']);
            return [
                'status' => 'wrong-lab',
                'message' => 'Manifest is registered to a different testing lab.',
                'labName' => $otherLab['facility_name'] ?? null,
            ];
        }

        if (empty($otherLabManifest)) {
            $otherTestType = $this->findManifestTestTypeElsewhere($manifestCode, $testType);
            if ($otherTestType !== null) {
                return [
                    'status' => 'not-found',
                    'message' => 'Manifest belongs to a different test type.',
                    'manifestTestType' => $otherTestType,
                ];
            }
        }

        if (!$isReferralModule) {
            return ['status' => 'not-found', 'message' => 'Manifest not found.'];
        }

        // Referral module with no lab-owned manifest row: admit ONLY when the
        // manifest actually has samples this lab may act on, using the SAME rule
        // as the grid (app/manifests/_get-manifest-in-grid-helper.php)
        // so verify and the grid never disagree:
        //   - no facility map  -> any sample for the code (matches "unmapped sees all")
        //   - with facility map -> referred_to_lab_id = labId OR facility_id IN (map)
        // A manifest whose samples are referred elsewhere is not ours to activate,
        // even though the rows physically live on this STS box.
        // $labId is an int; facilityMap is a clean integer CSV normalized at its
        // source (FacilitiesService::getUserFacilityMap), so both interpolate safely.
        $sampleScope = "(sample_package_code = ? OR referral_manifest_code = ?)";
        // A lab user has no facility map, so the lab carries the rule on its own:
        // only samples referred to this lab.
        if ($labId > 0 && empty($_SESSION['facilityMap'])) {
            $sampleScope .= " AND referred_to_lab_id = $labId";
        }
        if (!empty($_SESSION['facilityMap'])) {
            $ownLabClause = $labId > 0 ? "referred_to_lab_id = $labId OR " : '';
            $sampleScope .= " AND (" . $ownLabClause
                . "facility_id IN (" . $_SESSION['facilityMap'] . "))";
        }
        $admissible = $this->db->rawQueryOne(
            "SELECT 1 FROM $tableName WHERE $sampleScope LIMIT 1",
            [$manifestCode, $manifestCode]
        );

        return !empty($admissible)
            ? ['status' => 'match']
            : ['status' => 'not-found', 'message' => 'Manifest not found for your lab.'];
    }

    /**
     * The test type a manifest code is registered under when it is NOT $testType,
     * or null. Lets "not found" say "this is a TB manifest" when a lab pastes a
     * code on another module's Add Samples page.
     */
    public function findManifestTestTypeElsewhere(string $manifestCode, string $testType): ?string
    {
        $row = $this->db->rawQueryOne(
            "SELECT module FROM specimen_manifests WHERE manifest_code = ? AND module <> ? LIMIT 1",
            [$manifestCode, $testType]
        );
        $module = $row['module'] ?? null;
        return is_string($module) && $module !== '' ? $module : null;
    }

    /**
     * Compare the locally computed manifest hash with the remote STS hash via verify-manifest API.
     * Returns verification status, http response info, and raw payload for further handling.
     */
    public function verifyManifestHashWithRemote(string $manifestCode, string $testType): array
    {
        $manifestCode = trim($manifestCode);
        $testType = trim($testType);

        $result = [
            'status' => null,
            'manifestCode' => $manifestCode,
            'testType' => $testType,
            'message' => null,
        ];

        if ($manifestCode === '' || $testType === '') {
            $result['message'] = 'Manifest code and test type are required.';
            return $result;
        }

        // Cloud LIS: this instance IS the STS that holds the manifest and its
        // samples, so there is nothing to sync. Verify the manifest is mapped
        // to the current user's testing lab locally, then let activation run.
        // This skips the entire remote round-trip (and the remoteURL
        // requirement below, which is empty on a pure STS box).
        if ($this->commonService->isCloudLISMode()) {
            return array_merge($result, $this->verifyManifestLocally($manifestCode, $testType));
        }

        $remoteURL = rtrim((string) $this->commonService->getRemoteURL(), '/');
        if ($remoteURL === '') {
            $result['message'] = 'Remote STS URL is not configured.';
            return $result;
        }

        $selectedSamples = [];
        if ($testType !== null && $manifestCode !== null) {
            $tableName = TestsService::getTestTableName($testType);
            $primaryKey = TestsService::getPrimaryColumn($testType);
            $this->db->reset();
            $code = trim((string) $manifestCode);
            if ($testType == 'tb' || $testType == 'generic-tests') {
                $this->db->whereRaw('sample_package_code = ? OR referral_manifest_code = ?', [$code, $code]);
            } else {
                $this->db->whereEq('sample_package_code', $code);
            }
            $selectedSamples = $this->db->getValue($tableName, $primaryKey, null);
        }

        $localHash = $this->getManifestHash($selectedSamples, $testType, $manifestCode);

        if ($localHash === '') {
            // No local samples for this manifest yet. Instead of assuming a
            // mismatch and blindly syncing (which produces a generic "couldn't
            // sync" error for an unknown or other-lab code), send a sentinel hash
            // so STS still classifies the code as not-found / wrong-lab / ours.
            // A sentinel never equals a real hash, so a valid-but-unsynced
            // manifest still comes back 'mismatch' and proceeds to sync.
            $localHash = self::MANIFEST_HASH_NONE;
        }

        $result['localHash'] = $localHash;
        $labId = $this->commonService->getSystemConfig('sc_testing_lab_id') ?? null;

        $apiURL = "$remoteURL/remote/v2/verify-manifest.php";
        $payload = [
            'testType' => $testType,
            'labId' => $labId,
            'manifestCode' => $manifestCode,
            'manifestHash' => $localHash,
        ];

        $transactionId = MiscUtility::generateULID();

        /** @var ApiService $apiService */
        $apiService = ContainerRegistry::get(ApiService::class);
        $stsToken = $this->commonService->getSTSToken();
        if ($stsToken !== null && $stsToken !== '' && $stsToken !== '0') {
            $apiService->setBearerToken($stsToken);
        }

        $httpStatus = null;
        $responseBody = null;

        try {
            $apiResponse = $apiService->post($apiURL, $payload, gzip: false, returnWithStatusCode: true);

            if (is_array($apiResponse)) {
                $httpStatus = $apiResponse['httpStatusCode'] ?? null;
                $responseBody = $apiResponse['body'] ?? '';
            } else {
                $responseBody = $apiResponse;
            }

            $decodedResponse = null;
            if (is_string($responseBody) && JsonUtility::isJSON($responseBody)) {
                $decodedResponse = JsonUtility::decodeJson($responseBody, true);
            }

            if (is_array($decodedResponse)) {
                $result['status'] = $decodedResponse['status'] ?? null;
                $result['remoteResponse'] = $decodedResponse;
                if (!empty($decodedResponse['message'])) {
                    $result['message'] = (string) $decodedResponse['message'];
                }
                if (!empty($decodedResponse['labName'])) {
                    $result['labName'] = (string) $decodedResponse['labName'];
                }
                // Newer STS only: the code is a manifest of another test type.
                if (!empty($decodedResponse['manifestTestType'])) {
                    $result['manifestTestType'] = (string) $decodedResponse['manifestTestType'];
                }
            } else {
                $result['status'] = 'error';
                $result['remoteResponse'] = $responseBody;
                $result['message'] ??= _translate('Incorrect response when verifying manifest');
            }

            $result['httpStatus'] = $httpStatus;

            $this->commonService->addApiTracking(
                $transactionId,
                $_SESSION['userId'] ?? 'system',
                1,
                'manifest-verify',
                $testType,
                $apiURL,
                $payload,
                $decodedResponse ?? $responseBody,
                'json',
                $labId
            );
        } catch (Throwable $e) {
            $result['status'] = 'error';
            $result['message'] = 'Failed to contact remote verify-manifest endpoint.';
            LoggerUtility::logError('Remote manifest hash verification failed: ' . $e->getMessage(), [
                'manifestCode' => $manifestCode,
                'testType' => $testType,
                'apiURL' => $apiURL,
            ]);
        }

        return $result;
    }

    /** A manifest nobody has printed or received yet. */
    public const MANIFEST_PENDING = 'pending';

    /** Printed, so the package is on its way. Set on the first print. */
    public const MANIFEST_DISPATCHED = 'dispatch';

    /** At the testing lab: activated there, or its samples reached the STS as received. */
    public const MANIFEST_RECEIVED = 'received';

    /**
     * Records a print on every manifest in it, each in its own print history, and
     * marks each pending one dispatched: printing the manifest is sending the
     * package. A received manifest stays received. A print of several manifests
     * used to record only the first.
     *
     * Both writes are made in the database in one transaction, so two prints at once
     * each keep their entry, and a print is recorded on all its manifests or none.
     *
     * @param list<array<string, mixed>> $manifests specimen_manifests rows
     */
    public function recordManifestPrint(array $manifests): void
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn(array $manifest): int => (int) ($manifest['manifest_id'] ?? 0), $manifests),
            static fn(int $id): bool => $id > 0
        )));
        if ($ids === []) {
            return;
        }

        $in = $this->db->inIntList($ids);
        $now = DateUtility::getCurrentDateTime();
        $entry = json_encode(['printedBy' => $_SESSION['userId'] ?? null, 'date' => $now]);

        $this->db->beginTransaction();
        try {
            // A history that is not a list (older rows) becomes the first item of one.
            $this->db->rawQuery(
                "UPDATE specimen_manifests SET manifest_print_history = JSON_ARRAY_APPEND(
                        CASE
                            WHEN manifest_print_history IS NULL THEN JSON_ARRAY()
                            WHEN JSON_TYPE(manifest_print_history) = 'ARRAY' THEN manifest_print_history
                            ELSE JSON_ARRAY(manifest_print_history)
                        END,
                        '\$',
                        CAST(? AS JSON)
                    )
                    WHERE manifest_id IN ($in)",
                [$entry]
            );
            $this->db->rawQuery(
                "UPDATE specimen_manifests SET manifest_status = ?, last_modified_datetime = ?
                    WHERE manifest_id IN ($in)
                    AND (manifest_status IS NULL OR manifest_status IN ('', ?))",
                [self::MANIFEST_DISPATCHED, $now, self::MANIFEST_PENDING]
            );
            $this->db->commitTransaction();
        } catch (Throwable $e) {
            $this->db->rollbackTransaction();
            throw $e;
        }
    }

    /**
     * Marks manifests received at the testing lab.
     *
     * @param list<string> $manifestCodes
     */
    public function markManifestsReceived(array $manifestCodes): void
    {
        $manifestCodes = array_values(array_unique(array_filter(
            $manifestCodes,
            static fn($code): bool => is_string($code) && trim($code) !== ''
        )));
        if ($manifestCodes === []) {
            return;
        }

        $placeholders = implode(',', array_fill(0, count($manifestCodes), '?'));
        $this->db->rawQuery(
            "UPDATE specimen_manifests
                SET manifest_status = ?, last_modified_datetime = ?
              WHERE manifest_code IN ($placeholders)
                AND (manifest_status IS NULL OR manifest_status IN ('', ?, ?))",
            [
                self::MANIFEST_RECEIVED,
                DateUtility::getCurrentDateTime(),
                ...$manifestCodes,
                self::MANIFEST_PENDING,
                self::MANIFEST_DISPATCHED,
            ]
        );
    }

    /**
     * Marks received the manifests whose samples, among those given, have reached
     * the testing lab.
     *
     * A collection manifest lives on the STS, but it is activated on the lab's
     * machine, which usually holds no copy of it. The STS learns the package
     * arrived when the lab's results sync brings those samples back with a
     * reception date, so this runs there after each batch.
     *
     * @param list<int|string> $primaryKeys
     */
    public function markManifestsReceivedForSamples(string $testType, array $primaryKeys): void
    {
        $primaryKeys = array_values(array_unique(array_filter($primaryKeys, static fn($id): bool => !empty($id))));
        if ($primaryKeys === []) {
            return;
        }

        $tableName = TestsService::getTestTableName($testType);
        $primaryKey = TestsService::getPrimaryColumn($testType);
        $codeColumns = TestsService::isReferrable($testType)
            ? ['sample_package_code', 'referral_manifest_code']
            : ['sample_package_code'];

        $placeholders = implode(',', array_fill(0, count($primaryKeys), '?'));
        $codes = [];
        foreach ($codeColumns as $column) {
            // A cancelled or rejected sample Move Manifest kept at its lab keeps
            // the reception date it had there: not a sign the manifest reached
            // the lab it moved to.
            $rows = $this->db->rawQuery(
                "SELECT DISTINCT t.$column AS manifest_code FROM $tableName AS t
                  WHERE t.$primaryKey IN ($placeholders)
                    AND t.$column IS NOT NULL AND t.$column <> ''
                    AND t.sample_received_at_lab_datetime IS NOT NULL
                    AND NOT EXISTS (
                        SELECT 1 FROM specimen_manifests AS m
                         WHERE m.manifest_code = t.$column AND IFNULL(m.lab_id, 0) > 0
                           AND IFNULL(t.lab_id, 0) > 0 AND t.lab_id <> m.lab_id
                           AND " . TestedSampleRule::setAsideSql($testType, 't') . "
                    )",
                $primaryKeys
            );
            foreach ($rows ?: [] as $row) {
                $codes[] = (string) $row['manifest_code'];
            }
        }

        $this->markManifestsReceived($codes);
    }

    public function activateSamplesFromManifest($testType, $manifestCode, $sampleCodeFormat = 'MMYY', $prefix = null): int
    {
        if (empty($manifestCode)) {
            return 0;
        }

        // Activation stamps the MANIFEST's own lab (specimen_manifests.lab_id,
        // read below) onto the samples, never the operator's. On cloud-LIS one
        // database holds every lab's manifests, so which ones an operator may
        // activate is decided here, by verifyManifestLocally(): the activate
        // page posts any code it is given and does not verify first. That
        // check also refuses an operator with no lab assigned. A lab install
        // holds only its own lab's manifests.
        if (
            $this->commonService->isCloudLISMode()
            && ($this->verifyManifestLocally((string) $manifestCode, (string) $testType)['status'] ?? '') !== 'match'
        ) {
            return 0;
        }

        $tableName = TestsService::getTestTableName($testType);

        // Referred samples carry the manifest in referral_manifest_code, while the
        // standard manifest workflow uses sample_package_code. TB / Custom (generic)
        // tests have both columns and use both; the other modules only have
        // sample_package_code. Match whichever applies so referral manifests
        // actually activate (otherwise their result_status stayed REFERRED).
        $manifestWhere = "sample_package_code = ?";
        $manifestParams = [$manifestCode];
        if (TestsService::isReferrable($testType)) {
            $manifestWhere = "(sample_package_code = ? OR referral_manifest_code = ?)";
            $manifestParams = [$manifestCode, $manifestCode];
        }

        // The lab activating this manifest -> drives the lab-aware sample-code
        // postfix on STS (see AbstractTestService::stsLabPostfix). Looked up once.
        $manifestRow = $this->db->rawQueryOne("SELECT lab_id FROM specimen_manifests WHERE manifest_code = ?", [$manifestCode]);
        $manifestLabId = (int) ($manifestRow['lab_id'] ?? 0) ?: null;

        // A cancelled or rejected sample that Move Manifest kept at its lab stays
        // on the manifest, which moved on without it. Where one database holds
        // both labs, activating at the new lab must not take it in.
        if ($manifestLabId !== null) {
            $manifestWhere = "($manifestWhere) AND NOT (IFNULL($tableName.lab_id, 0) > 0
                AND $tableName.lab_id <> ? AND " . TestedSampleRule::setAsideSql($testType, $tableName) . ')';
            $manifestParams[] = $manifestLabId;
        }

        try {
            $sampleQuery = "SELECT * FROM $tableName WHERE $manifestWhere ORDER BY remote_sample_code ASC";

            $sampleResult = $this->db->rawQuery($sampleQuery, $manifestParams);

            $status = 0;

            $formId = (int) $this->commonService->getGlobalConfig('vl_form');

            $uniqueIdsForSampleCodeGeneration = [];
            foreach ($sampleResult as $sampleRow) {

                $_POST['sampleReceivedOn'] = DateUtility::isoDateFormat($_POST['sampleReceivedOn'] ?? '', true);

                // ONLY IF SAMPLE ID IS NOT ALREADY GENERATED
                if (empty($sampleRow['sample_code']) || $sampleRow['sample_code'] == 'null') {

                    if ($testType == 'hepatitis') {
                        $prefix = $sampleRow['hepatitis_test_type'] ?? $prefix;
                    } elseif ($testType == 'generic-tests') {
                        /** @var GenericTestsService $genericTestsService */
                        $genericTestsService = ContainerRegistry::get(GenericTestsService::class);
                        $testTypeFields = $genericTestsService->getDynamicFields($sampleRow['sample_id']);
                        $prefix = "T";
                        if (!empty($testTypeFields['testDetails']['test_short_code'])) {
                            $prefix = $testTypeFields['testDetails']['test_short_code'];
                        }
                    }

                    $provinceCode = null;
                    // For PNG, we need to get the province code
                    if ($formId == PNG) {
                        /** @var GeoLocationsService $geoService */
                        $geoService = ContainerRegistry::get(GeoLocationsService::class);

                        if (!empty($sampleRow['province_id'])) {
                            $provinceCode = $geoService->getProvinceCodeFromId($sampleRow['province_id']);
                        }
                    }

                    $this->addToSampleCodeQueue(
                        $sampleRow['unique_id'],
                        $testType,
                        DateUtility::isoDateFormat($sampleRow['sample_collection_date'], true),
                        $provinceCode,
                        $sampleCodeFormat ?? 'MMYY',
                        $prefix,
                        'testing-lab',
                        $manifestLabId
                    );

                    $uniqueIdsForSampleCodeGeneration[] = $sampleRow['unique_id'];
                }
            }

            if ($uniqueIdsForSampleCodeGeneration !== []) {
                $sampleCodeData = $this->processSampleCodeQueue(uniqueIds: $uniqueIdsForSampleCodeGeneration, parallelProcess: true);
                if ($sampleCodeData !== false && !empty($sampleCodeData)) {

                    //$uniqueIds = array_keys($sampleCodeData);
                    $status = 1;
                }
            }
        } catch (Throwable $e) {
            $status = 0;
            LoggerUtility::logError($e->getFile() . ":" . $e->getLine() . " - " . $e->getMessage(), [
                'exception' => $e,
                'last_db_query' => $this->db->getLastQuery(),
                'last_db_error' => $this->db->getLastError(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'stacktrace' => $e->getTraceAsString()
            ]);
        } finally {
            $userId = $_SESSION['userId'] ?? null;
            $sampleReceivedOn = $_POST['sampleReceivedOn'] ?? null;
            $timestamp = DateUtility::getCurrentDateTime();

            // Common logic builder
            $buildUpdateData = function (bool $updateStatusAlso) use ($userId, $sampleReceivedOn, $timestamp): array {
                $data = [
                    'last_modified_datetime' => $timestamp
                ];

                if ($updateStatusAlso) {
                    $data['result_status'] = RECEIVED_AT_TESTING_LAB;
                    $data['data_sync'] = 0;
                    $data['last_modified_by'] = $userId;
                }

                if (!empty($sampleReceivedOn)) {
                    $data['sample_received_at_lab_datetime'] = $sampleReceivedOn;
                    // Only a sample arriving now (Case 1) starts with no test date.
                    // Case 2 re-dates samples already past reception, which may be
                    // tested: clearing their test date here erased real results'
                    // dates whenever a manifest was activated a second time.
                    if ($updateStatusAlso) {
                        $data['sample_tested_datetime'] = null;
                    }
                }

                return $data;
            };

            // Case 1: When result_status == RECEIVED_AT_CLINIC or REFERRED
            $this->db->reset();
            $this->db->whereIn('result_status', [RECEIVED_AT_CLINIC, REFERRED]);
            $this->db->whereNotNull('sample_code');
            $this->db->whereRaw($manifestWhere, $manifestParams);
            $this->db->update($tableName, $buildUpdateData(true));

            // This is to allow users to just update the SAMPLE RECEIVED AT LAB DATETIME in bulk
            // Case 2: When result_status != RECEIVED_AT_CLINIC and != REFERRED
            // A tested sample keeps its reception date: activating the manifest
            // again, days later, made its turnaround time wrong.
            $this->db->reset();
            $this->db->whereNotIn('result_status', [RECEIVED_AT_CLINIC, REFERRED]);
            $this->db->whereNotNull('sample_code');
            $this->db->whereRaw($manifestWhere, $manifestParams);
            $this->db->whereRaw('NOT ' . TestedSampleRule::sql($testType, $tableName));
            $this->db->update($tableName, $buildUpdateData(false));

            // Activation is the lab taking the package in. Where this machine
            // holds the manifest (the STS, or a lab that received a referral),
            // it is received now. Elsewhere the STS marks it once the samples
            // sync back with a reception date.
            $this->markManifestsReceived([(string) $manifestCode]);

            return $status;
        }
    }

    /**
     * The keys a synced record can be recognised by, in the order they are tried.
     *
     * This is the single definition of identity for records arriving from the
     * other system, and it answers two questions that have to stay in step:
     * how to look a record up, and whether it can be looked up at all. They
     * used to be answered separately, which is how the second one came to be
     * answered wrongly -- see hasUsableIdentity() below.
     *
     * The order is not arbitrary and should not be tidied into something
     * neater. It runs from keys that cannot collide to keys that demonstrably
     * do:
     *
     *   remote_sample_code  minted only on the STS, one per country, so there
     *                       is a single authority and no way for two systems to
     *                       issue the same one. Zero contested values in the
     *                       national database checked.
     *
     *   unique_id           1,042,665 values on that database, 1,042,665 of
     *                       them distinct, and present on everything created
     *                       since 2023 without exception.
     *
     *   sample_code + lab   contested, and last for that reason. A sample code
     *                       is minted from a counter keyed on
     *                       (test_type, year, code_type) -- no instance, no lab
     *                       -- and a VL code minted on a LIS carries no lab
     *                       either, so two instances sending work to one lab
     *                       will mint the same code eventually. 59,821
     *                       code/key pairs on that database are claimed by more
     *                       than one instance. Matching on this pair can
     *                       therefore land on a different patient's sample, and
     *                       it is worse than a failed write because nothing
     *                       raises an error: the wrong record is simply
     *                       updated. It is here only for the rows that carry
     *                       neither key above, which is everything from before
     *                       unique_id was written.
     *
     * unique_id used to sit below the pair, on the strength of unique_ids
     * arriving attached to a different sample_code than the local record had.
     * That symptom is this collision seen from the other end -- the unique_id
     * was right, and the sample code beside it belonged to somebody else's
     * record. See SampleCodeVariantUtility.
     *
     * @return array<int, array{key: string, where: string, params: array}>
     */
    private static function identityCandidates(array $recordFromOtherSystem): array
    {
        $remoteSampleCode = trim((string) ($recordFromOtherSystem['remote_sample_code'] ?? ''));
        $sampleCode = trim((string) ($recordFromOtherSystem['sample_code'] ?? ''));
        $uniqueId = trim((string) ($recordFromOtherSystem['unique_id'] ?? ''));

        // A lab or facility id of 0 is absence wearing a number: no row carries
        // one and facility ids start at 1. Left as a value it would build a
        // lookup that can never match, which lands in the same place as having
        // no key at all -- an insert, and then another one next sync.
        $realId = static fn($value): bool => $value !== null && trim((string) $value) !== '' && (string) $value !== '0';
        $labId = $realId($recordFromOtherSystem['lab_id'] ?? null) ? $recordFromOtherSystem['lab_id'] : null;
        $facilityId = $realId($recordFromOtherSystem['facility_id'] ?? null) ? $recordFromOtherSystem['facility_id'] : null;

        $candidates = [];

        if ($remoteSampleCode !== '') {
            $candidates[] = [
                'key' => 'remote_sample_code',
                'where' => 'remote_sample_code = ?',
                'params' => [$remoteSampleCode],
            ];
        }

        if ($uniqueId !== '') {
            $candidates[] = [
                'key' => 'unique_id',
                'where' => 'unique_id = ?',
                'params' => [$uniqueId],
            ];
        }

        // sample_code on its own is never a candidate: it is not unique -- on
        // one production database 47% of rows share theirs with some other row
        // -- so matching on it alone would sometimes update a different
        // patient's sample. Paired with a place it is narrower, but as the
        // docblock above sets out, not narrow enough to be trusted ahead of a
        // real identity.
        if ($sampleCode !== '' && $labId !== null) {
            $candidates[] = [
                'key' => 'sample_code_and_lab_id',
                'where' => 'sample_code = ? AND lab_id = ?',
                'params' => [$sampleCode, $labId],
            ];
        }

        if ($sampleCode !== '' && $facilityId !== null) {
            $candidates[] = [
                'key' => 'sample_code_and_facility_id',
                'where' => 'sample_code = ? AND facility_id = ?',
                'params' => [$sampleCode, $facilityId],
            ];
        }

        return $candidates;
    }

    /**
     * Whether an incoming record carries any key it could be found by later.
     *
     * A caller that inserts a record failing this test creates one it can never
     * match again, so the next sync inserts it a second time, and the one after
     * that a third. That is not hypothetical: it left 537,074 copies of 141
     * records on one instance, re-inserted every ten minutes for weeks, because
     * findMatchingLocalRecord() returned the same empty array for "searched and
     * found nothing" as for "had nothing to search by", and every caller read
     * it as the first.
     *
     * So: update when a match is found, insert when this returns true, and
     * reject otherwise. Rejecting loses nothing -- the record stays on the
     * other system and arrives on the next run once it has a key.
     */
    public static function hasUsableIdentity(array $recordFromOtherSystem): bool
    {
        return self::identityCandidates($recordFromOtherSystem) !== [];
    }

    /**
     * The keys this record would be looked up by, strongest first.
     *
     * Exposed because the order is the point, not an implementation detail: a
     * record carrying a real identity must never be resolved by a sample code,
     * and that is worth being able to assert.
     *
     * @return string[]
     */
    public static function identityKeys(array $recordFromOtherSystem): array
    {
        return array_column(self::identityCandidates($recordFromOtherSystem), 'key');
    }

    /**
     * Find a matching local record based on the provided remotely received data
     * From CLOUD Sample Tracking System (STS) to Local LIS or vice versa.
     *
     * An empty return means only that no local record matched. It does NOT mean
     * the record is safe to insert -- a record with no usable key never matches
     * anything. Ask hasUsableIdentity() before treating an empty result as new.
     *
     * @param array $recordFromOtherSystem The request data from the other system.
     * @param string $tableName The name of the table to search in.
     * @param string $primaryKeyName The name of the primary key column.
     * @return array The matching record, or an empty array if not found.
     */
    public function findMatchingLocalRecord(array $recordFromOtherSystem, string $tableName, string $primaryKeyName): array
    {
        // validate identifiers to avoid injection
        $idPattern = '/^\w+$/';
        if (!preg_match($idPattern, $tableName) || !preg_match($idPattern, $primaryKeyName)) {
            throw new InvalidArgumentException('Invalid table or primary key name');
        }
        $quote = fn($ident): string => "`$ident`";
        $quotedTable = $quote(ident: $tableName);

        // Build select fields (exclude primary key)
        $columns = array_diff(array_keys($recordFromOtherSystem), [$primaryKeyName]);
        $safeCols = array_filter($columns, fn($c): int|false => preg_match($idPattern, (string) $c));
        if ($safeCols !== []) {
            $select = implode(', ', array_map($quote, $safeCols));
            $fields = $quote($primaryKeyName) . ', ' . $select;
        } else {
            $fields = '*';
        }

        $candidates = self::identityCandidates($recordFromOtherSystem);
        if ($candidates === []) {
            return [];
        }

        $found = [];
        //$matchedByCriteria = null;

        foreach ($candidates as $cand) {
            $selectPart = $fields;
            $sql = "SELECT {$selectPart} FROM {$quotedTable} WHERE {$cand['where']} FOR UPDATE";
            $res = $this->db->rawQueryOne($sql, $cand['params']);
            if (!empty($res)) {
                $found = $res;
                //$matchedByCriteria = $cand['match_criteria'];
                break;
            }
        }

        if (empty($found)) {
            return [];
        }

        return $found;
    }



    /**
     * Duplicate detection
     *
     * @param array $vlFulldata Complete sample data array with actual column names
     * @param string $testType The type of test (vl, cd4, eid, etc.)
     * @param int $withinDays Number of days to check for duplicates (default: 7)
     * @param bool $requireApiSource Whether to only consider duplicates from API sources (default: true)
     * @return array Returns duplicate detection result with details
     */
    public function detectDuplicateSample(array $vlFulldata, string $testType = 'vl', int $withinDays = 7, bool $requireApiSource = true): array
    {
        try {
            // Get test type configuration
            $table = TestsService::getTestTableName($testType);
            $primaryColumn = TestsService::getPrimaryColumn($testType);
            $patientIdColumn = TestsService::getPatientIdColumn($testType);
            $patientFirstNameColumn = TestsService::getPatientFirstNameColumn($testType);
            $patientLastNameColumn = TestsService::getPatientLastNameColumn($testType);

            // Extract and normalize parameters from the full data array
            $patientId = $this->normalizeString($vlFulldata[$patientIdColumn] ?? $vlFulldata['patient_art_no'] ?? null);
            $patientFirstName = $this->normalizeString($vlFulldata[$patientFirstNameColumn] ?? $vlFulldata['patient_first_name'] ?? null);
            $patientLastName = $this->normalizeString($vlFulldata[$patientLastNameColumn] ?? $vlFulldata['patient_last_name'] ?? null);
            $facilityId = $vlFulldata['facility_id'] ?? null;
            $labId = $vlFulldata['lab_id'] ?? null;
            $collectionDate = $vlFulldata['sample_collection_date'] ?? null;
            $excludeSampleId = $vlFulldata['excludeSampleId'] ?? null;

            // Validate minimum required data
            if (empty($collectionDate)) {
                return [
                    'isDuplicate' => false,
                    'error' => 'Collection date is required for duplicate detection'
                ];
            }

            // Must have either patientId OR patient name (after normalization)
            $hasPatientId = $patientId !== null && $patientId !== '' && $patientId !== '0';
            $hasPatientName = $patientFirstName !== null && $patientFirstName !== '' && $patientFirstName !== '0' || $patientLastName !== null && $patientLastName !== '' && $patientLastName !== '0';

            if (!$hasPatientId && !$hasPatientName) {
                return [
                    'isDuplicate' => false,
                    'error' => 'Either patient ID or patient name is required'
                ];
            }

            // Ensure collection date is properly formatted
            if ($collectionDate instanceof DateTime) {
                $collectionDate = $collectionDate->format('Y-m-d H:i:s');
            }

            // Build the duplicate detection query with proper parameter handling
            $whereConditions = [];
            $queryParams = [];

            // Patient identification with multiple matching strategies
            $patientMatchConditions = [];

            if ($hasPatientId) {
                $patientMatchConditions[] = "COALESCE(TRIM(t1.$patientIdColumn), '') = ?";
                $queryParams[] = $patientId;
            }

            if ($hasPatientName) {
                if ($testType === 'vl') {
                    // For VL, full name is stored in first_name field
                    $patientMatchConditions[] = "COALESCE(TRIM(t1.$patientFirstNameColumn), '') = ?";
                    $queryParams[] = $patientFirstName;
                } elseif ($patientFirstName !== null && $patientFirstName !== '' && $patientFirstName !== '0' && ($patientLastName !== null && $patientLastName !== '' && $patientLastName !== '0')) {
                    // For other tests, use separate first/last name fields
                    $patientMatchConditions[] = "(COALESCE(TRIM(t1.$patientFirstNameColumn), '') = ? AND COALESCE(TRIM(t1.$patientLastNameColumn), '') = ?)";
                    $queryParams[] = $patientFirstName;
                    $queryParams[] = $patientLastName;
                } elseif ($patientFirstName !== null && $patientFirstName !== '' && $patientFirstName !== '0') {
                    $patientMatchConditions[] = "COALESCE(TRIM(t1.$patientFirstNameColumn), '') = ?";
                    $queryParams[] = $patientFirstName;
                } elseif ($patientLastName !== null && $patientLastName !== '' && $patientLastName !== '0') {
                    $patientMatchConditions[] = "COALESCE(TRIM(t1.$patientLastNameColumn), '') = ?";
                    $queryParams[] = $patientLastName;
                }
            }

            if ($patientMatchConditions === []) {
                return [
                    'isDuplicate' => false,
                    'error' => 'No valid patient identifiers found'
                ];
            }

            $whereConditions[] = "(" . implode(' OR ', $patientMatchConditions) . ")";

            // Date range check
            $startDate = DateUtility::subDays($collectionDate, $withinDays);
            $endDate = DateUtility::addDays($collectionDate, $withinDays);

            $whereConditions[] = "t1.sample_collection_date BETWEEN ? AND ?";
            $queryParams[] = $startDate;
            $queryParams[] = $endDate;

            // Facility filter (if provided)
            if (!empty($facilityId)) {
                $whereConditions[] = "t1.facility_id = ?";
                $queryParams[] = $facilityId;
            }

            // Lab filter (if provided)
            if (!empty($labId)) {
                $whereConditions[] = "t1.lab_id = ?";
                $queryParams[] = $labId;
            }

            // Exclude current sample (for updates)
            if (!empty($excludeSampleId)) {
                $whereConditions[] = "t1.$primaryColumn != ?";
                $queryParams[] = $excludeSampleId;
            }

            // Only consider samples that have collection dates
            $whereConditions[] = "t1.sample_collection_date IS NOT NULL";

            // API source filter
            if ($requireApiSource) {
                $whereConditions[] = "(COALESCE(t1.source_of_request, '') LIKE '%api%' OR COALESCE(t1.source_of_request, '') = 'api')";
            }

            // Data quality filters using COALESCE
            $whereConditions[] = "(
                COALESCE(TRIM(t1.$patientIdColumn), '') != ''
                OR
                (COALESCE(TRIM(t1.$patientFirstNameColumn), '') != '' OR COALESCE(TRIM(t1.$patientLastNameColumn), '') != '')
            )";

            $whereClause = implode(' AND ', $whereConditions);

            // Build the complete query
            $query = "
                SELECT
                    t1.$primaryColumn,
                    COALESCE(TRIM(t1.$patientIdColumn), '') as patient_id,
                    COALESCE(TRIM(t1.$patientFirstNameColumn), '') as patient_first_name,
                    COALESCE(TRIM(t1.$patientLastNameColumn), '') as patient_last_name,
                    t1.sample_collection_date,
                    t1.facility_id,
                    t1.lab_id,
                    COALESCE(t1.source_of_request, 'manual') as source_of_request,
                    t1.sample_code,
                    t1.remote_sample_code,
                    t1.app_sample_code,
                    t1.result_status,
                    f.facility_name,
                    l.facility_name as lab_name,
                    DATEDIFF(?, t1.sample_collection_date) as days_difference,
                    ABS(DATEDIFF(?, t1.sample_collection_date)) as days_abs_difference,
                    TRIM(CONCAT(
                        COALESCE(t1.$patientFirstNameColumn, ''),
                        CASE
                            WHEN COALESCE(t1.$patientFirstNameColumn, '') != '' AND COALESCE(t1.$patientLastNameColumn, '') != ''
                            THEN ' '
                            ELSE ''
                        END,
                        COALESCE(t1.$patientLastNameColumn, '')
                    )) as full_name,
                    CASE
                        WHEN COALESCE(TRIM(t1.$patientIdColumn), '') = ? THEN 100
                        WHEN COALESCE(TRIM(t1.$patientFirstNameColumn), '') = ? THEN 90
                        WHEN COALESCE(TRIM(t1.$patientLastNameColumn), '') = ? THEN 85
                        WHEN COALESCE(TRIM(t1.$patientFirstNameColumn), '') = ? AND COALESCE(TRIM(t1.$patientLastNameColumn), '') = ? THEN 95
                        ELSE 0
                    END as match_score
                FROM $table as t1
                LEFT JOIN facility_details as f ON t1.facility_id = f.facility_id
                LEFT JOIN facility_details as l ON t1.lab_id = l.facility_id
                WHERE $whereClause
                ORDER BY match_score DESC, ABS(DATEDIFF(?, t1.sample_collection_date)) ASC, t1.sample_collection_date DESC
                LIMIT 10
            ";

            // Prepare parameters for DATEDIFF and match score calculations - FIXED ORDER
            $scoringParams = [
                $collectionDate,     // for first DATEDIFF in SELECT
                $collectionDate,     // for second DATEDIFF in SELECT
                $patientId ?? '',    // for patient ID match score
                $patientFirstName ?? '', // for first name match score
                $patientLastName ?? '',  // for last name match score
                $patientFirstName ?? '', // for combined first name in score
                $patientLastName ?? '',  // for combined last name in score
                $collectionDate      // for final ORDER BY DATEDIFF
            ];

            // Combine all parameters in correct order
            $finalParams = array_merge($scoringParams, $queryParams);

            // Execute the query with error handling
            $duplicates = $this->db->rawQuery($query, $finalParams);

            if (empty($duplicates)) {
                return [
                    'isDuplicate' => false,
                    'duplicates' => [],
                    'message' => 'No duplicate samples found'
                ];
            }

            // Analyze duplicates and determine risk level
            $riskLevel = 'low';
            $highRiskCount = 0;
            $mediumRiskCount = 0;

            foreach ($duplicates as &$duplicate) {
                $daysDiff = abs($duplicate['days_abs_difference']);

                if ($daysDiff <= 1) {
                    $duplicate['risk_level'] = 'high';
                    $highRiskCount++;
                } elseif ($daysDiff <= 3) {
                    $duplicate['risk_level'] = 'medium';
                    $mediumRiskCount++;
                } else {
                    $duplicate['risk_level'] = 'low';
                }

                // Format dates for display
                $duplicate['sample_collection_date_formatted'] = DateUtility::humanReadableDateFormat($duplicate['sample_collection_date'], true);

                // Add match confidence based on score
                if ($duplicate['match_score'] >= 100) {
                    $duplicate['match_confidence'] = 'exact_id';
                } elseif ($duplicate['match_score'] >= 95) {
                    $duplicate['match_confidence'] = 'exact_full_name';
                } elseif ($duplicate['match_score'] >= 90) {
                    $duplicate['match_confidence'] = 'exact_first_name';
                } elseif ($duplicate['match_score'] >= 85) {
                    $duplicate['match_confidence'] = 'exact_last_name';
                } else {
                    $duplicate['match_confidence'] = 'partial';
                }
            }

            // Overall risk assessment
            if ($highRiskCount > 0) {
                $riskLevel = 'high';
            } elseif ($mediumRiskCount > 0) {
                $riskLevel = 'medium';
            }

            return [
                'isDuplicate' => true,
                'duplicates' => $duplicates,
                'duplicateCount' => count($duplicates),
                'riskLevel' => $riskLevel,
                'highRiskCount' => $highRiskCount,
                'mediumRiskCount' => $mediumRiskCount,
                'lowRiskCount' => count($duplicates) - $highRiskCount - $mediumRiskCount,
                'message' => "Found " . count($duplicates) . " potential duplicate(s) within $withinDays days",
                'withinDays' => $withinDays,
                'searchCriteria' => [
                    'patientId' => $patientId,
                    'patientFirstName' => $patientFirstName,
                    'patientLastName' => $patientLastName,
                    'facilityId' => $facilityId,
                    'labId' => $labId,
                    'collectionDate' => $collectionDate,
                    'testType' => $testType
                ]
            ];
        } catch (Throwable $e) {
            LoggerUtility::logError("Duplicate detection error: " . $e->getMessage(), [
                'vlFulldata' => $vlFulldata,
                'testType' => $testType,
                'query' => $query ?? 'Query not built',
                'params' => $finalParams ?? 'Params not built',
                'trace' => $e->getTraceAsString()
            ]);

            return [
                'isDuplicate' => false,
                'error' => 'Error during duplicate detection: ' . $e->getMessage()
            ];
        }
    }

    /**
     * Handle duplicate detection with full flow including risk-based actions.
     * Returns structured result for caller to handle blocking/warnings.
     *
     * @param array $sampleData Sample data array with column names
     * @param string $testType Test type (vl, eid, tb, etc.)
     * @param int|null $excludeSampleId Sample ID to exclude (for updates)
     * @param int $withinDays Days to check for duplicates
     * @param string $transactionId Transaction ID for response
     * @param string $appSampleCode App sample code for response/logging
     * @return array Result with shouldBlock, blockedResponse, duplicateWarning, duplicateInfo, counters
     */
    public function handleDuplicateDetection(
        array $sampleData,
        string $testType,
        ?int $excludeSampleId = null,
        int $withinDays = 7,
        string $transactionId = '',
        string $appSampleCode = ''
    ): array {
        $result = [
            'shouldBlock' => false,
            'blockedResponse' => null,
            'duplicateWarning' => null,
            'duplicateInfo' => null,
            'counters' => [
                'blocked' => 0,
                'warning' => 0
            ]
        ];

        try {
            // Set exclude ID for the detection query
            if ($excludeSampleId !== null) {
                $sampleData['excludeSampleId'] = $excludeSampleId;
            }

            $duplicateCheck = $this->detectDuplicateSample($sampleData, $testType, $withinDays, true);

            // Clean up
            unset($sampleData['excludeSampleId']);

            if (!($duplicateCheck['isDuplicate'] ?? false)) {
                return $result;
            }

            $riskLevel = $duplicateCheck['riskLevel'];
            $duplicateCount = $duplicateCheck['duplicateCount'];

            // Build duplicate info for response/form attributes
            $duplicateInfo = [
                'detected' => true,
                'riskLevel' => $riskLevel,
                'duplicateCount' => $duplicateCount,
                'withinDays' => $duplicateCheck['withinDays'],
                'searchCriteria' => $duplicateCheck['searchCriteria'] ?? [],
                'duplicates' => array_map(fn($dup): array => [
                    'sampleCode' => $dup['sample_code'] ?? $dup['remote_sample_code'] ?? $dup['app_sample_code'] ?? null,
                    'collectionDate' => $dup['sample_collection_date_formatted'] ?? null,
                    'daysDifference' => $dup['days_abs_difference'] ?? null,
                    'facility' => $dup['facility_name'] ?? null,
                    'lab' => $dup['lab_name'] ?? null,
                    'matchConfidence' => $dup['match_confidence'] ?? null,
                    'riskLevel' => $dup['risk_level'] ?? null
                ], array_slice($duplicateCheck['duplicates'] ?? [], 0, 5))
            ];

            $result['duplicateInfo'] = $duplicateInfo;

            // Log duplicate detection
            LoggerUtility::logInfo("Duplicate sample detected", [
                'appSampleCode' => $appSampleCode,
                'testType' => $testType,
                'riskLevel' => $riskLevel,
                'duplicateCount' => $duplicateCount,
                'action' => $riskLevel === 'high' ? 'blocked' : 'allowed_with_warning'
            ]);

            // Handle based on risk level
            switch ($riskLevel) {
                case 'high':
                    // Block high-risk duplicates (within 1 day)
                    $result['shouldBlock'] = true;
                    $result['counters']['blocked'] = 1;
                    $result['blockedResponse'] = [
                        'transactionId' => $transactionId,
                        'appSampleCode' => $appSampleCode ?: null,
                        'status' => 'failed',
                        'action' => 'blocked_duplicate',
                        'message' => _translate("Potential duplicate sample detected within 1 day"),
                        'duplicateInfo' => $duplicateInfo
                    ];
                    break;

                case 'medium':
                    // Warn but allow medium-risk duplicates (2-3 days)
                    $result['counters']['warning'] = 1;
                    $result['duplicateWarning'] = [
                        'detected' => true,
                        'riskLevel' => $riskLevel,
                        'count' => $duplicateCount,
                        'withinDays' => $duplicateCheck['withinDays'],
                        'message' => _translate("Medium-risk duplicate detected") . " ($duplicateCount duplicates within {$duplicateCheck['withinDays']} days)"
                    ];
                    break;

                case 'low':
                    // Log low-risk duplicates for monitoring (4-7 days)
                    $result['duplicateWarning'] = [
                        'detected' => true,
                        'riskLevel' => $riskLevel,
                        'count' => $duplicateCount,
                        'withinDays' => $duplicateCheck['withinDays']
                    ];
                    break;
            }
        } catch (Throwable $e) {
            // Log error but don't block the sample
            LoggerUtility::logError("Duplicate detection failed for sample", [
                'appSampleCode' => $appSampleCode,
                'testType' => $testType,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            // Store error info for debugging
            $result['duplicateInfo'] = [
                'detected' => false,
                'error' => $e->getMessage(),
                'timestamp' => DateUtility::getCurrentDateTime()
            ];
        }

        return $result;
    }

    /**
     * Normalize string values for consistent comparison
     *
     * @param string|null $value
     * @return string|null
     */
    private function normalizeString(?string $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        // Trim whitespace and convert to uppercase for consistent comparison
        $normalized = trim(strtoupper($value));

        return $normalized === '' ? null : $normalized;
    }

    /**
     * Patient duplicate analysis
     */
    public function getPatientDuplicateAnalysis(string $patientIdentifier, string $testType = 'vl', ?int $facilityId = null, int $dayRange = 30): array
    {
        try {
            $table = TestsService::getTestTableName($testType);
            $primaryColumn = TestsService::getPrimaryColumn($testType);
            $patientIdColumn = TestsService::getPatientIdColumn($testType);
            $patientFirstNameColumn = TestsService::getPatientFirstNameColumn($testType);
            $patientLastNameColumn = TestsService::getPatientLastNameColumn($testType);

            $whereConditions = [];
            $queryParams = [];

            $normalizedIdentifier = $this->normalizeString($patientIdentifier);

            // Patient identification
            $whereConditions[] = "(
                COALESCE(UPPER(TRIM($patientIdColumn)), '') = ?
                OR COALESCE(UPPER(TRIM($patientFirstNameColumn)), '') LIKE ?
                OR COALESCE(UPPER(TRIM($patientLastNameColumn)), '') LIKE ?
                OR UPPER(TRIM(CONCAT(COALESCE($patientFirstNameColumn, ''), ' ', COALESCE($patientLastNameColumn, '')))) LIKE ?
            )";
            $queryParams[] = $normalizedIdentifier;
            $queryParams[] = "%$normalizedIdentifier%";
            $queryParams[] = "%$normalizedIdentifier%";
            $queryParams[] = "%$normalizedIdentifier%";

            // Date range
            $startDate = date('Y-m-d H:i:s', strtotime("-$dayRange days"));
            $whereConditions[] = "sample_collection_date >= ?";
            $queryParams[] = $startDate;

            // Facility filter
            if ($facilityId) {
                $whereConditions[] = "facility_id = ?";
                $queryParams[] = $facilityId;
            }

            $whereConditions[] = "sample_collection_date IS NOT NULL";
            $whereConditions[] = "(
                COALESCE(TRIM($patientIdColumn), '') != ''
                OR
                (COALESCE(TRIM($patientFirstNameColumn), '') != '' AND COALESCE(TRIM($patientLastNameColumn), '') != '')
            )";

            $whereClause = implode(' AND ', $whereConditions);

            $query = "
                SELECT
                    $primaryColumn,
                    COALESCE(TRIM($patientIdColumn), '') as patient_id,
                    COALESCE(TRIM($patientFirstNameColumn), '') as patient_first_name,
                    COALESCE(TRIM($patientLastNameColumn), '') as patient_last_name,
                    sample_collection_date,
                    facility_id,
                    lab_id,
                    COALESCE(source_of_request, 'manual') as source_of_request,
                    sample_code,
                    result_status,
                    request_created_datetime,
                    DATE(sample_collection_date) as collection_date_only
                FROM $table
                WHERE $whereClause
                ORDER BY sample_collection_date DESC
            ";

            /** @var DatabaseService $db */
            $db = $this->db ?? ContainerRegistry::get(DatabaseService::class);
            $samples = $db->rawQuery($query, $queryParams);

            // Group samples by date to identify clusters
            $sampleGroups = [];
            foreach ($samples as $sample) {
                $dateKey = $sample['collection_date_only'];
                $sampleGroups[$dateKey][] = $sample;
            }

            // Identify duplicate groups (same day collections)
            $duplicateGroups = array_filter($sampleGroups, fn($group): bool => count($group) > 1);

            return [
                'totalSamples' => count($samples),
                'duplicateGroups' => count($duplicateGroups),
                'duplicateSamples' => array_sum(array_map('count', $duplicateGroups)),
                'samples' => $samples,
                'groupedByDate' => $sampleGroups,
                'duplicateGroupsData' => $duplicateGroups,
                'searchTerm' => $normalizedIdentifier
            ];
        } catch (Throwable $e) {
            LoggerUtility::logError("Patient duplicate analysis error: " . $e->getMessage());
            return ['error' => $e->getMessage()];
        }
    }

    /**
     * Whether a printed manifest shows patient names.
     *
     * A manifest's own choice, made on Add/Edit Manifest, wins. A manifest saved
     * before that choice existed (NULL), or none at all (a new one), follows the
     * module's "Show participant name in manifest" setting. VL and CD4 have always
     * printed names unless that setting says no; the other modules only when it
     * says yes. Kept as it was, so no manifest changes on a reprint.
     *
     * @param array<string, mixed>|null $manifest a specimen_manifests row
     */
    public function showsPatientNamesOnManifest(string $module, ?array $manifest = null): bool
    {
        $own = $manifest['show_patient_names'] ?? null;
        if ($own === 'yes' || $own === 'no') {
            return $own === 'yes';
        }

        $prefix = $module === 'generic-tests' ? 'generic' : $module;
        $setting = $this->commonService->getGlobalConfig("{$prefix}_show_participant_name_in_manifest");

        return in_array($module, ['vl', 'cd4'], true) ? $setting !== 'no' : $setting === 'yes';
    }

    /**
     * Patient identifiers as a person reads them, for a printed manifest.
     *
     * A request saved with patient data encryption on stores its patient id and
     * names encrypted (is_encrypted = 'yes'). The manifests printed them as they
     * were stored, so an encrypted sample showed ciphertext.
     *
     * The full name is put together here too, for the same reason: joined in
     * SQL it joined ciphertext, and some manifests joined it with no space.
     *
     * @param list<array<string, mixed>> $rows each carrying is_encrypted
     * @param list<string> $columns the patient columns the manifest prints
     * @param list<string> $nameColumns joined, in order, into patient_fullname
     * @return list<array<string, mixed>>
     */
    public function decryptManifestRows(array $rows, array $columns, array $nameColumns = []): array
    {
        $key = null;
        foreach ($rows as $i => $row) {
            if (($row['is_encrypted'] ?? null) === 'yes') {
                $key ??= (string) $this->commonService->getGlobalConfig('key');
                foreach ($columns as $column) {
                    if (isset($row[$column]) && $row[$column] !== '') {
                        $rows[$i][$column] = CommonService::crypto('decrypt', (string) $row[$column], $key);
                    }
                }
            }
            if ($nameColumns !== []) {
                $parts = array_map(static fn($column) => trim((string) ($rows[$i][$column] ?? '')), $nameColumns);
                $rows[$i]['patient_fullname'] = implode(' ', array_filter($parts, static fn($part) => $part !== ''));
            }
        }
        return $rows;
    }

    /**
     * The condition a manifest print adds to its sample query, so a session
     * acting as one lab (cloud-LIS) prints only its own samples.
     *
     * A referral manifest travels from the referring lab to the one it refers
     * to, and either may print it. Empty for everyone not acting as one lab.
     */
    public function manifestPrintScope(bool $referral = false, string $alias = 'vl'): string
    {
        $scope = $this->commonService->labScopeWhere($alias);
        if ($scope === '') {
            return '';
        }
        if ($referral) {
            return ' AND ' . self::referralScope($alias, (int) ($_SESSION['labId'] ?? 0)) . ' ';
        }
        return " AND $scope ";
    }

    /**
     * The condition that keeps a COVID-19 confirmation manifest page to the samples
     * this session may see: its own lab's, and for an STS user mapped to facilities,
     * those facilities'. Empty for everyone else.
     */
    public function confirmationManifestScope(string $alias = 'vl'): string
    {
        $scope = $this->manifestPrintScope(alias: $alias);
        if ($this->commonService->isSTSInstance() && !empty($_SESSION['facilityMap'])) {
            $scope .= " AND $alias.facility_id IN (" . $this->db->inIntList($_SESSION['facilityMap']) . ') ';
        }
        return $scope;
    }

    /** The samples of a referral a lab sent or receives. */
    private static function referralScope(string $alias, int $labId): string
    {
        // No lab sends or receives a referral for an operator with no lab.
        if ($labId <= 0) {
            return '(1=0)';
        }
        return "($alias.referred_by_lab_id = $labId OR $alias.referred_to_lab_id = $labId)";
    }

    /**
     * Whether this session may print these manifests, and so record the print
     * and mark them dispatched.
     *
     * A session acting as one lab prints a manifest bound for that lab. A manifest
     * bound for no lab it prints only when the manifest holds a sample the lab can
     * see: one of its own, or one no lab has yet. A referral manifest it prints only
     * when it sent or receives one of the manifest's samples. A sample on another
     * manifest in the same print does not count.
     *
     * The samples are looked up in the table the print reads, so the rule does not
     * depend on how each print builds its own sample query.
     *
     * @param list<array<string, mixed>> $manifests specimen_manifests rows
     * @param string $sampleTable the test table the print reads its samples from
     */
    public function mayPrintManifests(array $manifests, string $sampleTable, bool $referral = false): bool
    {
        if (!in_array($sampleTable, array_column(TestsService::getTestTypes(), 'tableName'), true)) {
            throw new InvalidArgumentException("Not a test table: $sampleTable");
        }
        $labScope = $this->commonService->labScopeWhere($sampleTable);
        if ($labScope === '') {
            return true;
        }
        if ($manifests === []) {
            return false;
        }

        $labId = (int) ($_SESSION['labId'] ?? 0);
        $needSamples = [];
        foreach ($manifests as $manifest) {
            $manifestLab = (int) ($manifest['lab_id'] ?? 0);
            if ($referral) {
                $needSamples[] = (string) ($manifest['manifest_code'] ?? '');
            } elseif ($manifestLab > 0 && $manifestLab !== $labId) {
                return false;
            } elseif ($manifestLab <= 0) {
                $needSamples[] = (int) ($manifest['manifest_id'] ?? 0);
            }
        }
        if ($needSamples === []) {
            return true;
        }

        // The same conditions the prints add to their own sample queries.
        $needSamples = array_values(array_unique($needSamples));
        $placeholders = implode(',', array_fill(0, count($needSamples), '?'));
        [$column, $visible] = $referral
            ? ['referral_manifest_code', self::referralScope($sampleTable, $labId)]
            : ['sample_package_id', $labScope];
        $rows = $this->db->rawQuery(
            "SELECT DISTINCT $sampleTable.$column AS manifest FROM $sampleTable
                WHERE $sampleTable.$column IN ($placeholders) AND $visible",
            $needSamples
        );
        return count($rows ?: []) === count($needSamples);
    }
}
