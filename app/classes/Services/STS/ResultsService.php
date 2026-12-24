<?php

namespace App\Services\STS;

use Throwable;
use RuntimeException;
use App\Services\EidService;
use App\Services\TestsService;
use App\Services\UsersService;
use App\Utilities\DateUtility;
use App\Utilities\JsonUtility;
use App\Utilities\MiscUtility;
use App\Services\CommonService;
use App\Utilities\LoggerUtility;
use App\Services\DatabaseService;
use App\Registries\ContainerRegistry;
use App\Services\TestRequestsService;
use App\Services\TestAttemptService;
use App\Services\RejectionReasonMappingService;
use App\Utilities\SampleCodeVariantUtility;
use App\Utilities\QueryLoggerUtility;
use App\Abstracts\AbstractTestService;
use App\Exceptions\SystemException;
use App\Utilities\HeldBackPatient;
use App\Utilities\ResultSyncPayload;
use App\Utilities\TestedSampleRule;

use const COUNTRY\CAMEROON;
use const COUNTRY\DRC;

final class ResultsService
{
    protected DatabaseService $db;
    protected string $testType;
    protected string $tableName;
    protected string $primaryKeyName;

    /** @var AbstractTestService $testTypeService */
    protected $testTypeService;
    protected $fieldsToRemoveForAcceptedResults = [];
    protected $unwantedColumns = [];

    /**
     * What an analyzer reported about the run rather than the result: filled in on a
     * lab after the result was saved, from the analyzer's stored message, without
     * touching the lab's last_modified_datetime.
     */
    public const RUN_DETAIL_COLUMNS = [
        'assay_name', 'lot_number', 'lot_expiration_date', 'instrument_model', 'instrument_serial',
        'analyzer_run_id', 'analyzer_message', 'analyzer_readings',
    ];

    /**
     * The form_attributes key that names the lab whose result upload made a row's
     * latest change, and the last_modified_datetime that upload set. That lab holds
     * this version already, so its request pulls leave the row out
     * (RequestsService). Only the STS writes the key: a lab's copy of it is dropped.
     */
    public const RESULTS_FROM_LAB = 'resultsFromLab';

    public function __construct(
        DatabaseService $db,
        protected CommonService $commonService,
        protected UsersService $usersService,
        protected TestRequestsService $testRequestsService,
        protected RejectionReasonMappingService $rejectionReasonMappingService,
        protected TestAttemptService $attempts
    ) {
        $this->db = $db ?? ContainerRegistry::get(DatabaseService::class);
    }


    private function setTestType(string $testType): void
    {
        $this->testType = $testType;
        $this->tableName = TestsService::getTestTableName($testType);
        $this->primaryKeyName = TestsService::getPrimaryColumn($testType);
        $serviceClass = TestsService::getTestServiceClass($testType);

        $this->testTypeService = ContainerRegistry::get($serviceClass);
    }

    /**
     * Upsert referral manifests into specimen_manifests.
     *
     * Rules:
     * - Only process rows with `manifest_type = 'referral'`
     * - Force/ensure `test_type = $testType`
     * - Keyed by `manifest_code` (required). If missing → skip + log.
     * - If row exists and values are unchanged (except timestamps) → skip.
     * - Uses only columns present in the local table (guards extra fields).
     *
     * @param string $testType
     * @param array<int,array<string,mixed>> $manifests
     * @return array{inserted:int,updated:int,skipped:int,errors:int}
     */
    public function receiveReferralManifests(string $testType, array $manifests): array
    {
        $stats = ['inserted' => 0, 'updated' => 0, 'skipped' => 0, 'errors' => 0];

        if ($manifests === []) {
            return $stats;
        }

        // Columns we never accept from remote for safety
        $unwantedColumns = [
            'manifest_id',            // PK
        ];

        // Allow only known columns for specimen_manifests
        $localFields = $this->commonService->getTableFieldsAsArray('specimen_manifests', $unwantedColumns);

        foreach ($manifests as $idx => $row) {
            try {
                if (empty($row) || !is_array($row)) {
                    $stats['skipped']++;
                    continue;
                }

                // We only accept referral manifests here
                if (isset($row['manifest_type']) && $row['manifest_type'] !== 'referral') {
                    $stats['skipped']++;
                    continue;
                }

                // manifest_code is required
                // A code that is not text or a number (JSON true, a list) would
                // match no manifest or, read loosely, every manifest.
                $manifestCode = $row['manifest_code'] ?? null;
                $manifestCode = is_string($manifestCode) || is_int($manifestCode) ? trim((string) $manifestCode) : '';
                if ($manifestCode === '') {
                    $stats['skipped']++;
                    LoggerUtility::logWarning("receiveReferralManifests skip: missing manifest_code at index $idx");
                    continue;
                }

                // Normalize/force important fields
                $row = MiscUtility::arrayEmptyStringsToNull($row);
                $row['manifest_type'] = 'referral';
                $row['test_type'] = $testType; // enforce consistency with the envelope

                // If remote didn't set last_modified_datetime, set now (keeps audit/logical order sane)
                $row['last_modified_datetime'] ??= DateUtility::getCurrentDateTime();

                // Only the columns the lab sent that this table has: one the lab does
                // not have is left alone, not set to NULL.
                $incoming = array_intersect_key($row, $localFields);

                // Find existing by manifest_code
                $this->db->reset();
                $this->db->whereEq('manifest_code', $manifestCode);
                $existing = $this->db->getOne('specimen_manifests');

                // Compare ignoring commonly changing timestamps we set locally
                $compareIgnore = ['last_modified_datetime'];
                if (!empty($existing)) {
                    $same = MiscUtility::isArrayEqual($incoming, $existing, $compareIgnore);
                    if ($same) {
                        $stats['skipped']++;
                        continue;
                    }

                    // UPDATE
                    $this->db->reset();
                    $this->db->whereEq('manifest_code', $manifestCode);
                    if ($this->db->update('specimen_manifests', $incoming) === false) {
                        throw new SystemException('Failed to update specimen_manifests for ' . $manifestCode);
                    }
                    $stats['updated']++;
                } else {
                    // INSERT
                    if ($this->db->insert('specimen_manifests', $incoming) === false) {
                        throw new SystemException('Failed to insert specimen_manifests for ' . $manifestCode);
                    }
                    $stats['inserted']++;
                }
            } catch (Throwable $e) {
                $stats['errors']++;
                LoggerUtility::logError('receiveReferralManifests error: ' . $e->getMessage(), [
                    'test_type' => $testType,
                    'manifest_code' => $row['manifest_code'] ?? null,
                    'trace' => $e->getTraceAsString(),
                    'last_db_error' => $this->db->getLastError(),
                    'last_db_query' => $this->db->getLastQuery(),
                ]);
            }
        }

        return $stats;
    }


    /**
     * Accepts decoded v2 requests and legacy JSON-string callers.
     *
     * Returns the sample codes saved, or with $ackByUniqueId the lab's own
     * identifier for each saved record: its unique_id, else its sample code.
     * The saved code can be a numbered variant, which the lab could not match.
     */
    public function receiveResults($testType, $jsonResponse, $isSilent = false, bool $ackByUniqueId = false): array
    {
        $this->setTestType($testType);

        //remove unwanted columns
        $unwantedColumns = [
            $this->primaryKeyName,
            'sample_package_id',
            'sample_package_code',
            'request_created_by',
            'result_printed_on_sts_datetime',
            'result_printed_datetime',
            // The lab's own batch number: batch ids are local to each install, so
            // here it names an unrelated STS batch with the same number. The STS
            // row keeps its own, as the lab drops the STS's on its side.
            'sample_batch_id',
        ];

        // Create an array with all column names set to null
        $localDbFieldArray = $this->commonService->getTableFieldsAsArray($this->tableName, $unwantedColumns);
        $withARequiredDefault = array_flip($this->db->columnsWithARequiredDefault($this->tableName));

        $sampleCodes = $facilityIds = [];
        $labIdentifiers = [];
        $savedPrimaryKeys = [];
        $labId = null;

        $parsedData = ResultSyncPayload::decode($jsonResponse);
        if ($parsedData !== null) {

            $resultData = [];
            foreach ($parsedData as $name => $data) {
                if ($name === 'labId') {
                    $labId = $data;
                } elseif ($name === 'results') {
                    $resultData = $data;
                }
            }
            $counter = 0;
            foreach ($resultData as $dataFromLIS) {
                // Per record: the catch below logs it, and must not name the previous one.
                $localRecord = null;
                try {
                    if (empty($dataFromLIS) || !is_array($dataFromLIS)) {
                        continue;
                    }
                    $id = false;
                    $primaryKeyValue = null;
                    $counter++;
                    if ($testType == "covid19" || $testType == "generic-tests" || $testType == "tb") {
                        $originalLISRecord = $dataFromLIS['form_data'] ?? [];
                    } else {
                        $originalLISRecord = $dataFromLIS;
                    }

                    // Checked before the transaction opens: skipping a record with
                    // its transaction open left every later record in the batch
                    // inside it, uncommitted, while the lab was told they were saved.
                    if (empty($originalLISRecord) || !is_array($originalLISRecord)) {
                        continue;
                    }
                    $this->db->beginTransaction();

                    // nullify empty strings
                    $originalLISRecord = MiscUtility::arrayEmptyStringsToNull($originalLISRecord);

                    // Only the columns the lab sent that this table has. A column the
                    // lab does not have (it runs an older release) is left out rather
                    // than set to NULL: NULL blanked the STS's value on every update
                    // and made an insert fail outright on a NOT NULL column.
                    $resultFromLab = array_intersect_key($originalLISRecord, $localDbFieldArray);
                    // The same for a column the lab sent empty and this table does not
                    // allow to be: MySQL refused the whole result, each time the lab sent it.
                    // Only where the column has a default. The status has none, so a result
                    // sent without one is still refused, and never takes the old approval.
                    $resultFromLab = array_filter(
                        $resultFromLab,
                        static fn(mixed $value, string $column): bool =>
                            $value !== null || !isset($withARequiredDefault[$column]),
                        ARRAY_FILTER_USE_BOTH
                    );

                    // An approver id is checked even with no name: a lab's own
                    // sender sends none for an approver it no longer has.
                    // Not empty(): "0" is an id.
                    if (
                        !empty($originalLISRecord['approved_by_name'])
                        || trim((string) ($originalLISRecord['result_approved_by'] ?? '')) !== ''
                    ) {
                        $resultFromLab['result_approved_by'] = $this->approverOnSts(
                            $originalLISRecord['result_approved_by'] ?? null,
                            (string) ($originalLISRecord['approved_by_name'] ?? ''),
                            $labId
                        );
                    }

                    //data_sync = 1 means data sync done. data_sync = 0 means sync is not yet done.
                    $resultFromLab['data_sync'] = 1;
                    $resultFromLab['last_modified_datetime'] = DateUtility::getCurrentDateTime();

                    // Mirror is_result_finalized to the result text presence.
                    // Historically STS sync wrote the result without flipping the
                    // flag, which surfaced as the "Accepted without result entered"
                    // hygiene anomaly on the TB Cascade Report.
                    if ($testType === 'tb'
                        && isset($resultFromLab['result'])
                        && trim((string) $resultFromLab['result']) !== ''
                    ) {
                        $resultFromLab['is_result_finalized'] = 'yes';
                    } elseif (
                        $testType === 'tb'
                        && array_key_exists('result', $originalLISRecord)
                        && array_key_exists('is_result_finalized', $originalLISRecord)
                        && $originalLISRecord['is_result_finalized'] === null
                    ) {
                        // Sent empty with no result: a result the lab cleared is not final.
                        $resultFromLab['is_result_finalized'] = 'no';
                    }

                    // if (
                    //     $resultFromLab['result_status'] != SAMPLE_STATUS\ACCEPTED &&
                    //     $resultFromLab['result_status'] != SAMPLE_STATUS\REJECTED
                    // ) {
                    //     $keysToRemove = [
                    //         'result',
                    //         'is_sample_rejected',
                    //         'reason_for_sample_rejection'
                    //     ];
                    //     $resultFromLab = MiscUtility::excludeKeys($resultFromLab, $keysToRemove);
                    // }

                    $localRecord = $this->testRequestsService->findMatchingLocalRecord($resultFromLab, $this->tableName, $this->primaryKeyName);
                    // Who owns the sample as stored, before this update can change it.
                    $storedOwner = empty($localRecord) ? [] : $this->storedOwner($localRecord[$this->primaryKeyName]);

                    $sentTests = $dataFromLIS['data_from_tests'] ?? null;
                    if (
                        $this->wasMovedAwayFrom($storedOwner, $labId)
                        && (
                            !TestedSampleRule::isTested($testType, $originalLISRecord, $sentTests)
                            || TestedSampleRule::isSetAside($testType, $originalLISRecord, $sentTests)
                        )
                    ) {
                        // The lab's copy of a sample moved to another lab, sent before it
                        // cancelled it: taken as delivered and not saved, so the lab stops
                        // sending it and the sample stays with the lab it was moved to.
                        // A rejection without a result is no test: Move Manifest lets the
                        // mover send such a sample on, and the old lab cannot undo that.
                        $this->db->rollbackTransaction();
                        $labIdentifier = trim((string) ($originalLISRecord['unique_id'] ?? ''))
                            ?: trim((string) ($originalLISRecord['sample_code'] ?? ''));
                        if ($labIdentifier !== '') {
                            $labIdentifiers[] = $labIdentifier;
                        }
                        if (isset($resultFromLab['sample_code'])) {
                            $sampleCodes[] = $resultFromLab['sample_code'];
                        }
                        continue;
                    }

                    $resultFromLab = $this->keepTestingLab($resultFromLab, $localRecord, $labId);
                    $resultFromLab = self::keepWhatAWholeNumberLost($resultFromLab, $localRecord ?: []);
                    $resultFromLab = $this->keepOutreachDistrict($resultFromLab, $localRecord ?: []);
                    // This country's labs counted the infant's age to the day of typing before
                    // 5.9.30, and a lab can send such an age long after. See
                    // run-once/recalculate-infant-ages-at-collection.php.
                    if ($testType === 'eid' && (int) $this->commonService->getGlobalConfig('vl_form') === DRC) {
                        $resultFromLab = [...$resultFromLab, ...EidService::recordedAgeAtCollection($resultFromLab)];
                    }

                    if ($testType === 'vl' && (int) $this->commonService->getGlobalConfig('vl_form') === CAMEROON) {
                        [$resultFromLab, $localRecord] = $this->eraseWithheldPatient(
                            $resultFromLab,
                            $localRecord ?: [],
                            (int) $labId
                        );
                    }

                    // Recorded only when the lab held the STS's latest version: a row
                    // new here, or one it has (data_sync 1). A change made on the STS
                    // and not yet delivered (0, or 2 in flight) is not in the lab's
                    // copy, so the row must still reach the lab in its next pull.
                    $labHadLatest = empty($localRecord) || (int) ($localRecord['data_sync'] ?? 0) === 1;
                    $incomingAttributes = $resultFromLab['form_attributes'] ?? null;
                    $resultFromLab['form_attributes'] = $this->buildSafeFormAttributesExpression(
                        $localRecord['form_attributes'] ?? null,
                        $incomingAttributes,
                        empty($labId) || !$labHadLatest ? null : [
                            'labId' => (string) $labId,
                            'at' => $resultFromLab['last_modified_datetime'],
                        ]
                    );

                    // Two instances can mint the same sample code for the same
                    // testing lab, and the unique index on (sample_code, lab_id)
                    // then refuses the second. Left alone that rolls back the
                    // whole record and the result is lost, so the arriving
                    // sample takes a numbered variant of the code instead.
                    $resultFromLab = $this->resolveSampleCodeConflict($resultFromLab, $localRecord, $labId);

                    // reason_for_sample_rejection arrives as the LAB's own reason id, and
                    // a reason it created from the "Other" box exists only on that lab.
                    // Swap it for this server's equivalent where the lab's metadata sync
                    // has said what it means; left untouched otherwise, because a wrong
                    // reason is worse than an unresolved one.
                    $resultFromLab = $this->rejectionReasonMappingService->translateIncoming(
                        $resultFromLab,
                        $this->testType,
                        $labId
                    );

                    // Now we update/insert the record
                    if (!empty($localRecord)) {

                        $primaryKeyValue = $localRecord[$this->primaryKeyName];
                        if (MiscUtility::isArrayEqual($resultFromLab, $localRecord, ['last_modified_datetime', 'form_attributes'])) {
                            $id = true; // treating as updated as the incoming data is same as local
                        } else {

                            // The assay and reagent lot of a result the lab filled in later,
                            // from the analyzer's stored message, are no new result: the row
                            // keeps its timestamp, as on the lab, so it does not come back to
                            // the top of the grids or out again to anyone polling for changes.
                            $runDetailsOnly = MiscUtility::isArrayEqual(
                                $resultFromLab,
                                $localRecord,
                                ['last_modified_datetime', 'form_attributes', ...self::RUN_DETAIL_COLUMNS]
                            );
                            if ($isSilent || $runDetailsOnly) {
                                unset($resultFromLab['last_modified_datetime']);
                                // The row keeps its timestamp, so it keeps the record of who set it.
                                $resultFromLab['form_attributes'] = $this->buildSafeFormAttributesExpression(
                                    $localRecord['form_attributes'] ?? null,
                                    $incomingAttributes
                                );
                            }
                            // A repeat replacing a failed run: the failed run is kept first, as
                            // the lab keeps it, so the STS can count and list re-tests too.
                            $this->attempts->keepFailedRunReplacedBySync(
                                $this->testType,
                                (int) $primaryKeyValue,
                                $resultFromLab
                            );
                            $this->db->whereEq($this->primaryKeyName, $localRecord[$this->primaryKeyName]);
                            $id = $this->db->update($this->tableName, $resultFromLab);
                        }
                    } elseif (!TestRequestsService::hasUsableIdentity($resultFromLab)) {
                        // Nothing matched, but there was also nothing to match
                        // on, so this is not a new record -- inserting it would
                        // create a row that the next batch from the same lab
                        // would fail to find and insert all over again.
                        LoggerUtility::logError('Skipped an unidentifiable result received from a lab', [
                            'reason' => 'no remote_sample_code, no unique_id, and no sample_code paired with a lab or facility',
                            'test_type' => $this->testType,
                            'sample_code' => $resultFromLab['sample_code'] ?? null,
                            'synced_from_lab_id' => $labId,
                        ]);
                        $this->db->rollbackTransaction();
                        continue;
                    } else {
                        // $id = $this->db->insert($this->tableName, $resultFromLab);
                        // $primaryKeyValue = $this->db->getInsertId();

                        for ($attempt = 0; $attempt < 3; $attempt++) {
                            try {
                                $id = $this->db->insert($this->tableName, $resultFromLab);
                                $primaryKeyValue = $this->db->getInsertId();
                                if ($id === false) {
                                    throw new RuntimeException('Insert failed after retries');
                                }
                                break;
                            } catch (Throwable $e) {
                                LoggerUtility::logWarning("Insert retry attempt $attempt due to: " . $e->getMessage());

                                if ($attempt >= 2 || !str_contains($e->getMessage(), 'Lock wait timeout')) {
                                    throw $e;
                                }
                                usleep(100000); // backoff before retry
                            }
                        }
                    }
                    // Sub-table sync for test types with additional data
                    $testRows = $dataFromLIS['data_from_tests'] ?? null;
                    if ($testType == "covid19") {
                        $this->syncTestRows('covid19_tests', 'covid19_id', $primaryKeyValue, self::unwrapCovid19Tests($testRows), ['test_id', 'data_sync'], $storedOwner, $labId);
                    } elseif ($testType == "generic-tests") {
                        $this->syncTestRows('generic_test_results', 'generic_id', $primaryKeyValue, $testRows, ['test_id', 'data_sync'], $storedOwner, $labId);
                    } elseif ($testType == 'tb') {
                        $this->syncTestRows('tb_tests', 'tb_id', $primaryKeyValue, $testRows, ['tb_test_id', 'data_sync'], $storedOwner, $labId);
                    }

                    if ($id !== false && isset($resultFromLab['sample_code'])) {
                        $sampleCodes[] = $resultFromLab['sample_code'];
                        $facilityIds[] = $resultFromLab['facility_id'] ?? null;
                    }
                    if ($id !== false) {
                        $labIdentifier = trim((string) ($originalLISRecord['unique_id'] ?? ''))
                            ?: trim((string) ($originalLISRecord['sample_code'] ?? ''));
                        if ($labIdentifier !== '') {
                            $labIdentifiers[] = $labIdentifier;
                        }
                    }
                    if ($id !== false && !empty($primaryKeyValue)) {
                        $savedPrimaryKeys[] = $primaryKeyValue;
                    }
                    $this->db->commitTransaction();
                } catch (Throwable $e) {
                    $this->db->rollbackTransaction();
                    $errorId = MiscUtility::generateErrorId();
                    LoggerUtility::logError($e->getMessage(), [
                        'error_id' => $errorId,
                        'line' => $e->getLine(),
                        'file' => $e->getFile(),
                        'test_type' => $this->testType,
                        'local_unique_id' => $localRecord['unique_id'] ?? null,
                        'received_unique_id' => $dataFromLIS['unique_id'] ?? null,
                        'local_sample_code' => $localRecord['sample_code'] ?? null,
                        'received_sample_code' => $dataFromLIS['sample_code'] ?? null,
                        'local_remote_sample_code' => $localRecord['remote_sample_code'] ?? null,
                        'received_remote_sample_code' => $dataFromLIS['remote_sample_code'] ?? null,
                        'local_facility_id' => $localRecord['facility_id'] ?? null,
                        'received_facility_id' => $dataFromLIS['facility_id'] ?? null,
                        'local_lab_id' => $localRecord['lab_id'] ?? null,
                        'received_lab_id' => $dataFromLIS['lab_id'] ?? null,
                        'local_result' => $localRecord['result'] ?? null,
                        'received_result' => $dataFromLIS['result'] ?? null,
                        'synced_from_lab_id' => $labId,
                        'trace' => $e->getTraceAsString(),
                    ]);
                    QueryLoggerUtility::log($errorId . " - " . $e->getFile() . ":" . $e->getLine() . ":" . $this->db->getLastErrno());
                    QueryLoggerUtility::log($errorId . " - " . $this->db->getLastError());
                    QueryLoggerUtility::log($errorId . " - " . $this->db->getLastQuery());
                }
            }

            // A lab activates a collection manifest on its own machine, which
            // holds no copy of it, so the STS learns the package arrived only
            // from these samples coming back with a reception date.
            try {
                $this->testRequestsService->markManifestsReceivedForSamples($testType, $savedPrimaryKeys);
            } catch (Throwable $e) {
                LoggerUtility::logError('Could not mark manifests received: ' . $e->getMessage(), [
                    'test_type' => $this->testType,
                    'synced_from_lab_id' => $labId,
                ]);
            }
        }

        return $ackByUniqueId ? $labIdentifiers : $sampleCodes;
    }

    /**
     * Replaces the STS's test rows for a sample with the set the lab sent.
     *
     * No data_from_tests at all means the sender said nothing about test rows, so
     * the STS keeps what it has. Otherwise the rows belong to the lab doing the
     * testing, as the STS has it stored before this update: the lab the sample was
     * referred to, or else its testing lab.
     *
     * - Once a sample is referred, only the receiving lab's rows are taken. The
     *   referring lab resending later -- it has none, or older ones -- used to
     *   replace the receiving lab's results.
     * - An empty list means the lab deleted its last test, and is taken only from
     *   the lab doing the testing.
     * - A set that matches what the STS holds changes nothing, so a resend does not
     *   fill the audit trail with deletes and reinserts of the same rows.
     *
     * @param array{lab_id?: mixed, referred_to_lab_id?: mixed} $storedOwner
     */
    private function syncTestRows(
        string $table,
        string $foreignKey,
        mixed $parentId,
        mixed $rows,
        array $excludeFields,
        array $storedOwner,
        mixed $senderLabId
    ): void {
        if (!is_array($rows) || empty($parentId)) {
            return;
        }

        $sender = (int) $senderLabId;
        $referredTo = (int) ($storedOwner['referred_to_lab_id'] ?? 0);
        $testingLab = $referredTo ?: (int) ($storedOwner['lab_id'] ?? 0);
        if ($referredTo > 0 && $sender !== $referredTo) {
            return;
        }
        if ($rows === [] && ($sender <= 0 || $sender !== $testingLab)) {
            return;
        }

        $existing = $this->db->rawQuery("SELECT * FROM `$table` WHERE `$foreignKey` = ?", [$parentId]) ?: [];
        $ignored = array_merge($excludeFields, [$foreignKey, 'updated_datetime']);
        if (self::sameTestRows($existing, $rows, $ignored)) {
            return;
        }

        if ($rows === []) {
            $this->db->whereEq($foreignKey, $parentId);
            $this->db->delete($table);
            return;
        }
        $this->commonService->syncSubTable($table, $foreignKey, $parentId, $rows, $excludeFields, [], true);
    }

    /**
     * Whether the incoming rows say what the stored rows say, compared on the
     * columns the lab sent, in any order.
     *
     * @param list<array<string, mixed>> $existing
     * @param array<array-key, mixed>    $incoming
     * @param list<string>               $ignored  ids, the parent key and timestamps
     */
    /**
     * The STS user who approved a lab's result. The lab sends its approver's
     * user_id and name. The id is kept when the STS has that user as one of the
     * lab's, which it does once the lab's users have synced. Otherwise the
     * approver is found by name, among the sending lab's users first: by name
     * alone, a lab's "John Doe" was credited to whichever STS user had that name.
     * With no name, an id that is not the lab's is dropped.
     */
    private function approverOnSts(mixed $sentUserId, string $name, mixed $labId): ?string
    {
        $sentUserId = trim((string) $sentUserId);
        $labId = (int) $labId;
        if ($sentUserId !== '' && $labId > 0) {
            // Only a user of the sending lab, or a lab-sent one no lab or STS login
            // claims: the lab cannot credit its result to another lab's user.
            $this->db->reset();
            $this->db->whereEq('user_id', $sentUserId);
            $this->db->whereRaw('(testing_lab_id = ? OR ' . UsersService::UNCLAIMED_ON_STS_SQL . ')', [$labId]);
            if (!empty($this->db->getOne('user_details', ['user_id']))) {
                return $sentUserId;
            }
        }
        return $this->usersService->getOrCreateUser(
            $name,
            labId: $labId > 0 ? $labId : null,
            unclaimedOnly: true
        );
    }

    private static function sameTestRows(array $existing, array $incoming, array $ignored): bool
    {
        if (count($existing) !== count($incoming)) {
            return false;
        }
        $columns = [];
        foreach ($incoming as $row) {
            if (!is_array($row)) {
                return false;
            }
            $columns += array_flip(array_keys($row));
        }
        $columns = array_diff_key($columns, array_flip($ignored));
        $signature = static function (array $row) use ($columns): string {
            $values = [];
            foreach (array_keys($columns) as $column) {
                $values[$column] = trim((string) ($row[$column] ?? ''));
            }
            ksort($values);
            return json_encode($values) ?: '';
        };
        $a = array_map($signature, $existing);
        $b = array_map($signature, array_values($incoming));
        sort($a);
        sort($b);
        return $a === $b;
    }

    /**
     * A lab that received an Outreach sample before 5.9.32 had no column for its
     * district, and after its upgrade sends an empty one. That is no change by the
     * lab. A lab that gives the sample a clinic does send another facility. The
     * district and place are cleared then, also when an older lab sends neither.
     *
     * A lab that has not yet received a merge of districts still sends the merged one.
     * That one is inactive here, so it does not replace the district the sample moved to.
     *
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $localRecord
     * @return array<string, mixed>
     */
    private function keepOutreachDistrict(array $incoming, array $localRecord): array
    {
        if ($this->testType !== 'generic-tests' || $localRecord === []) {
            return $incoming;
        }
        // Before the stored district is looked at: $localRecord holds only the columns the lab sent.
        $facilityId = (int) ($localRecord['facility_id'] ?? 0);
        if ((int) ($incoming['facility_id'] ?? $facilityId) !== $facilityId) {
            return $incoming + ['collection_district_id' => null, 'collection_place' => null];
        }
        $stored = (int) ($localRecord['collection_district_id'] ?? 0);
        $sent = (int) ($incoming['collection_district_id'] ?? 0);
        if ($stored === 0 || $sent === $stored) {
            return $incoming;
        }
        if ($sent === 0) {
            unset($incoming['collection_district_id'], $incoming['collection_place']);
        } elseif (!empty($this->db->rawQueryOne(
            "SELECT geo_id FROM geographical_divisions WHERE geo_id = ? AND geo_status = 'inactive'",
            [$sent]
        ))) {
            unset($incoming['collection_district_id']);
        }
        return $incoming;
    }

    /**
     * Before 5.9.30 the mother's ARV protocol and the infant's weight were whole
     * numbers, so a lab kept 0 for "Nothing", 3 for "3TC+AZT" and 4 for 3.5 kg. It
     * still sends those after its upgrade, and they are no change by the lab. So a
     * number never replaces a protocol held as text, and 0 replaces none. A weight
     * stays when the lab's is the same one rounded. A lab that corrects 3.5 kg to
     * 4 kg does not change the STS either: the two look alike.
     *
     * @param array<string, mixed> $incoming
     * @param array<string, mixed> $localRecord
     * @return array<string, mixed>
     */
    private static function keepWhatAWholeNumberLost(array $incoming, array $localRecord): array
    {
        $sent = $incoming['mother_arv_protocol'] ?? null;
        $stored = $localRecord['mother_arv_protocol'] ?? null;
        if ($stored !== null && is_numeric($sent) && ((float) $sent === 0.0 || !is_numeric($stored))) {
            unset($incoming['mother_arv_protocol']);
        }

        $sent = $incoming['child_weight'] ?? null;
        $stored = $localRecord['child_weight'] ?? null;
        if (
            $stored !== null && is_numeric($sent) && (float) $sent === floor((float) $sent)
            && abs((float) $sent - (float) $stored) <= 0.5
        ) {
            unset($incoming['child_weight']);
        }
        return $incoming;
    }

    /**
     * Erases the name and ID of a patient the lab now withholds. See HeldBackPatient::eraseStsCopy().
     *
     * Only for the sample's own lab and the same unique ID. A row matched by its sample code
     * can be another lab's patient.
     *
     * @param array<string, mixed> $resultFromLab
     * @param array<string, mixed> $localRecord empty for a sample new to the STS
     * @return array{array<string, mixed>, array<string, mixed>} both, without what is erased
     */
    private function eraseWithheldPatient(array $resultFromLab, array $localRecord, int $senderLabId): array
    {
        if ($localRecord === []) {
            return [HeldBackPatient::eraseStsCopy($resultFromLab, [], 'vl', CAMEROON), []];
        }
        // Read from the table: the matched row holds only the columns the lab sent.
        $saved = $this->db->rawQueryOne(
            "SELECT * FROM `{$this->tableName}` WHERE `{$this->primaryKeyName}` = ?",
            [$localRecord[$this->primaryKeyName]]
        ) ?: [];
        // Where a sample was registered does not change, and later uploads are judged by it.
        if (($saved['remote_sample'] ?? '') !== '') {
            unset($resultFromLab['remote_sample']);
        }
        $savedId = (string) ($saved['unique_id'] ?? '');
        if ($savedId === '' || $savedId !== (string) ($resultFromLab['unique_id'] ?? '')) {
            // Nor does its identity: with the ID of this upload, the next one would erase.
            if ($savedId !== '' && ($resultFromLab['is_encrypted'] ?? null) === 'yes') {
                unset($resultFromLab['unique_id']);
            }
            return [$resultFromLab, $localRecord];
        }
        $owners = [(int) ($saved['lab_id'] ?? 0), (int) ($saved['referring_lab_id'] ?? 0)];
        if ($senderLabId <= 0 || !in_array($senderLabId, $owners, true)) {
            return [$resultFromLab, $localRecord];
        }
        $erased = HeldBackPatient::eraseStsCopy($resultFromLab, $saved, 'vl', CAMEROON);
        if (HeldBackPatient::isWithheldFromSts($erased + $saved, 'vl', CAMEROON) && isset($localRecord['form_attributes'])) {
            $localRecord['form_attributes'] = HeldBackPatient::withoutDuplicateCheck($localRecord['form_attributes']);
        }
        return [$erased, $localRecord];
    }

    /**
     * The sample's testing lab and referral as the STS has them stored.
     *
     * @return array{lab_id?: mixed, referred_to_lab_id?: mixed, referring_lab_id?: mixed}
     */
    private function storedOwner(mixed $primaryKeyValue): array
    {
        $row = $this->db->rawQueryOne(
            "SELECT * FROM `{$this->tableName}` WHERE `{$this->primaryKeyName}` = ?",
            [$primaryKeyValue]
        );
        return is_array($row)
            ? array_intersect_key($row, ['lab_id' => 1, 'referred_to_lab_id' => 1, 'referring_lab_id' => 1])
            : [];
    }

    /**
     * Whether the STS moved this sample away from the sending lab: Move Manifest
     * records the lab each sample came from in referring_lab_id.
     *
     * @param array{lab_id?: mixed, referred_to_lab_id?: mixed, referring_lab_id?: mixed} $storedOwner
     */
    private function wasMovedAwayFrom(array $storedOwner, mixed $senderLabId): bool
    {
        $sender = (int) $senderLabId;
        $owner = (int) ($storedOwner['lab_id'] ?? 0);
        return $sender > 0
            && $owner > 0
            && $owner !== $sender
            && (int) ($storedOwner['referring_lab_id'] ?? 0) === $sender
            && (int) ($storedOwner['referred_to_lab_id'] ?? 0) !== $sender;
    }

    /**
     * COVID-19 test rows arrive keyed by the lab's sample id and then by test id
     * ([labSampleId => [testId => row]]), unlike the flat lists of TB and Custom
     * Tests. Saving that shape as rows wrote one empty row per sample, so it is
     * flattened first; a flat list is left as it is.
     */
    private static function unwrapCovid19Tests(mixed $rows): mixed
    {
        if (!is_array($rows) || $rows === []) {
            return $rows;
        }
        foreach ($rows as $group) {
            if (!is_array($group) || $group === [] || count(array_filter($group, 'is_array')) !== count($group)) {
                return $rows;
            }
        }
        return array_merge(...array_map('array_values', array_values($rows)));
    }

    /**
     * A lab cannot hand a sample to another lab. The testing lab it sends is
     * taken only when it is the sending lab itself; anything else keeps the lab
     * the STS has stored, or becomes the sender when nothing is stored.
     *
     * A lab's copy of a sample does not follow a move made on the STS (Move
     * Manifest), so the lab a sample was moved TO can still hold it under the
     * old lab. Taking that copy's lab undid the move: the samples went back to
     * the old lab and vanished from the new one.
     */
    private function keepTestingLab(array $incoming, array $localRecord, mixed $senderLabId): array
    {
        $sender = (int) $senderLabId;
        if ($sender <= 0 || !array_key_exists('lab_id', $incoming)) {
            return $incoming;
        }
        $sent = (int) $incoming['lab_id'];
        if ($sent === $sender) {
            return $incoming;
        }
        $stored = (int) ($localRecord['lab_id'] ?? 0);
        if ($sent <= 0 && $stored <= 0) {
            return $incoming;
        }
        $kept = $stored > 0 ? $stored : $sender;
        if ($sent !== $kept) {
            LoggerUtility::logWarning('Kept the testing lab of a result whose lab sent another lab', [
                'test_type' => $this->testType,
                'unique_id' => $incoming['unique_id'] ?? null,
                'sent_lab_id' => $incoming['lab_id'],
                'kept_lab_id' => $kept,
                'synced_from_lab_id' => $sender,
            ]);
        }
        $incoming['lab_id'] = $kept;
        return $incoming;
    }

    /**
     * Keeps an arriving sample from being dropped because its code is taken.
     *
     * The code belongs to whoever minted it, and two instances sending work to
     * one lab will mint the same one sooner or later -- see
     * SampleCodeVariantUtility for why nothing prevents that. The sample
     * already holding the code keeps it; this one takes the next free variant.
     *
     * The assignment has to stick. The lab goes on sending the bare code every
     * sync, so a record already carrying a variant is left exactly as it is --
     * otherwise it would be renamed back, collide again, and fail again on
     * every run.
     */
    private function resolveSampleCodeConflict(array $incoming, array $localRecord, $syncedFromLabId = null): array
    {
        $code = trim((string) ($incoming['sample_code'] ?? ''));
        if ($code === '') {
            return $incoming;
        }

        // The unique key is (sample_code, lab_id), and MySQL lets any number of
        // rows share it while lab_id is NULL, so there is nothing to resolve.
        $labId = $incoming['lab_id'] ?? ($localRecord['lab_id'] ?? null);
        if ($labId === null || $labId === '' || (int) $labId <= 0) {
            return $incoming;
        }

        $localCode = trim((string) ($localRecord['sample_code'] ?? ''));
        if ($localCode !== '' && SampleCodeVariantUtility::isVariantOf($localCode, $code)) {
            $incoming['sample_code'] = $localCode;
            return $incoming;
        }

        $rows = $this->db->rawQuery(
            "SELECT `{$this->primaryKeyName}` AS record_id, sample_code
               FROM `{$this->tableName}`
              WHERE lab_id = ?
                AND (sample_code = ? OR sample_code LIKE ? ESCAPE '" . SampleCodeVariantUtility::LIKE_ESCAPE . "')",
            [$labId, $code, SampleCodeVariantUtility::likePattern($code)]
        ) ?: [];

        $ownId = $localRecord[$this->primaryKeyName] ?? null;
        $taken = [];
        foreach ($rows as $row) {
            if ($ownId !== null && (string) $row['record_id'] === (string) $ownId) {
                continue;
            }
            $taken[] = (string) $row['sample_code'];
        }

        if ($taken === []) {
            return $incoming;
        }

        $variant = SampleCodeVariantUtility::nextVariant($code, $taken);
        if ($variant === $code) {
            return $incoming;
        }

        $incoming['sample_code'] = $variant;

        // Logged rather than flagged on the record: the nightly data-issues scan
        // clears every issue row for a record before re-deriving them from the
        // table alone, so a flag written here would not survive the night. Two
        // real samples collided, and the codes and ids below are what it takes
        // to work out which instances minted them.
        LoggerUtility::logWarning('Sample code already used at this lab; stored the result under a variant', [
            'test_type' => $this->testType,
            'minted_code' => $code,
            'stored_as' => $variant,
            'lab_id' => $labId,
            'synced_from_lab_id' => $syncedFromLabId,
            'record_id' => $ownId,
            'unique_id' => $incoming['unique_id'] ?? null,
            'facility_id' => $incoming['facility_id'] ?? null,
            'held_by' => array_slice($taken, 0, 5),
        ]);

        return $incoming;
    }

    /**
     * @param array{labId: string, at: string}|null $resultsFromLab the lab and time
     *        this save records under RESULTS_FROM_LAB; null keeps the stored one
     */
    private function buildSafeFormAttributesExpression(
        mixed $existingAttributes,
        mixed $incomingAttributes,
        ?array $resultsFromLab = null
    ): mixed {
        $existing = $this->normalizeFormAttributesPayload($existingAttributes, 'existing');
        $incoming = $this->normalizeFormAttributesPayload($incomingAttributes, 'incoming');
        unset($incoming[self::RESULTS_FROM_LAB]);
        $mergedAttributes = [...$existing, ...$incoming];
        if ($resultsFromLab !== null) {
            $mergedAttributes[self::RESULTS_FROM_LAB] = $resultsFromLab;
        }

        if ($mergedAttributes === []) {
            return null;
        }

        $encoded = JsonUtility::toJSON($mergedAttributes);
        if ($encoded === null || !JsonUtility::isJSON($encoded)) {
            LoggerUtility::logWarning('Skipping invalid merged form_attributes payload', [
                'test_type' => $this->testType,
            ]);
            return null;
        }

        // MySQL string literals interpret backslashes, so we escape them here to preserve valid JSON bytes for CAST(... AS JSON).
        $encoded = str_replace(["\\", "'"], ["\\\\", "''"], $encoded);
        return $this->db->func("CAST('{$encoded}' AS JSON)");
    }

    private function normalizeFormAttributesPayload(mixed $payload, string $source): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        if (!is_string($payload)) {
            return [];
        }

        $payload = trim($payload);
        if ($payload === '') {
            return [];
        }

        if (JsonUtility::isJSON($payload)) {
            $decoded = json_decode($payload, true);
            if (is_array($decoded)) {
                return $decoded;
            }

            LoggerUtility::logWarning('Ignoring non-object JSON payload for form_attributes', [
                'test_type' => $this->testType,
                'source' => $source,
            ]);
            return [];
        }

        LoggerUtility::logWarning('Wrapping invalid form_attributes payload into raw_data', [
            'test_type' => $this->testType,
            'source' => $source,
        ]);
        return ['raw_data' => $payload];
    }
}
