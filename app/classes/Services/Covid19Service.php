<?php

namespace App\Services;

use Override;
use const COUNTRY\PNG;
use const SAMPLE_STATUS\RECEIVED_AT_CLINIC;
use const SAMPLE_STATUS\RECEIVED_AT_TESTING_LAB;
use App\Utilities\MiscUtility;
use COUNTRY;
use Throwable;
use SAMPLE_STATUS;
use App\Utilities\DateUtility;
use App\Utilities\LoggerUtility;
use App\Exceptions\SystemException;
use App\Abstracts\AbstractTestService;
use App\Registries\ContainerRegistry;

final class Covid19Service extends AbstractTestService
{
    public string $testType = 'covid19';

    #[Override]
    public function getSampleCode($params)
    {
        if (empty($params['sampleCollectionDate'])) {
            throw new SystemException("Sample Collection Date is required to generate Sample ID", 400);
        } else {
            $globalConfig = $this->commonService->getGlobalConfig();
            $params['sampleCodeFormat'] = $globalConfig['covid19_sample_code'] ?? 'MMYY';
            $params['prefix'] ??= $globalConfig['covid19_sample_code_prefix'] ?? $this->shortCode;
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


    public function getCovid19SampleTypes($updatedDateTime = null): array
    {
        $query = "SELECT * FROM r_covid19_sample_type where status='active' ";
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

    public function insertCovid19Tests($covid19SampleId, $testKitName = null, $labId = null, $sampleTestedDatetime = null, $result = null): bool
    {
        $covid19TestData = ['covid19_id' => $covid19SampleId, 'test_name' => $testKitName, 'facility_id' => $labId, 'sample_tested_datetime' => $sampleTestedDatetime, 'result' => $result];
        return $this->db->insert("covid19_tests", $covid19TestData);
    }

    public function checkAllCovid19TestsForPositive($covid19SampleId): bool
    {
        if (empty($covid19SampleId)) {
            return false;
        }

        $response = $this->db->rawQuery("SELECT * FROM covid19_tests
                        WHERE `covid19_id` = " . (int) $covid19SampleId . "
                        ORDER BY test_id ASC");

        foreach ($response as $row) {
            if ($row['result'] == 'positive') {
                return true;
            }
        }

        return false;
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
            $this->db->rawQuery("SELECT result_id, result FROM r_covid19_results WHERE result_id <> ''"),
            'result',
            'result_id'
        );
    }

    public function getCovid19Results($updatedDateTime = null): array
    {
        $query = "SELECT result_id,result FROM r_covid19_results where status='active' ";
        if ($updatedDateTime) {
            $query .= " AND updated_datetime >= " . $this->db->quote($updatedDateTime) . " ";
        }
        $query .= " ORDER BY result_id DESC";
        $results = $this->db->rawQuery($query);
        $response = [];
        foreach ($results as $row) {
            $response[$row['result_id']] = $row['result'];
        }
        return $response;
    }

    public function getCovid19ReasonsForTesting($updatedDateTime = null): array
    {
        $query = "SELECT test_reason_id,test_reason_name
                        FROM r_covid19_test_reasons
                        WHERE `test_reason_status` LIKE 'active'";
        if ($updatedDateTime) {
            $query .= " AND updated_datetime >= " . $this->db->quote($updatedDateTime) . " ";
        }
        $results = $this->db->rawQuery($query);
        $response = [];
        foreach ($results as $row) {
            $response[$row['test_reason_id']] = $row['test_reason_name'];
        }
        return $response;
    }

    public function getCovid19ReasonsForTestingDRC(): array
    {
        $results = $this->db->rawQuery("SELECT test_reason_id,test_reason_name
                                            FROM r_covid19_test_reasons
                                                WHERE `test_reason_status` LIKE 'active'
                                                AND (parent_reason IS NULL OR parent_reason = 0)");
        $response = [];
        foreach ($results as $row) {
            $response[$row['test_reason_id']] = $row['test_reason_name'];
        }
        return $response;
    }
    public function getCovid19Symptoms($updatedDateTime = null): array
    {
        $query = "SELECT symptom_id,symptom_name
                    FROM r_covid19_symptoms WHERE `symptom_status` LIKE 'active'";
        if ($updatedDateTime) {
            $query .= " AND updated_datetime >= " . $this->db->quote($updatedDateTime) . " ";
        }
        $results = $this->db->rawQuery($query);
        $response = [];
        foreach ($results as $row) {
            $response[$row['symptom_id']] = $row['symptom_name'];
        }
        return $response;
    }

    public function getCovid19SymptomsDRC(): array
    {
        $results = $this->db->rawQuery("SELECT symptom_id,symptom_name
                                            FROM r_covid19_symptoms
                                            WHERE `symptom_status` LIKE 'active'
                                            AND (parent_symptom IS NULL OR parent_symptom = 0)");
        $response = [];
        foreach ($results as $row) {
            $response[$row['symptom_id']] = $row['symptom_name'];
        }
        return $response;
    }

    public function getCovid19Comorbidities($updatedDateTime = null): array
    {
        $query = "SELECT comorbidity_id,comorbidity_name
                    FROM r_covid19_comorbidities
                    WHERE `comorbidity_status` LIKE 'active'";
        if ($updatedDateTime) {
            $query .= " AND updated_datetime >= " . $this->db->quote($updatedDateTime) . " ";
        }
        $results = $this->db->rawQuery($query);
        $response = [];
        foreach ($results as $row) {
            $response[$row['comorbidity_id']] = $row['comorbidity_name'];
        }
        return $response;
    }


    public function getCovid19TestsByFormId(string|array $c19Ids = []): array
    {
        $response = [];

        $c19Ids = is_array($c19Ids) ? $c19Ids : [$c19Ids];
        if ($c19Ids !== []) {
            $this->db->whereIn('covid19_id', $c19Ids);
            $results = $this->db->get('covid19_tests');

            foreach ($results as $row) {
                $response[$row['covid19_id']][$row['test_id']] = $row;
            }
        }

        return $response;
    }
    public function getCovid19SymptomsByFormId($c19Id, $allData = false, $api = false)
    {
        if (empty($c19Id)) {
            return null;
        }
        if ($api) {
            if (is_array($c19Id)) {
                return $this->db->rawQuery("SELECT * FROM covid19_patient_symptoms
                                                WHERE `covid19_id` IN (" . $this->db->inIntList($c19Id) . ")");
            } else {
                return $this->db->rawQuery("SELECT * FROM covid19_patient_symptoms
                                                WHERE `covid19_id` = " . (int) $c19Id);
            }
        }
        $response = [];

        // Using this in sync requests/results
        if (is_array($c19Id)) {
            $results = $this->db->rawQuery("SELECT * FROM covid19_patient_symptoms
                                                WHERE `covid19_id` IN (" . $this->db->inIntList($c19Id) . ")");


            if ($allData) {
                return $results;
            }

            foreach ($results as $row) {
                $response[$row['covid19_id']][$row['symptom_id']] = $row['symptom_detected'];
            }
        } else {
            $results = $this->db->rawQuery("SELECT * FROM covid19_patient_symptoms
                                                WHERE `covid19_id` = " . (int) $c19Id);

            if ($allData) {
                return $results;
            }

            foreach ($results as $row) {
                $response[$row['symptom_id']] = $row['symptom_detected'];
            }
        }

        return $response;
    }


    public function getCovid19ComorbiditiesByFormId($c19Id, $allData = false, $api = false)
    {
        if (empty($c19Id)) {
            return null;
        }
        if ($api) {
            if (is_array($c19Id)) {
                return $this->db->rawQuery("SELECT * FROM covid19_patient_comorbidities
                                                WHERE `covid19_id` IN (" . $this->db->inIntList($c19Id) . ")");
            } else {
                return $this->db->rawQuery("SELECT * FROM covid19_patient_comorbidities
                                                WHERE `covid19_id` = " . (int) $c19Id);
            }
        }
        $response = [];

        // Using this in sync requests/results
        if (is_array($c19Id)) {

            $results = $this->db->rawQuery("SELECT * FROM covid19_patient_comorbidities
                                                WHERE `covid19_id` IN (" . $this->db->inIntList($c19Id) . ")");
            if ($allData) {
                return $results;
            }
            foreach ($results as $row) {
                $response[$row['covid19_id']][$row['comorbidity_id']] = $row['comorbidity_detected'];
            }
        } else {

            $results = $this->db->rawQuery("SELECT * FROM covid19_patient_comorbidities
                                                WHERE `covid19_id` = " . (int) $c19Id);
            if ($allData) {
                return $results;
            }
            foreach ($results as $row) {
                $response[$row['comorbidity_id']] = $row['comorbidity_detected'];
            }
        }


        return $response;
    }

    public function getCovid19ReasonsForTestingByFormId($c19Id, $allData = false, $api = false)
    {
        if (empty($c19Id)) {
            return null;
        }
        if ($api) {
            if (is_array($c19Id)) {
                return $this->db->rawQuery("SELECT * FROM covid19_reasons_for_testing
                                                WHERE `covid19_id` IN (" . $this->db->inIntList($c19Id) . ")");
            } else {
                return $this->db->rawQuery("SELECT * FROM covid19_reasons_for_testing
                                                WHERE `covid19_id` = " . (int) $c19Id);
            }
        }
        $response = [];

        // Using this in sync requests/results
        if (is_array($c19Id)) {
            $results = $this->db->rawQuery("SELECT * FROM covid19_reasons_for_testing
                                                WHERE `covid19_id` IN (" . $this->db->inIntList($c19Id) . ")");
            if ($allData) {
                return $results;
            }
            foreach ($results as $row) {
                $response[$row['covid19_id']][$row['reasons_id']] = $row['reasons_detected'];
            }
        } else {
            $results = $this->db->rawQuery("SELECT * FROM covid19_reasons_for_testing
                                                WHERE `covid19_id` = " . (int) $c19Id);
            if ($allData) {
                return $results;
            }
            foreach ($results as $row) {
                $response[$row['reasons_id']] = $row['reasons_detected'];
            }
        }

        return $response;
    }

    public function getCovid19ReasonsDetailsForTestingByFormId($c19Id, $onlyValues = false): ?array
    {
        if (empty($c19Id)) {
            return null;
        }
        /* if (!$onlyValues) {
            return $this->db->rawQueryOne("SELECT * FROM covid19_reasons_for_testing WHERE `covid19_id` = ?", [$c19Id]);
        } */
        $result = $this->db->rawQueryOne("
            SELECT * FROM covid19_reasons_for_testing AS crft
            INNER JOIN r_covid19_test_reasons AS rctr ON crft.reasons_id = rctr.test_reason_id
            WHERE crft.`covid19_id` = ?
        ", [$c19Id]);
        $response = [];
        if ($result) {
            foreach (json_decode((string) $result['reason_details'], true) as $row) {
                $response[] = ['reasons_detected' => $result['test_reason_name'], 'reason_details' => $row];
            }
        }
        return $response;
    }

    public function fetchAllDetailsBySampleCode($sampleCode)
    {
        if (empty($sampleCode)) {
            return null;
        }
        $sQuery = "SELECT * FROM $this->table
                    WHERE sample_code like '$sampleCode%' OR remote_sample_code LIKE '$sampleCode%'";
        return $this->db->rawQueryOne($sQuery);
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
            $sampleCollectionDate = (empty($params['sampleCollectionDate'])) ? null : $params['sampleCollectionDate'];

            // PNG FORM CANNOT HAVE PROVINCE EMPTY
            // Sample Collection Date Cannot be Empty
            if (empty($sampleCollectionDate) || DateUtility::isDateValid($sampleCollectionDate) === false || ($formId == PNG && empty($provinceId))) {
                return 0;
            }

            $id = 0;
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
                'form_attributes' => $params['formAttributes'] ?? "{}",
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
            if ($this->db->getLastErrno() > 0) {
                throw new SystemException($this->db->getLastErrno() . " | " .  $this->db->getLastError());
            }
            // Commit the transaction after the successful insert
            $this->db->commitTransaction();
        } catch (Throwable $e) {
            // Rollback the current transaction to release locks and undo changes
            $this->db->rollbackTransaction();

            LoggerUtility::logError('Insert Covid-19 Sample : ' . $e->getMessage(), [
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

    public function getCovid19TestsByC19Id($c19Id)
    {
        if (empty($c19Id)) {
            return null;
        }
        return $this->db->rawQuery(
            "SELECT test_id as testId,
                covid19_id as covid19Id,
                facility_id as facilityId,
                test_name as testName,
                kit_lot_no as kitLotNo,
                kit_expiry_date as kitExpiryDate,
                tested_by as testedBy,
                sample_tested_datetime as testDate,
                testing_platform as testingPlatform,
                result as testResult
                FROM covid19_tests
                WHERE `covid19_id` = ? ORDER BY test_id ASC",
            [$c19Id]
        );
    }

    public function generateCovid19QcCode(): array
    {
        $exist = $this->db->rawQueryOne("SELECT DISTINCT qc_code_key
                                            FROM qc_covid19 ORDER BY qc_id desc limit 1");
        $number = empty($exist['qc_code_key']) ? 001 : $exist['qc_code_key'] + 1;
        $sampleCodeGenerator = "C19QC" . substr(date("Y"), -2) . date("md") . substr(str_repeat(0, 3) . $number, -3);
        return ["code" => $sampleCodeGenerator, "key" => substr(str_repeat(0, 3) . $number, -3)];
    }

    /**
     * Saves one row of the COVID-19 bulk import spreadsheet, keyed by column letter
     * as SpreadsheetUtility::readRowsByColumnLetter() reads it, with its tests.
     * Adds the sample, or updates the one the lab already saved under that sample code.
     * Returns its covid19_id.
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
        $tableName = 'form_covid19';
        $testTableName = 'covid19_tests';
        $globalConfig = $general->getGlobalConfig();

        $provinceId = $general->getDataFromOneFieldAndValue('geographical_divisions', 'geo_name', $rowData['D'] ?? null);
        $facility = $general->getDataFromOneFieldAndValue('facility_details', 'facility_name', $rowData['F'] ?? null);
        $testReason = $general->getDataFromOneFieldAndValue('r_covid19_test_reasons', 'test_reason_name', $rowData['AT'] ?? null);
        $sampleType = $general->getDataFromOneFieldAndValue('r_covid19_sample_type', 'sample_name', $rowData['AV'] ?? null);
        $labName = $general->getDataFromOneFieldAndValue('facility_details', 'facility_name', $rowData['AY'] ?? null, 'facility_type = 2');
        $rejectionReason = $general->getDataFromOneFieldAndValue('r_covid19_sample_rejection_reasons', 'rejection_reason_name', $rowData['BA'] ?? null);
        $result = $general->getDataFromOneFieldAndValue('r_covid19_results', 'result', $rowData['BK'] ?? null);
        $resultStatus = $general->getDataFromOneFieldAndValue('r_sample_status', 'status_name', $rowData['BO'] ?? null);

        $postedLabId = $labName['facility_id'] ?? null;
        $sheetLabId = $general->resolveRequestLabId($postedLabId);

        // A sample code is unique only within a lab, so the row first looks for
        // the sample of that code in the lab it saves to.
        $existing = $this->db->rawQueryOne(
            "SELECT covid19_id, lab_id FROM $tableName WHERE sample_code = ? AND lab_id <=> ?",
            [$rowData['A'], $sheetLabId]
        );
        // Then by code alone: the sheet's lab may be blank or another lab, and in
        // cloud-LIS the sample may have no lab yet. Without this the row added a
        // second sample of the same code, with its own tests. A sample of a lab
        // outside the user's scope is skipped, so the row saves a sample of the
        // user's own lab and leaves that one and its tests alone.
        if (empty($existing)) {
            $candidates = $this->db->rawQuery(
                "SELECT covid19_id, lab_id FROM $tableName WHERE sample_code = ? ORDER BY covid19_id",
                [$rowData['A']]
            ) ?: [];
            foreach ($candidates as $candidate) {
                if ($general->sampleInLabScope($candidate)) {
                    $existing = $candidate;
                    break;
                }
            }
        }
        $existingId = !empty($existing) ? (int) $existing['covid19_id'] : null;

        $labId = $sheetLabId;
        if ($existingId !== null) {
            ContainerRegistry::get(SampleAccessService::class)->assertCanEdit('covid19', $existingId);
            // A blank lab column leaves the sample's lab as it is.
            if (((int) $postedLabId) <= 0) {
                $postedLabId = $existing['lab_id'];
            }
            // Resolved with the saved sample, so one on a manifest keeps its lab.
            $labId = $general->resolveRequestLabId($postedLabId, $tableName, 'covid19_id', $existingId);
        }

        /** @var UsersService $usersService */
        $usersService = ContainerRegistry::get(UsersService::class);
        $labTechnician = $usersService->getOrCreateUser($rowData['BR'] ?? null);

        $sampleCollectionDate = trim((string) ($rowData['AU'] ?? '')) !== ''
            ? DateUtility::isoDateFormat($rowData['AU'], true)
            : null;
        $sampleReceivedDate = trim((string) ($rowData['AX'] ?? '')) !== ''
            ? DateUtility::isoDateFormat($rowData['AX'], true)
            : null;
        $isRejected = strtolower((string) ($rowData['AZ'] ?? ''));

        $data = [
            'vlsm_instance_id' => $general->getInstanceId(),
            'sample_code' => $rowData['A'],
            'vlsm_country_id' => $globalConfig['vl_form'] ?? null,
            'source_of_alert' => (isset($rowData['B']) && $rowData['B'] != "") ? strtolower(str_replace(" ", "-", (string) $rowData['B'])) : null,
            'source_of_alert_other' => $rowData['C'] ?? null,
            'province_id' => $provinceId['geo_id'] ?? null,
            'facility_id' => $facility['facility_id'] ?? null,
            'patient_name' => $rowData['G'] ?? null,
            'patient_id' => $rowData['H'] ?? null,
            'external_sample_code' => $rowData['I'] ?? null,
            'patient_dob' => DateUtility::isoDateFormat($rowData['J'] ?? ''),
            'patient_age' => $rowData['K'] ?? null,
            'patient_gender' => strtolower((string) ($rowData['L'] ?? '')),
            'patient_phone_number' => $rowData['M'] ?? null,
            'patient_email' => $rowData['N'] ?? null,
            'patient_address' => $rowData['O'] ?? null,
            'is_patient_pregnant' => $rowData['P'] ?? null,
            'patient_province' => $rowData['Q'] ?? null,
            'patient_district' => $rowData['R'] ?? null,
            'patient_city' => $rowData['S'] ?? null,
            'patient_nationality' => $rowData['T'] ?? null,
            'testing_point' => $rowData['U'] ?? null,
            'fever_temp' => $rowData['W'] ?? null,
            'temperature_measurement_method' => $rowData['X'] ?? null,
            'medical_history' => strtolower((string) ($rowData['Z'] ?? '')),
            'recent_hospitalization' => $rowData['AB'] ?? null,
            'patient_lives_with_children' => $rowData['AC'] ?? null,
            'patient_cares_for_children' => $rowData['AD'] ?? null,
            'close_contacts' => $rowData['AE'] ?? null,
            'has_recent_travel_history' => $rowData['AF'] ?? null,
            'travel_country_names' => $rowData['AG'] ?? null,
            'travel_return_date' => $rowData['AH'] ?? null,
            'flight_airline' => $rowData['AI'] ?? null,
            'flight_seat_no' => $rowData['AJ'] ?? null,
            'flight_arrival_datetime' => $rowData['AK'] ?? null,
            'flight_airport_of_departure' => $rowData['AL'] ?? null,
            'flight_transit' => $rowData['AM'] ?? null,
            'reason_of_visit' => $rowData['AN'] ?? null,
            'number_of_days_sick' => $rowData['AO'] ?? null,
            'date_of_symptom_onset' => DateUtility::isoDateFormat($rowData['AP'] ?? ''),
            'date_of_initial_consultation' => DateUtility::isoDateFormat($rowData['AQ'] ?? ''),
            'type_of_test_requested' => $rowData['AS'] ?? null,
            'reason_for_covid19_test' => $testReason['test_reason_id'] ?? null,
            'sample_collection_date' => $sampleCollectionDate,
            'specimen_type' => $sampleType['sample_id'] ?? null,
            'test_number' => $rowData['AW'] ?? null,
            'sample_received_at_lab_datetime' => $sampleReceivedDate,
            'lab_id' => $labId,
            'is_sample_rejected' => $isRejected,
            'reason_for_sample_rejection' => $isRejected === 'yes' ? ($rejectionReason['rejection_reason_id'] ?? 9999) : null,
            'rejection_on' => DateUtility::isoDateFormat($rowData['BB'] ?? ''),
            'result' => $result['result_id'] ?? null,
            'is_result_authorised' => strtolower((string) ($rowData['BL'] ?? '')),
            'authorized_by' => $rowData['BM'] ?? null,
            'authorized_on' => DateUtility::isoDateFormat($rowData['BN'] ?? ''),
            'last_modified_datetime' => DateUtility::getCurrentDateTime(),
            'last_modified_by' => $_SESSION['userId'] ?? null,
            'result_status' => $resultStatus['status_id'] ?? null,
            'sample_condition' => strtolower((string) ($rowData['BP'] ?? '')),
            'patient_passport_number' => $rowData['BQ'] ?? null,
            'lab_technician' => $labTechnician ?? null,
        ];

        if ($existingId === null) {
            // The sync matches records by unique_id, so it is set once, here.
            $data['unique_id'] = MiscUtility::generateULID();
            $this->db->insert($tableName, $data);
            $id = (int) $this->db->getInsertId();
        } else {
            $id = $existingId;
            $this->db->whereEq('covid19_id', $id);
            $this->db->update($tableName, $data);
        }

        $tests = [
            ['testRequest' => $rowData['BC'] ?? null, 'testDate' => $rowData['BD'] ?? null, 'testingPlatform' => $rowData['BE'] ?? null, 'testResult' => $rowData['BF'] ?? null],
            ['testRequest' => $rowData['BG'] ?? null, 'testDate' => $rowData['BH'] ?? null, 'testingPlatform' => $rowData['BI'] ?? null, 'testResult' => $rowData['BJ'] ?? null],
        ];
        $this->db->whereEq('covid19_id', $id);
        $this->db->delete($testTableName);

        $testedOn = null;
        foreach ($tests as $test) {
            // A test with no method was not done (rejected samples, or only one test)
            if (trim((string) $test['testRequest']) === '') {
                continue;
            }
            $testedOn = DateUtility::isoDateFormat($test['testDate'] ?? '', true);
            $this->db->insert($testTableName, [
                'covid19_id' => $id,
                'test_name' => $test['testRequest'],
                'facility_id' => $labId,
                'testing_platform' => $test['testingPlatform'],
                'sample_tested_datetime' => $testedOn,
                'result' => strtolower((string) $test['testResult']),
            ]);
        }
        if ($testedOn !== null) {
            $this->db->whereEq('covid19_id', $id);
            $this->db->update($tableName, ['sample_tested_datetime' => $testedOn]);
        }

        return $id;
    }
}
