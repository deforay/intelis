<?php

namespace App\Services;

use Override;
use Normalizer;
use const COUNTRY\PNG;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use const SAMPLE_STATUS\REJECTED;
use COUNTRY;
use Throwable;
use Carbon\CarbonImmutable;
use SAMPLE_STATUS;
use App\Utilities\DateUtility;
use App\Utilities\MiscUtility;
use App\Utilities\LoggerUtility;
use App\Exceptions\SystemException;
use App\Abstracts\AbstractTestService;
use App\Registries\ContainerRegistry;

final class EidService extends AbstractTestService
{
    public string $testType = 'eid';


    #[Override]
    public function getSampleCode($params)
    {
        if (empty($params['sampleCollectionDate'])) {
            throw new SystemException("Sample Collection Date is required to generate Sample ID", 400);
        } else {
            $globalConfig = $this->commonService->getGlobalConfig();
            $params['sampleCodeFormat'] = $globalConfig['eid_sample_code'] ?? 'MMYY';
            $params['prefix'] ??= $globalConfig['eid_sample_code_prefix'] ?? $this->shortCode;
            $params['postfix'] ??= $this->labPostfix($params);

            try {
                return $this->generateSampleCode($this->table, $params);
            } catch (Throwable $e) {
                LoggerUtility::logError('Unable to generate Sample ID : ' . $e->getMessage(), [
                    'exception' => $e,
                    'file' => $e->getFile(), // File where the error occurred
                    'line' => $e->getLine(), // Line number of the error
                    'stacktrace' => $e->getTraceAsString()
                ]);
                return json_encode([]);
            }
        }
    }
    /**
     * Every result's label by its code, the results since deactivated included,
     * for a list or an export that shows a stored result: an older sample keeps
     * the label it was given. Two codes can share a label. An empty code is
     * left out: it would label every sample with no result.
     *
     * @return array<int|string, ?string>
     */
    public function getResultLabels(): array
    {
        return array_column(
            $this->db->rawQuery("SELECT result_id, result FROM r_eid_results WHERE result_id <> ''"),
            'result',
            'result_id'
        );
    }

    public function getEidResults($updatedDateTime = null): array
    {
        $query = "SELECT * FROM r_eid_results WHERE status='active' ";
        if ($updatedDateTime) {
            $query .= " AND updated_datetime >= " . $this->db->quote($updatedDateTime) . " ";
        }
        $query .= " ORDER BY result_id";
        $results = $this->db->rawQuery($query);
        $response = [];
        foreach ($results as $row) {
            $response[$row['result_id']] = $row['result'];
        }
        return $response;
    }

    /**
     * Renders a stored EID result for display.
     *
     * The lookup is case-insensitive on purpose. r_eid_results is keyed in lowercase
     * but nothing constrains what lands in form_eid.result, and a case-sensitive miss
     * would print the stored "POSITIVE" where the rest of the system shows
     * "Positive". Text that maps to nothing is returned exactly as stored, rather
     * than title-cased into something that reads like a real label: raw instrument
     * output such as "HIV-1 NON DÉTECTÉ" should look like the unresolved value it is.
     *
     * @param array<string, string> $eidResults keyed by result_id, as getEidResults() returns
     */
    public static function resultLabel(array $eidResults, ?string $result): string
    {
        $result = trim((string) $result);
        if ($result === '') {
            return '';
        }

        return array_change_key_case($eidResults, CASE_LOWER)[mb_strtolower($result, 'UTF-8')] ?? $result;
    }

    /** The protocols the request form lists for the mother, beside "other". */
    public const array MOTHER_ARV_PROTOCOLS = ['Nothing', 'TELE (TDF+TC+EFV)'];

    /**
     * The mother's ARV protocol to save from a request form: the one picked, or the
     * text typed for "other".
     *
     * @param array<string, mixed> $post
     */
    public static function postedArvProtocol(array $post): ?string
    {
        $protocol = trim((string) ($post['motherArvProtocol'] ?? ''));
        if ($protocol === 'other') {
            $protocol = trim((string) ($post['motherArvProtocolOther'] ?? '')) ?: 'other';
        }
        return self::arvProtocol($protocol);
    }

    /**
     * A stored ARV protocol, or null for none. 0 is none: the column held numbers
     * only before 5.9.30 and kept a 0 for any text, and a lab not yet updated still
     * sends one.
     */
    public static function arvProtocol(mixed $stored): ?string
    {
        $protocol = trim((string) $stored);
        return $protocol === '' || $protocol === '0' ? null : $protocol;
    }

    /** A weight in kg as typed, with a point or a comma, or null when it is not a number. */
    public static function postedWeight(mixed $weight): ?float
    {
        $weight = str_replace(',', '.', trim((string) $weight));
        return is_numeric($weight) ? (float) $weight : null;
    }

    /**
     * The infant's age when the sample was collected, for a printed result: in months,
     * or in days under one month. A later reprint keeps it. With no usable birth or
     * collection date, it is the age the request recorded. That one is the fallback
     * only: the request form counts it to the day of typing, not of collection.
     *
     * @param array<string, mixed> $sample the form_eid row
     */
    public static function ageAtCollection(array $sample): string
    {
        $age = self::monthsAndDaysAtCollection($sample);
        if ($age !== null) {
            [$months, $days] = $age;
            return $months > 0 ? $months . ' ' . _translate('Months') : $days . ' ' . _translate('Days');
        }
        // Under one month, some forms record the days or the weeks beside 0 months.
        $recorded = [
            _translate('Months') => $sample['child_age'] ?? 0,
            _translate('Days') => $sample['child_age_in_days'] ?? 0,
            _translate('Weeks') => $sample['child_age_in_weeks'] ?? 0,
        ];
        foreach ($recorded as $unit => $count) {
            if ((float) $count > 0) {
                return "$count $unit";
            }
        }
        return _translate('Unknown');
    }

    /**
     * The infant's recorded age, counted to the day of collection: whole months, with
     * the weeks and the days where the request records them. Empty when it has no
     * usable birth and collection dates, so the recorded age stays.
     *
     * @param array<string, mixed> $sample the form_eid row
     * @return array<string, int>
     */
    public static function recordedAgeAtCollection(array $sample): array
    {
        $age = self::monthsAndDaysAtCollection($sample);
        if ($age === null) {
            return [];
        }
        [$months, $days] = $age;
        $counted = ['child_age' => $months];
        if (isset($sample['child_age_in_weeks'])) {
            $counted['child_age_in_weeks'] = intdiv($days, 7);
        }
        if (isset($sample['child_age_in_days'])) {
            $counted['child_age_in_days'] = $days;
        }
        return $counted;
    }

    /**
     * The infant's age on the day of collection, in whole months and in days. The months
     * are counted as the request form counts them (fillChildAge() in dates.js): an infant
     * born on 31 January is one month old on 28 February.
     *
     * @param array<string, mixed> $sample the form_eid row
     * @return array{int, int}|null null without two usable dates, or when born after the collection
     */
    private static function monthsAndDaysAtCollection(array $sample): ?array
    {
        $dates = [];
        foreach (['child_dob', 'sample_collection_date'] as $column) {
            // MySQL can hold 2026-01-00, which PHP reads as the last day of December.
            if (
                preg_match('/^(\d{4})-(\d{2})-(\d{2})/', (string) ($sample[$column] ?? ''), $part) !== 1
                || (int) $part[1] < 1900 || !checkdate((int) $part[2], (int) $part[3], (int) $part[1])
            ) {
                return null;
            }
            $dates[] = CarbonImmutable::createStrict((int) $part[1], (int) $part[2], (int) $part[3], 0, 0, 0, 'UTC');
        }
        [$born, $collected] = $dates;
        if ($born->greaterThan($collected)) {
            return null;
        }
        $months = ($collected->year - $born->year) * 12 + $collected->month - $born->month;
        if ($born->addMonthsNoOverflow($months)->greaterThan($collected)) {
            $months--;
        }
        return [$months, (int) $born->diffInDays($collected)];
    }

    /**
     * Whether an EID web save has to be refused because it writes a result with no
     * testing platform. A result is read off a platform, so one saved without it
     * cannot be traced to the run that produced it.
     *
     * A rejection needs no platform, and neither does clearing a result. A form that
     * did not send the result field keeps the stored result, so it writes none.
     * Every EID country form sends the platform as eidPlatform.
     *
     * @param array<string, mixed> $post the request as the form sent it
     */
    public static function refusesResultWithoutPlatform(array $post): bool
    {
        if (($post['isSampleRejected'] ?? null) === 'yes') {
            return false;
        }
        if (!array_key_exists('result', $post) || trim((string) $post['result']) === '') {
            return false;
        }
        return trim((string) ($post['eidPlatform'] ?? '')) === '';
    }

    /**
     * Instruments report the qualitative EID result as free text in the language the
     * machine is configured in, so "HIV-1 NOT DETECTED", "HIV-1 NON DÉTECTÉ" and
     * "hiv-1 non detecte" all have to land on the same r_eid_results key.
     *
     * A single result can also carry several targets separated by a pipe
     * ("HIV-1 Detected | HIV-2 Not Detected"); any detected target makes the sample
     * positive. Returns null when nothing matches, so each caller keeps its own
     * fallback for unrecognised text.
     */
    public static function interpretEidResult(?string $result): ?string
    {
        $negativeKeywords = [
            'not detected', 'notdetected', 'non detecte', 'nondetecte',
            'negative', 'negatif', 'non reactive', 'non reactif',
        ];
        $positiveKeywords = [
            'detected', 'detecte', 'positive', 'positif',
            'reactive', 'reactif', 'passed',
        ];

        $normalized = self::normalizeResultText($result);
        if ($normalized === '') {
            return null;
        }

        $isPositive = false;
        $isNegative = false;
        foreach (explode('|', $normalized) as $part) {
            $hasNegative = array_any($negativeKeywords, fn($keyword) => str_contains($part, $keyword));
            $isNegative = $isNegative || $hasNegative;
            // A negative keyword always wins within its own target, because every
            // positive keyword is a substring of the matching negative one.
            if (!$hasNegative && array_any($positiveKeywords, fn($keyword) => str_contains($part, $keyword))) {
                $isPositive = true;
            }
        }

        if ($isPositive) {
            return 'positive';
        }

        return $isNegative ? 'negative' : null;
    }

    /**
     * Lowercases, strips accents and flattens punctuation so the keyword lists above
     * only ever have to carry the plain ASCII form of each word.
     */
    private static function normalizeResultText(?string $result): string
    {
        $text = trim((string) MiscUtility::cleanString($result));
        if ($text === '') {
            return '';
        }

        $text = mb_strtolower($text, 'UTF-8');

        if (class_exists('Normalizer')) {
            $decomposed = Normalizer::normalize($text, Normalizer::FORM_D);
            if ($decomposed !== false) {
                $text = preg_replace('/\p{Mn}/u', '', $decomposed) ?? $text;
            }
        }

        // Keep the pipe, it separates targets. Everything else becomes a space so
        // "non-reactive" and "non réactif" collapse onto the same keyword.
        $text = preg_replace('/[^a-z0-9|]+/', ' ', $text) ?? $text;

        return trim((string) preg_replace('/\s+/', ' ', $text));
    }

    public function getEidSampleTypes($updatedDateTime = null): array
    {
        $query = "SELECT * FROM r_eid_sample_type where status='active' ";
        if ($updatedDateTime) {
            $query .= " AND updated_datetime >= " . $this->db->quote($updatedDateTime) . " ";
        }
        $results = $this->db->rawQuery($query);
        $response = [];
        foreach ($results as $row) {
            $response[$row['sample_id']] = $row['sample_name'];
        }
        return $response;
    }

    #[Override]
    public function insertSample($params, $returnSampleData = false)
    {
        try {

            // Start a new transaction (this starts a new transaction if not already started)
            // see the beginTransaction() function implementation to understand how this works
            $this->db->beginTransaction();

            $formId = (int) $this->commonService->getGlobalConfig('vl_form');

            $provinceId = $params['provinceId'] ?? null;
            $sampleCollectionDate = $params['sampleCollectionDate'] ?? null;

            // PNG FORM (formId = 5) CANNOT HAVE PROVINCE EMPTY
            // Sample Collection Date Cannot be Empty
            if (empty($sampleCollectionDate) || DateUtility::isDateValid($sampleCollectionDate) === false || ($formId == PNG && empty($provinceId))) {
                return 0;
            }

            $uniqueId = $params['uniqueId'] ?? MiscUtility::generateULID();
            // Session first: an interactive user's own role is authoritative. The API/sync
            // path (save-request.php) is token-authenticated with no session, so it falls
            // through to the per-sample accessType passed in $params.
            $accessType = $_SESSION['accessType'] ?? $params['accessType'] ?? null;

            // Insert into the Code Generation Queue
            $this->testRequestsService->addToSampleCodeQueue(
                $uniqueId,
                $this->testType,
                DateUtility::isoDateFormat($sampleCollectionDate, true),
                $params['provinceCode'] ?? null,
                $params['sampleCodeFormat'] ?? null,
                $params['prefix'] ?? $this->shortCode,
                $accessType,
                (int) ($params['labId'] ?? 0) ?: null
            );

            $id = 0;
            $tesRequestData = [
                'vlsm_country_id' => $formId,
                'sample_reordered' => $params['sampleReordered'] ?? 'no',
                'unique_id' => $uniqueId,
                'facility_id' => $params['facilityId'] ?? null,
                'lab_id' => $params['labId'] ?? null,
                'app_sample_code' => $params['appSampleCode'] ?? null,
                'sample_collection_date' => DateUtility::isoDateFormat($sampleCollectionDate, true),
                'vlsm_instance_id' => $_SESSION['instanceId'] ?? $this->commonService->getInstanceId() ?? null,
                'province_id' => _castVariable($provinceId, 'int'),
                'request_created_by' => $_SESSION['userId'] ?? $params['userId'] ?? null,
                'request_created_datetime' => DateUtility::getCurrentDateTime(),
                'last_modified_by' => $_SESSION['userId'] ?? $params['userId'] ?? null,
                'last_modified_datetime' => DateUtility::getCurrentDateTime()
            ];

            if ($this->commonService->isSTSInstance()) {
                $tesRequestData['remote_sample'] = 'yes';
                // Only collection-site samples stay at the clinic; every other role
                // (testing-lab, or an unset/legacy access_type) works the lab side.
                $tesRequestData['result_status'] = ($accessType === 'collection-site')
                    ? RECEIVED_AT_CLINIC
                    : RECEIVED_AT_TESTING_LAB;
            } else {
                $tesRequestData['remote_sample'] = 'no';
                $tesRequestData['result_status'] = RECEIVED_AT_TESTING_LAB;
            }

            $formAttributes = [
                'applicationVersion' => $this->commonService->getAppVersion(),
                'ip_address' => $this->commonService->getClientIpAddress()
            ];
            $tesRequestData['form_attributes'] = json_encode($formAttributes);

            $this->db->insert($this->table, $tesRequestData);
            $id = $this->db->getInsertId();
            // Commit the transaction after the successful insert
            $this->db->commitTransaction();
        } catch (Throwable $e) {
            // Rollback the current transaction to release locks and undo changes
            $this->db->rollbackTransaction();

            LoggerUtility::logError($this->db->getLastErrno() . ":" . $this->db->getLastError());
            LoggerUtility::logError($this->db->getLastQuery());

            LoggerUtility::logError('Insert EID Sample : ' . $e->getMessage(), [
                'exception' => $e,
                'file' => $e->getFile(), // File where the error occurred
                'line' => $e->getLine(), // Line number of the error
                'stacktrace' => $e->getTraceAsString()
            ]);
            $id = 0;
        }

        if ($returnSampleData === true) {
            return [
                'id' => max($id, 0),
                'uniqueId' => $uniqueId
            ];
        } else {
            return max($id, 0);
        }
    }

    /**
     * Saves one row of the EID bulk import spreadsheet, keyed by column letter as
     * SpreadsheetUtility::readRowsByColumnLetter() reads it. Adds the sample, or
     * updates the one already saved under that sample code. Returns its eid_id.
     *
     * The testing lab is not the spreadsheet's to choose: the lab named in it goes
     * through CommonService::resolveRequestLabId() like any posted lab, so a user of
     * one lab cannot import samples into another by typing its name.
     *
     * @param array<string, mixed> $rowData
     */
    public function saveBulkImportRow(array $rowData): int
    {
        $general = $this->commonService;
        $tableName = 'form_eid';

        $sampleType = $general->getDataFromOneFieldAndValue('r_eid_sample_type', 'sample_name', $rowData['AF'] ?? null);
        $facility = $general->getDataFromOneFieldAndValue('facility_details', 'facility_name', $rowData['E'] ?? null);
        $state = $general->getDataFromOneFieldAndValue('geographical_divisions', 'geo_name', $rowData['C'] ?? null);
        $labName = $general->getDataFromOneFieldAndValue('facility_details', 'facility_name', $rowData['AA'] ?? null, 'facility_type = 2');
        $rejectionReason = $general->getDataFromOneFieldAndValue('r_eid_sample_rejection_reasons', 'rejection_reason_name', $rowData['AC'] ?? null);
        $result = $general->getDataFromOneFieldAndValue('r_eid_results', 'result', $rowData['AE'] ?? null);
        // The sheet carries whatever wording the instrument used, so try to
        // interpret anything that isn't already one of our results, and import
        // the cell as it stands when even that fails. Dropping the result
        // would leave the sample looking untested.
        if (empty($result) && trim((string) ($rowData['AE'] ?? '')) !== '') {
            $result = [
                'result_id' => self::interpretEidResult($rowData['AE']) ?? trim((string) $rowData['AE'])
            ];
        }

        $postedLabId = $labName['facility_id'] ?? null;
        $sheetLabId = $general->resolveRequestLabId($postedLabId);

        // A sample code is unique only within a lab, so the row first looks for
        // the sample of that code in the lab it saves to.
        $existing = $this->db->rawQueryOne(
            "SELECT eid_id, lab_id FROM $tableName WHERE sample_code = ? AND lab_id <=> ?",
            [$rowData['B'], $sheetLabId]
        );
        // Then by code alone: the sheet's lab may be blank or another lab, and in
        // cloud-LIS the sample may have no lab yet. Without this the row added a
        // second sample of the same code. A sample of a lab outside the user's
        // scope is skipped, so the row saves a sample of the user's own lab and
        // leaves that one alone.
        if (empty($existing)) {
            $candidates = $this->db->rawQuery(
                "SELECT eid_id, lab_id FROM $tableName WHERE sample_code = ? ORDER BY eid_id",
                [$rowData['B']]
            ) ?: [];
            foreach ($candidates as $candidate) {
                if ($general->sampleInLabScope($candidate)) {
                    $existing = $candidate;
                    break;
                }
            }
        }
        $existingId = !empty($existing) ? (int) $existing['eid_id'] : null;

        $labId = $sheetLabId;
        if ($existingId !== null) {
            ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('eid', $existingId);
            // A blank lab column leaves the sample's lab as it is.
            if (((int) $postedLabId) <= 0) {
                $postedLabId = $existing['lab_id'];
            }
            // Resolved with the saved sample, so one on a manifest keeps its lab.
            $labId = $general->resolveRequestLabId($postedLabId, $tableName, 'eid_id', $existingId);
        }

        $status = RECEIVED_AT_TESTING_LAB;
        if ($general->isSTSInstance() && ($_SESSION['accessType'] ?? null) == 'collection-site') {
            $status = RECEIVED_AT_CLINIC;
        }

        if (isset($rowData['AB']) && strtolower((string) $rowData['AB']) === 'yes') {
            $result['result_id'] = null;
            $status = REJECTED;
        }

        $gender = null;
        if (!empty($rowData['I'])) {
            $gender = strtolower((string) $rowData['I']);
            if ($gender === 'm' || $gender === 'male') {
                $gender = 'male';
            } elseif ($gender === 'f' || $gender === 'female') {
                $gender = 'female';
            } else {
                $gender = null;
            }
        }

        $eidData = [
            'vlsm_instance_id' => $_SESSION['instanceId'] ?? '',
            'vlsm_country_id' => 1,
            'sample_code' => $rowData['B'] ?? null,
            'province_id' => $state['geo_id'] ?? null,
            'facility_id' => $facility['facility_id'] ?? null,
            'child_id' => $rowData['F'] ?? null,
            'child_name' => $rowData['G'] ?? null,
            'child_gender' => $gender,
            'child_age' => $rowData['H'] ?? null,
            'mother_id' => $rowData['J'] ?? null,
            'caretaker_phone_number' => $rowData['K'] ?? null,
            'caretaker_address' => $rowData['L'] ?? null,
            'mother_hiv_status' => $rowData['M'] ?? null,
            'mother_treatment' => $rowData['N'] ?? null,
            'rapid_test_performed' => isset($rowData['O']) ? strtolower((string) $rowData['O']) : null,
            'rapid_test_date' => DateUtility::isoDateFormat($rowData['P'] ?? ''),
            'rapid_test_result' => isset($rowData['Q']) ? strtolower((string) $rowData['Q']) : null,
            'has_infant_stopped_breastfeeding' => isset($rowData['R']) ? strtolower((string) $rowData['R']) : null,
            'age_breastfeeding_stopped_in_months' => $rowData['S'] ?? null,
            'pcr_test_performed_before' => isset($rowData['T']) ? strtolower((string) $rowData['T']) : null,
            'last_pcr_date' => DateUtility::isoDateFormat($rowData['U'] ?? ''),
            'reason_for_pcr' => $rowData['V'] ?? null,
            'sample_collection_date' => DateUtility::isoDateFormat($rowData['W'] ?? '', true),
            'sample_requestor_name' => $rowData['X'] ?? null,
            'sample_requestor_phone' => $rowData['Y'] ?? null,
            'sample_received_at_lab_datetime' => DateUtility::isoDateFormat($rowData['Z'] ?? '', true),
            'lab_id' => $labId,
            'sample_tested_datetime' => DateUtility::isoDateFormat($rowData['AD'] ?? '', true),
            'is_sample_rejected' => isset($rowData['AB']) ? strtolower((string) $rowData['AB']) : null,
            'reason_for_sample_rejection' => $rejectionReason['rejection_reason_id'] ?? null,
            'result' => $result['result_id'] ?? null,
            'result_status' => $status,
            'specimen_type' => $sampleType['sample_id'] ?? null,
            'data_sync' => 0,
            'last_modified_by' => $_SESSION['userId'] ?? null,
            'last_modified_datetime' => DateUtility::getCurrentDateTime(),
        ];

        if ($existingId === null) {
            $eidData['request_created_by'] = $_SESSION['userId'] ?? null;
            $eidData['request_created_datetime'] = DateUtility::getCurrentDateTime();
            $this->db->insert($tableName, $eidData);
            return (int) $this->db->getInsertId();
        }
        $this->db->whereEq('eid_id', $existingId);
        $this->db->update($tableName, $eidData);
        return $existingId;
    }
}
